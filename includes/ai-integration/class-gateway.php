<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * REST gateway omi-ai/v1. Routes exist only while the feature is enabled.
 *
 * Every request is authenticated by an AI Integration key and checked against the key's scopes for the exact
 * resource operation. Handlers run as the anonymous user (ID 0): the key never borrows an administrator's
 * capabilities, and it is not accepted by any other REST namespace.
 */
final class Gateway
{
    public const RATE_LIMIT_PER_MINUTE = 120;

    public const MAX_BODY_BYTES = 1048576;

    public const MAX_PER_PAGE = 100;

    public const RATE_WINDOW = 60;

    /** Requests without a valid, active key (missing, wrong, disabled, revoked or unknown route) per client IP. */
    public const UNAUTH_PER_IP_LIMIT = 30;

    /** Same, across all clients: caps abuse from many addresses without touching keyed traffic. */
    public const UNAUTH_GLOBAL_LIMIT = 600;

    public const UNAUTH_WINDOW = 300;

    /** @var array<string, mixed>|null */
    private static ?array $connection = null;

    private static float $started = 0.0;

    /** Request whose authentication result is memoized; WordPress may call the permission callback more than once. */
    private static ?WP_REST_Request $authRequest = null;

    /** @var true|WP_Error */
    private static $authResult = true;

    /** Whether the current unauthenticated request is still within the limits and therefore written to the audit log. */
    private static bool $auditUnauth = true;

    public static function register_routes(): void
    {
        add_filter('rest_post_dispatch', [self::class, 'after_dispatch'], 10, 3);
        if (! Integration::enabled() || ! Integration::schema_ready()) {
            return;
        }

        $ns = Integration::NAMESPACE;
        $resource = '(?P<resource>[a-z][a-z0-9_]{1,47})';
        $auth = [self::class, 'authenticate'];

        register_rest_route($ns, '/discovery', [
            'methods' => 'GET',
            'callback' => [self::class, 'discovery'],
            'permission_callback' => $auth,
        ]);
        register_rest_route($ns, '/resources/'.$resource, [
            ['methods' => 'GET', 'callback' => [self::class, 'list_items'], 'permission_callback' => $auth],
            ['methods' => 'POST', 'callback' => [self::class, 'create_item'], 'permission_callback' => $auth],
        ]);
        register_rest_route($ns, '/resources/'.$resource.'/actions/(?P<action>[a-z][a-z0-9_]{1,47})', [
            'methods' => 'POST',
            'callback' => [self::class, 'run_action'],
            'permission_callback' => $auth,
        ]);
        register_rest_route($ns, '/resources/'.$resource.'/(?P<id>[A-Za-z0-9_.:-]{1,64})', [
            ['methods' => 'GET', 'callback' => [self::class, 'get_item'], 'permission_callback' => $auth],
            ['methods' => 'PATCH', 'callback' => [self::class, 'update_item'], 'permission_callback' => $auth],
        ]);
    }

    /**
     * Authenticates once per request and counts it once against the applicable limit.
     *
     * A valid, active key is limited only by its own connection's per-minute budget (the bucket follows the
     * connection, so rotating the key does not reset it). Requests without such a key are limited per client IP
     * and globally; they never consume or block the budget of a valid key on the same IP.
     *
     * @return true|WP_Error
     */
    public static function authenticate(WP_REST_Request $request)
    {
        if (self::$authRequest === $request) {
            return self::$authResult;
        }
        self::$authRequest = $request;
        self::$started = microtime(true);
        self::$connection = null;
        self::$auditUnauth = true;
        self::$authResult = self::check($request);

        return self::$authResult;
    }

    /**
     * @return true|WP_Error
     */
    private static function check(WP_REST_Request $request)
    {
        $key = self::extract_key($request);
        $connection = $key === '' ? null : Connection_Store::authenticate($key);
        if ($connection === null || $connection['status'] !== Connection_Store::STATUS_ACTIVE) {
            self::$connection = $connection;
            $limited = self::count_unauthenticated();
            if ($limited instanceof WP_Error) {
                return $limited;
            }
            if ($key === '') {
                return self::error(401, 'omi_ai_missing_key', 'Thiếu AI Integration key.');
            }

            return $connection === null
                ? self::error(401, 'omi_ai_invalid_key', 'AI Integration key không hợp lệ.')
                : self::error(401, 'omi_ai_key_inactive', 'AI Integration key đã bị tắt hoặc thu hồi.');
        }
        self::$connection = $connection;

        $hit = Rate_Limiter::hit('c:'.$connection['id'], self::RATE_WINDOW);
        if ($hit['count'] > self::RATE_LIMIT_PER_MINUTE) {
            return self::error(429, 'omi_ai_rate_limited', 'Vượt giới hạn yêu cầu mỗi phút.', ['retry_after' => $hit['retry_after']]);
        }

        Connection_Store::touch($connection);
        wp_set_current_user(0);

        return true;
    }

    /**
     * Counts a request that has no valid, active key. Returns a 429 error once the client IP or the site-wide
     * unauthenticated budget is exhausted; only the first request over a limit is written to the audit log.
     *
     * @return true|WP_Error
     */
    private static function count_unauthenticated()
    {
        $ip = Client_Ip::resolve();
        $perIp = Rate_Limiter::hit('u:'.md5($ip), self::UNAUTH_WINDOW);
        $global = Rate_Limiter::hit('u:*', self::UNAUTH_WINDOW);
        self::$auditUnauth = $perIp['count'] <= self::UNAUTH_PER_IP_LIMIT + 1 && $global['count'] <= self::UNAUTH_GLOBAL_LIMIT + 1;
        if ($perIp['count'] > self::UNAUTH_PER_IP_LIMIT) {
            return self::error(429, 'omi_ai_too_many_failures', 'Quá nhiều request chưa xác thực từ địa chỉ này. Thử lại sau.', ['retry_after' => $perIp['retry_after']]);
        }
        if ($global['count'] > self::UNAUTH_GLOBAL_LIMIT) {
            return self::error(429, 'omi_ai_too_many_failures', 'Quá nhiều request chưa xác thực. Thử lại sau.', ['retry_after' => $global['retry_after']]);
        }

        return true;
    }

    public static function discovery(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);
        $scopes = self::scopes();
        $resources = [];
        foreach (Resource_Registry::instance()->all() as $id => $resource) {
            if (! Scopes::touches_resource($scopes, $id)) {
                continue;
            }
            $operations = [];
            foreach ([
                'list' => ['GET', "/resources/{$id}"],
                'get' => ['GET', "/resources/{$id}/{id}"],
                'create' => ['POST', "/resources/{$id}"],
                'update' => ['PATCH', "/resources/{$id}/{id}"],
            ] as $op => [$method, $path]) {
                if (isset($resource['operations'][$op]) && Scopes::allows($scopes, $id, $op)) {
                    $operations[] = ['name' => $op, 'method' => $method, 'path' => $path, 'scope' => Scopes::for_operation($id, $op)];
                }
            }
            $actions = [];
            foreach ($resource['actions'] as $name => $action) {
                if (Scopes::allows($scopes, $id, $name)) {
                    $actions[] = [
                        'name' => $name,
                        'label' => $action['label'],
                        'description' => $action['description'],
                        'method' => 'POST',
                        'path' => "/resources/{$id}/actions/{$name}",
                        'scope' => "{$id}:{$name}",
                        'fields' => array_map([Resource_Registry::class, 'describe_field'], $action['fields']),
                    ];
                }
            }
            if ($operations === [] && $actions === []) {
                continue;
            }
            $entry = [
                'id' => $id,
                'label' => $resource['label'],
                'description' => $resource['description'],
                'operations' => $operations,
                'actions' => $actions,
                'fields' => array_map([Resource_Registry::class, 'describe_field'], $resource['fields']),
                'relationships' => $resource['relationships'],
            ];
            if (isset($resource['operations']['list']) && Scopes::allows($scopes, $id, 'list')) {
                $entry['filters'] = array_map([Resource_Registry::class, 'describe_field'], $resource['filters']);
            }
            $resources[] = $entry;
        }

        return new WP_REST_Response([
            'api' => Integration::NAMESPACE,
            'plugin_version' => defined('OMI_SEO_AI_BRIDGE_VERSION') ? OMI_SEO_AI_BRIDGE_VERSION : '',
            'site' => [
                'name' => get_bloginfo('name'),
                'url' => home_url('/'),
                'timezone' => wp_timezone_string(),
                'locale' => get_locale(),
            ],
            'connection' => [
                'id' => self::$connection['id'] ?? 0,
                'label' => self::$connection['label'] ?? '',
                'key_prefix' => self::$connection['key_prefix'] ?? '',
                'scopes' => $scopes,
            ],
            'limits' => [
                'requests_per_minute' => self::RATE_LIMIT_PER_MINUTE,
                'max_per_page' => self::MAX_PER_PAGE,
                'max_body_bytes' => self::MAX_BODY_BYTES,
                'unauthenticated_per_ip' => ['requests' => self::UNAUTH_PER_IP_LIMIT, 'window_seconds' => self::UNAUTH_WINDOW],
            ],
            'resources' => $resources,
        ], 200);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function list_items(WP_REST_Request $request)
    {
        $resource = self::resolve($request, 'list');
        if ($resource instanceof WP_Error) {
            return $resource;
        }

        $page = self::int_param($request, 'page', 1, 1, PHP_INT_MAX);
        $perPage = self::int_param($request, 'per_page', 20, 1, self::MAX_PER_PAGE);
        if ($page instanceof WP_Error || $perPage instanceof WP_Error) {
            return $page instanceof WP_Error ? $page : $perPage;
        }
        $filters = [];
        $errors = [];
        foreach ($request->get_query_params() as $name => $value) {
            if (in_array($name, ['page', 'per_page'], true) || str_starts_with((string) $name, '_')) {
                continue;
            }
            if (! isset($resource['filters'][$name])) {
                $errors[] = ['field' => $name, 'code' => 'omi_ai_unknown_filter', 'message' => 'Bộ lọc không được hỗ trợ.'];
                continue;
            }
            $schema = Resource_Registry::field_schema($resource['filters'][$name]);
            $valid = rest_validate_value_from_schema($value, $schema, (string) $name);
            if ($valid instanceof WP_Error) {
                $errors[] = ['field' => $name, 'code' => 'omi_ai_invalid_value', 'message' => $valid->get_error_message()];
                continue;
            }
            $filters[$name] = rest_sanitize_value_from_schema($value, $schema, (string) $name);
        }
        if ($errors !== []) {
            return self::error(400, 'omi_ai_invalid_query', 'Tham số truy vấn không hợp lệ.', ['errors' => $errors]);
        }

        $result = self::call($resource['operations']['list'], [['page' => $page, 'per_page' => $perPage, 'filters' => $filters]]);
        if ($result instanceof WP_Error) {
            return $result;
        }
        $total = (int) ($result['total'] ?? 0);
        $response = new WP_REST_Response([
            'data' => array_values((array) ($result['items'] ?? [])),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ], 200);
        $response->header('X-WP-Total', (string) $total);
        $response->header('X-WP-TotalPages', (string) (int) ceil($total / $perPage));

        return $response;
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function get_item(WP_REST_Request $request)
    {
        $resource = self::resolve($request, 'get');
        if ($resource instanceof WP_Error) {
            return $resource;
        }
        $item = self::find($resource, self::url_param($request, 'id'));

        return $item instanceof WP_Error ? $item : new WP_REST_Response(['data' => $item], 200);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function create_item(WP_REST_Request $request)
    {
        $resource = self::resolve($request, 'create');
        if ($resource instanceof WP_Error) {
            return $resource;
        }
        $data = self::payload($request, $resource['fields'], true);
        if ($data instanceof WP_Error) {
            return $data;
        }
        $valid = self::domain_validate($resource, $data, null, 'create');
        if ($valid instanceof WP_Error) {
            return $valid;
        }
        $item = self::call($resource['operations']['create'], [$data]);

        return $item instanceof WP_Error ? $item : new WP_REST_Response(['data' => $item], 201);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function update_item(WP_REST_Request $request)
    {
        $resource = self::resolve($request, 'update');
        if ($resource instanceof WP_Error) {
            return $resource;
        }
        $id = self::url_param($request, 'id');
        $existing = self::find($resource, $id);
        if ($existing instanceof WP_Error) {
            return $existing;
        }
        $data = self::payload($request, $resource['fields'], false);
        if ($data instanceof WP_Error) {
            return $data;
        }
        if ($data === []) {
            return self::error(400, 'omi_ai_empty_payload', 'Không có trường nào để cập nhật.');
        }
        $valid = self::domain_validate($resource, $data, $existing, 'update');
        if ($valid instanceof WP_Error) {
            return $valid;
        }
        $item = self::call($resource['operations']['update'], [$id, $data, $existing]);

        return $item instanceof WP_Error ? $item : new WP_REST_Response(['data' => $item], 200);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function run_action(WP_REST_Request $request)
    {
        $name = self::url_param($request, 'action');
        $resource = self::resolve($request, $name);
        if ($resource instanceof WP_Error) {
            return $resource;
        }
        $action = $resource['actions'][$name];
        $input = self::payload($request, $action['fields'], true);
        if ($input instanceof WP_Error) {
            return $input;
        }
        $result = self::call($action['handler'], [$input]);

        return $result instanceof WP_Error ? $result : new WP_REST_Response(['data' => $result], 200);
    }

    /**
     * Single audit and cache-header point for every omi-ai/v1 response, including authentication failures.
     *
     * @param  mixed  $response
     * @return mixed
     */
    public static function after_dispatch($response, $server, WP_REST_Request $request)
    {
        unset($server);
        $route = $request->get_route();
        if (! $response instanceof WP_REST_Response || ! str_starts_with($route, '/'.Integration::NAMESPACE.'/')) {
            return $response;
        }
        $response->header('Cache-Control', 'no-store');
        if (! Integration::enabled() || ! Integration::schema_ready()) {
            return $response;
        }

        $status = $response->get_status();
        $data = $response->get_data();
        if ($status === 429 && is_array($data) && isset($data['data']['retry_after'])) {
            $response->header('Retry-After', (string) (int) $data['data']['retry_after']);
        }
        if (self::$authRequest !== $request) {
            // Unknown route or method under omi-ai/v1: never authenticated, so it counts as unauthenticated traffic.
            self::$connection = null;
            self::$started = 0.0;
            self::count_unauthenticated();
        }
        if (! self::$auditUnauth) {
            return $response;
        }
        $params = $request->get_url_params();
        $operation = isset($params['action']) ? (string) $params['action'] : self::operation_from_request($request);
        Audit_Log::record([
            'connection_id' => self::$connection['id'] ?? 0,
            'key_prefix' => self::$connection['key_prefix'] ?? '',
            'method' => $request->get_method(),
            'route' => $route,
            'resource' => (string) ($params['resource'] ?? ''),
            'operation' => $operation,
            'object_id' => (string) ($params['id'] ?? ''),
            'status' => $status,
            'outcome' => $status < 400 ? 'ok' : (in_array($status, [401, 403, 429], true) ? 'denied' : 'error'),
            'error_code' => $status >= 400 && is_array($data) ? (string) ($data['code'] ?? '') : '',
            'duration_ms' => self::$started > 0 ? (int) round((microtime(true) - self::$started) * 1000) : 0,
        ]);

        return $response;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    private static function resolve(WP_REST_Request $request, string $operation)
    {
        $id = self::url_param($request, 'resource');
        $scopes = self::scopes();
        $resource = Resource_Registry::instance()->get($id);
        if ($resource === null || ! Scopes::touches_resource($scopes, $id)) {
            return self::error(404, 'omi_ai_unknown_resource', 'Resource không tồn tại hoặc không được cấp quyền.');
        }
        $supported = in_array($operation, Resource_Registry::OPERATIONS, true)
            ? isset($resource['operations'][$operation])
            : isset($resource['actions'][$operation]);
        if (! $supported) {
            return self::error(405, 'omi_ai_operation_not_supported', 'Resource không hỗ trợ thao tác này.');
        }
        if (! Scopes::allows($scopes, $id, $operation)) {
            return self::error(403, 'omi_ai_scope_denied', 'Key không có quyền cho thao tác này.', [
                'required_scope' => Scopes::for_operation($id, $operation),
            ]);
        }

        return $resource;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>|WP_Error
     */
    private static function find(array $resource, string $id)
    {
        if (! isset($resource['operations']['get'])) {
            return self::error(405, 'omi_ai_operation_not_supported', 'Resource không hỗ trợ đọc theo ID.');
        }
        $item = self::call($resource['operations']['get'], [$id]);
        if ($item instanceof WP_Error) {
            return $item;
        }

        return is_array($item) ? $item : self::error(404, 'omi_ai_not_found', 'Không tìm thấy bản ghi.');
    }

    /**
     * Validates a JSON object body against declared fields: unknown and read-only fields are rejected.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>|WP_Error
     */
    private static function payload(WP_REST_Request $request, array $fields, bool $enforceRequired)
    {
        $body = (string) $request->get_body();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return self::error(413, 'omi_ai_payload_too_large', 'Payload vượt quá 1 MB.');
        }
        $payload = trim($body) === '' ? [] : json_decode($body, true);
        if (! is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            return self::error(400, 'omi_ai_invalid_json', 'Body phải là JSON object.');
        }

        $clean = [];
        $errors = [];
        foreach ($payload as $name => $value) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                $errors[] = ['field' => $name, 'code' => 'omi_ai_unknown_field', 'message' => 'Trường không được hỗ trợ.'];
                continue;
            }
            if (! empty($field['readonly'])) {
                $errors[] = ['field' => $name, 'code' => 'omi_ai_readonly_field', 'message' => 'Trường chỉ đọc.'];
                continue;
            }
            $schema = Resource_Registry::field_schema($field);
            $valid = rest_validate_value_from_schema($value, $schema, (string) $name);
            if ($valid instanceof WP_Error) {
                $errors[] = ['field' => $name, 'code' => 'omi_ai_invalid_value', 'message' => $valid->get_error_message()];
                continue;
            }
            $clean[$name] = rest_sanitize_value_from_schema($value, $schema, (string) $name);
        }
        if ($enforceRequired) {
            foreach ($fields as $name => $field) {
                if (! empty($field['required']) && empty($field['readonly']) && ! array_key_exists($name, $payload)) {
                    $errors[] = ['field' => $name, 'code' => 'omi_ai_missing_field', 'message' => 'Thiếu trường bắt buộc.'];
                }
            }
        }
        if ($errors !== []) {
            return self::error(400, 'omi_ai_invalid_payload', 'Dữ liệu không hợp lệ.', ['errors' => $errors]);
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $existing
     * @return true|WP_Error
     */
    private static function domain_validate(array $resource, array $data, ?array $existing, string $operation)
    {
        if (! is_callable($resource['validate'])) {
            return true;
        }
        $result = self::call($resource['validate'], [$data, $existing, $operation]);

        return $result instanceof WP_Error ? $result : true;
    }

    /**
     * Runs a resource callback; uncaught exceptions become a generic 500 without internal details.
     *
     * @param  list<mixed>  $args
     * @return mixed
     */
    private static function call(callable $callback, array $args)
    {
        try {
            $result = $callback(...$args);
        } catch (\Throwable $error) {
            error_log('omi-ai: '.get_class($error).' in resource handler: '.$error->getMessage());

            return self::error(500, 'omi_ai_internal_error', 'Lỗi xử lý nội bộ.');
        }
        if ($result instanceof WP_Error) {
            $data = $result->get_error_data();
            if (! is_array($data) || ! isset($data['status'])) {
                $result->add_data(array_merge(is_array($data) ? $data : [], ['status' => 400]));
            }
        }

        return $result;
    }

    /**
     * @return int|WP_Error
     */
    private static function int_param(WP_REST_Request $request, string $name, int $default, int $min, int $max)
    {
        $value = $request->get_query_params()[$name] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (! is_numeric($value) || (int) $value != $value || (int) $value < $min || (int) $value > $max) {
            return self::error(400, 'omi_ai_invalid_query', "Tham số {$name} phải là số nguyên trong khoảng {$min}–{$max}.");
        }

        return (int) $value;
    }

    /**
     * @return list<string>
     */
    private static function scopes(): array
    {
        return (array) (self::$connection['scopes'] ?? []);
    }

    /**
     * Route identifiers come only from the matched path; WP_REST_Request gives JSON body values precedence otherwise.
     */
    private static function url_param(WP_REST_Request $request, string $name): string
    {
        $value = $request->get_url_params()[$name] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    private static function extract_key(WP_REST_Request $request): string
    {
        $header = trim((string) $request->get_header('x_omi_ai_key'));
        if ($header !== '') {
            return $header;
        }
        $auth = (string) $request->get_header('authorization');
        if (preg_match('/^Bearer\s+(omiai_\S+)$/i', $auth, $m) === 1) {
            return trim($m[1]);
        }

        return '';
    }

    private static function operation_from_request(WP_REST_Request $request): string
    {
        $params = $request->get_url_params();
        if (! isset($params['resource'])) {
            return 'discovery';
        }
        if (isset($params['id'])) {
            return $request->get_method() === 'GET' ? 'get' : 'update';
        }

        return $request->get_method() === 'GET' ? 'list' : 'create';
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private static function error(int $status, string $code, string $message, array $extra = []): WP_Error
    {
        return new WP_Error($code, $message, ['status' => $status] + $extra);
    }
}

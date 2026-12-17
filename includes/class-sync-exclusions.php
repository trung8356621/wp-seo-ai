<?php

declare(strict_types=1);

namespace OmiSeoAiBridge;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WP Sync Exclusions — categories / individual posts chosen in WP Bridge Settings are kept out of
 * SEO-OPS. Feeds {@see Sync_Provider::sync_excluded_post_ids()} (the single exclusion SSOT used by
 * every sync path) and reconciles the full rule set with Laravel.
 *
 * - WordPress content is never modified: exclusion only stops data flowing to SEO-OPS.
 * - Reconcile is idempotent; on failure it retries with exponential backoff (per-minute cron).
 * - The cron also catches membership drift (a post moved into / out of an excluded category).
 * - Posts released from an exclusion are re-pushed so SEO-OPS refreshes / re-imports them.
 */
final class Sync_Exclusions
{
    public const OPTION_TERMS = 'omi_seo_sync_excluded_term_ids';

    public const OPTION_POSTS = 'omi_seo_sync_excluded_post_ids';

    public const OPTION_STATE = 'omi_seo_sync_exclusions_state';

    public const OPTION_REIMPORT = 'omi_seo_sync_exclusions_reimport_queue';

    public const CRON_HOOK = 'omi_seo_ai_reconcile_sync_exclusions';

    public const AJAX_SEARCH = 'omi_seo_sync_exclusion_search';

    public const NONCE = 'omi_seo_sync_exclusions';

    public const MAX_BACKOFF_SECONDS = 3600;

    public const REIMPORT_BATCH = 10;

    public const MAX_STORED_PRESERVED = 500;

    /** @var array<int, array{source: string, term_ids: list<int>}>|null */
    private static ?array $memo = null;

    public static function register(): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            if (! isset($schedules['omi_seo_ai_every_minute'])) {
                $schedules['omi_seo_ai_every_minute'] = [
                    'interval' => 60,
                    'display' => 'Every minute (OMI SEO AI)',
                ];
            }

            return $schedules;
        });
        add_action(self::CRON_HOOK, [self::class, 'cron_tick']);
        if (function_exists('wp_next_scheduled') && ! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'omi_seo_ai_every_minute', self::CRON_HOOK);
        }

        foreach (['set_object_terms', 'edited_term', 'delete_term', 'deleted_post'] as $hook) {
            add_action($hook, [self::class, 'flush'], 1, 0);
        }
        add_action('update_option_' . self::OPTION_TERMS, [self::class, 'flush'], 1, 0);
        add_action('update_option_' . self::OPTION_POSTS, [self::class, 'flush'], 1, 0);
        add_action('wp_ajax_' . self::AJAX_SEARCH, [self::class, 'ajax_search']);
    }

    public static function flush(): void
    {
        self::$memo = null;
    }

    /**
     * @return list<string>
     */
    public static function taxonomies(): array
    {
        return array_values(array_filter(['category', 'product_cat'], static fn (string $t): bool => taxonomy_exists($t)));
    }

    /**
     * @return list<int>
     */
    public static function selected_term_ids(): array
    {
        return self::int_list(get_option(self::OPTION_TERMS, []));
    }

    /**
     * @return list<int>
     */
    public static function selected_post_ids(): array
    {
        return self::int_list(get_option(self::OPTION_POSTS, []));
    }

    /**
     * Effective excluded posts: selected posts + every object in a selected category (children included).
     *
     * @return array<int, array{source: string, term_ids: list<int>}>
     */
    public static function effective_map(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $map = [];
        foreach (self::selected_post_ids() as $postId) {
            $map[$postId] = ['source' => 'post', 'term_ids' => []];
        }

        $taxonomies = self::taxonomies();
        foreach (self::selected_term_ids() as $rootId) {
            $term = get_term($rootId);
            if (! $term instanceof \WP_Term || ! in_array($term->taxonomy, $taxonomies, true)) {
                continue;
            }
            $termIds = [$rootId];
            $children = get_term_children($rootId, $term->taxonomy);
            if (is_array($children)) {
                $termIds = array_merge($termIds, array_map('intval', $children));
            }
            $objects = get_objects_in_term($termIds, $term->taxonomy);
            if (! is_array($objects)) {
                continue;
            }
            foreach ($objects as $objectId) {
                $objectId = (int) $objectId;
                if ($objectId <= 0) {
                    continue;
                }
                if (! isset($map[$objectId])) {
                    $map[$objectId] = ['source' => 'category', 'term_ids' => []];
                } elseif ($map[$objectId]['source'] === 'post') {
                    $map[$objectId]['source'] = 'both';
                }
                if (! in_array($rootId, $map[$objectId]['term_ids'], true)) {
                    $map[$objectId]['term_ids'][] = $rootId;
                }
            }
        }
        ksort($map);

        return self::$memo = $map;
    }

    /**
     * @return list<int>
     */
    public static function effective_post_ids(): array
    {
        return array_map('intval', array_keys(self::effective_map()));
    }

    public static function is_excluded(int $postId): bool
    {
        return $postId > 0 && isset(self::effective_map()[$postId]);
    }

    /**
     * @return array{revision: string, category_ids: list<int>, post_ids: list<int>, exclusions: list<array{wp_id: int, source: string, term_ids: list<int>}>}
     */
    public static function payload(): array
    {
        $exclusions = [];
        foreach (self::effective_map() as $wpId => $row) {
            $exclusions[] = ['wp_id' => (int) $wpId, 'source' => $row['source'], 'term_ids' => $row['term_ids']];
        }
        $categoryIds = self::selected_term_ids();
        $postIds = self::selected_post_ids();

        return [
            'revision' => sha1((string) wp_json_encode([$categoryIds, $postIds, $exclusions])),
            'category_ids' => $categoryIds,
            'post_ids' => $postIds,
            'exclusions' => $exclusions,
        ];
    }

    /**
     * Save from WP Bridge Settings and reconcile with SEO-OPS immediately.
     *
     * @param  array<int, mixed>  $termIds
     * @param  array<int, mixed>  $postIds
     * @return array{success: bool, message: string}
     */
    public static function save_settings(array $termIds, array $postIds): array
    {
        $taxonomies = self::taxonomies();
        $terms = array_values(array_filter(self::int_list($termIds), static function (int $id) use ($taxonomies): bool {
            $term = get_term($id);

            return $term instanceof \WP_Term && in_array($term->taxonomy, $taxonomies, true);
        }));
        $posts = array_values(array_filter(self::int_list($postIds), static function (int $id): bool {
            $post = get_post($id);

            return $post instanceof \WP_Post && ! in_array($post->post_type, ['attachment', 'revision', 'nav_menu_item'], true);
        }));

        update_option(self::OPTION_TERMS, $terms, true);
        update_option(self::OPTION_POSTS, $posts, true);
        self::flush();

        return self::reconcile_now();
    }

    /**
     * Send the full rule set to SEO-OPS. Idempotent: safe to call again after any failure.
     *
     * @return array{success: bool, message: string}
     */
    public static function reconcile_now(): array
    {
        $state = self::state();
        $payload = self::payload();
        $state['pending_revision'] = $payload['revision'];
        $state['last_attempt_at'] = time();
        $state['attempts'] = (int) ($state['attempts'] ?? 0) + 1;

        $url = self::endpoint_url();
        $token = trim((string) get_option(OMI_SEO_AI_BRIDGE_OPTION_READ, ''));
        if ($url === '' || $token === '') {
            return self::record_failure($state, 'Chưa cấu hình LARAVEL API URL hoặc Read token — sẽ tự đồng bộ khi kết nối sẵn sàng.');
        }

        $body = wp_json_encode(array_merge(['site_url' => home_url('/')], $payload));
        if (! is_string($body)) {
            return self::record_failure($state, 'Không mã hóa được dữ liệu loại trừ.');
        }

        $args = [
            'timeout' => 45,
            'blocking' => true,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                'X-Seo-Read-Token' => $token,
            ],
            'body' => $body,
        ];
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        if ($host === 'localhost' || $host === '127.0.0.1' || substr($host, -5) === '.test') {
            $args['sslverify'] = false;
        }

        $response = wp_remote_post($url, $args);
        if (is_wp_error($response)) {
            return self::record_failure($state, 'Không kết nối được SEO-OPS: ' . $response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || ! is_array($json) || ($json['success'] ?? false) !== true) {
            $message = is_array($json) ? (string) ($json['message'] ?? '') : '';

            return self::record_failure($state, 'SEO-OPS trả lỗi HTTP ' . $code . ($message !== '' ? ': ' . mb_substr($message, 0, 300) : '.'));
        }

        $preserved = [];
        foreach (is_array($json['preserved'] ?? null) ? $json['preserved'] : [] as $row) {
            if (! is_array($row) || (int) ($row['wp_post_id'] ?? 0) <= 0) {
                continue;
            }
            $preserved[] = [
                'wp_post_id' => (int) $row['wp_post_id'],
                'article_id' => (int) ($row['article_id'] ?? 0),
                'title' => sanitize_text_field((string) ($row['title'] ?? '')),
                'reason_labels' => array_values(array_map(
                    static fn ($label): string => sanitize_text_field((string) $label),
                    is_array($row['reason_labels'] ?? null) ? $row['reason_labels'] : []
                )),
            ];
        }

        self::queue_reimport(self::int_list($json['released_wp_ids'] ?? []));

        $state = [
            'acked_revision' => $payload['revision'],
            'pending_revision' => '',
            'acked_at' => time(),
            'last_attempt_at' => time(),
            'attempts' => 0,
            'next_retry_at' => 0,
            'last_error' => '',
            'summary' => [
                'excluded' => (int) ($json['excluded'] ?? 0),
                'soft_deleted' => (int) ($json['outcomes']['soft_deleted'] ?? 0),
                'preserved' => (int) ($json['outcomes']['preserved'] ?? count($preserved)),
                'not_imported' => (int) ($json['outcomes']['not_imported'] ?? 0),
                'restored' => (int) ($json['restored'] ?? 0),
            ],
            'preserved' => array_slice($preserved, 0, self::MAX_STORED_PRESERVED),
            'preserved_total' => count($preserved),
        ];
        update_option(self::OPTION_STATE, $state, false);

        return ['success' => true, 'message' => sprintf(
            'Đã áp dụng loại trừ trên SEO-OPS: %d bài loại trừ, %d bản sao đã ẩn (xóa mềm), %d bài được giữ lại.',
            $state['summary']['excluded'],
            $state['summary']['soft_deleted'],
            $state['summary']['preserved']
        )];
    }

    /**
     * Per-minute: retry a pending / failed reconcile (backoff) and detect category membership drift,
     * then re-push a batch of released posts.
     */
    public static function cron_tick(): void
    {
        self::flush();
        $state = self::state();
        $revision = self::payload()['revision'];
        $hasRules = self::selected_post_ids() !== [] || self::selected_term_ids() !== [];
        $known = (string) ($state['acked_revision'] ?? '') !== '' || (int) ($state['attempts'] ?? 0) > 0;
        $due = time() >= (int) ($state['next_retry_at'] ?? 0);

        if ($revision !== (string) ($state['acked_revision'] ?? '') && ($hasRules || $known) && $due) {
            self::reconcile_now();
        }

        self::process_reimport_queue();
    }

    public static function needs_reconcile(): bool
    {
        $state = self::state();

        return self::payload()['revision'] !== (string) ($state['acked_revision'] ?? '')
            && (self::selected_post_ids() !== [] || self::selected_term_ids() !== [] || (string) ($state['acked_revision'] ?? '') !== '');
    }

    /**
     * @return array<string, mixed>
     */
    public static function state(): array
    {
        $state = get_option(self::OPTION_STATE, []);

        return is_array($state) ? $state : [];
    }

    public static function backoff_seconds(int $attempts): int
    {
        $attempts = max(1, $attempts);

        return (int) min(self::MAX_BACKOFF_SECONDS, 60 * (2 ** min(10, $attempts - 1)));
    }

    /**
     * @param  list<int>  $wpIds
     */
    public static function queue_reimport(array $wpIds): void
    {
        if ($wpIds === []) {
            return;
        }
        $queue = self::int_list(get_option(self::OPTION_REIMPORT, []));
        update_option(self::OPTION_REIMPORT, self::int_list(array_merge($queue, $wpIds)), false);
    }

    public static function process_reimport_queue(): void
    {
        $queue = self::int_list(get_option(self::OPTION_REIMPORT, []));
        if ($queue === [] || ! class_exists(Laravel_Push_Sync::class)) {
            return;
        }

        $done = [];
        foreach (array_slice($queue, 0, self::REIMPORT_BATCH) as $postId) {
            if (self::is_excluded($postId) || ! get_post($postId) instanceof \WP_Post) {
                $done[] = $postId;
                continue;
            }
            $result = Laravel_Push_Sync::push_post_now($postId);
            if (! ($result['success'] ?? false)) {
                break; // connection / server issue: keep the rest for the next tick
            }
            $done[] = $postId;
        }

        update_option(self::OPTION_REIMPORT, array_values(array_diff($queue, $done)), false);
    }

    public static function ajax_search(): void
    {
        if (! current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Không có quyền truy cập.'], 403);
        }
        check_ajax_referer(self::NONCE, 'nonce');

        $kind = isset($_GET['kind']) ? sanitize_key((string) wp_unslash($_GET['kind'])) : '';
        $q = isset($_GET['q']) ? sanitize_text_field((string) wp_unslash($_GET['q'])) : '';

        wp_send_json_success(['items' => $kind === 'term' ? self::search_terms($q) : self::search_posts($q)]);
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public static function search_terms(string $q, int $limit = 20): array
    {
        $taxonomies = self::taxonomies();
        if ($taxonomies === []) {
            return [];
        }
        $terms = get_terms([
            'taxonomy' => $taxonomies,
            'hide_empty' => false,
            'search' => $q,
            'number' => $limit,
        ]);

        return is_array($terms) ? array_values(array_map([self::class, 'term_option'], array_filter(
            $terms,
            static fn ($t): bool => $t instanceof \WP_Term
        ))) : [];
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public static function search_posts(string $q, int $limit = 20): array
    {
        $types = Site_Sync_V2_Provider::syncable_post_type_slugs() ?: ['post', 'page', 'product'];
        $out = [];
        if (ctype_digit($q) && (int) $q > 0) {
            $post = get_post((int) $q);
            if ($post instanceof \WP_Post && in_array($post->post_type, $types, true)) {
                $out[(int) $post->ID] = self::post_option($post);
            }
        }
        $posts = get_posts([
            'post_type' => $types,
            'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
            's' => $q,
            'posts_per_page' => $limit,
            'orderby' => 'date',
            'order' => 'DESC',
            'suppress_filters' => false,
        ]);
        foreach (is_array($posts) ? $posts : [] as $post) {
            if ($post instanceof \WP_Post) {
                $out[(int) $post->ID] = self::post_option($post);
            }
        }

        return array_values($out);
    }

    /**
     * @return array{id: int, label: string}
     */
    public static function term_option(\WP_Term $term): array
    {
        $taxonomy = get_taxonomy($term->taxonomy);
        $taxLabel = $taxonomy && isset($taxonomy->labels->singular_name) ? (string) $taxonomy->labels->singular_name : $term->taxonomy;

        return [
            'id' => (int) $term->term_id,
            'label' => sprintf('%s — %s (%d)', html_entity_decode($term->name, ENT_QUOTES), $taxLabel, (int) $term->count),
        ];
    }

    /**
     * @return array{id: int, label: string}
     */
    public static function post_option(\WP_Post $post): array
    {
        $title = trim(html_entity_decode((string) $post->post_title, ENT_QUOTES));

        return [
            'id' => (int) $post->ID,
            'label' => sprintf('%s — #%d, %s, %s', $title !== '' ? $title : '(không tiêu đề)', (int) $post->ID, $post->post_type, $post->post_status),
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{success: bool, message: string}
     */
    private static function record_failure(array $state, string $message): array
    {
        $state['last_error'] = mb_substr($message, 0, 500);
        $state['next_retry_at'] = time() + self::backoff_seconds((int) ($state['attempts'] ?? 1));
        update_option(self::OPTION_STATE, $state, false);

        return ['success' => false, 'message' => $message . ' Plugin sẽ tự thử lại.'];
    }

    private static function endpoint_url(): string
    {
        if (! function_exists('omi_seo_ai_bridge_laravel_api_url')) {
            return '';
        }
        $base = omi_seo_ai_bridge_laravel_api_url();

        return $base !== '' ? $base . '/api/seo-wp-bridge/sync-exclusions' : '';
    }

    /**
     * @return list<int>
     */
    private static function int_list(mixed $raw): array
    {
        $ids = array_filter(array_map('intval', is_array($raw) ? $raw : []), static fn (int $id): bool => $id > 0);
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}

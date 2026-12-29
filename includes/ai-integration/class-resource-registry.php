<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Generic registry of resources exposed through omi-ai/v1. The bridge registers none itself; owning plugins
 * add their own via the `omi_ai_register_resources` action and keep their business rules in their handlers.
 *
 * Definition keys:
 *  - label, description: strings shown in discovery.
 *  - fields: name => [type, description, readonly, required (on create), nullable, enum, format, items,
 *            minimum, maximum, maxLength, relation (resource id)].
 *  - relationships: name => [resource, field, cardinality one|many, description].
 *  - filters: name => field-like schema accepted on list.
 *  - operations: list|get|create|update => callable. No delete operation exists in this API.
 *      list(array $query): array{items: list<array>, total: int}
 *      get(string $id): array|null|\WP_Error
 *      create(array $data): array|\WP_Error
 *      update(string $id, array $data, array $existing): array|\WP_Error
 *  - actions: name => [label, description, fields, handler(array $input): array|\WP_Error].
 *  - validate: optional callable(array $data, ?array $existing, string $operation): true|\WP_Error,
 *              run after schema validation and before create/update handlers.
 */
final class Resource_Registry
{
    public const ID_PATTERN = '/^[a-z][a-z0-9_]{1,47}$/D';

    public const OPERATIONS = ['list', 'get', 'create', 'update'];

    public const FIELD_TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    private static ?self $instance = null;

    /** @var array<string, array<string, mixed>> */
    private array $resources = [];

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
            do_action('omi_ai_register_resources', self::$instance);
        }

        return self::$instance;
    }

    public static function reset_for_tests(): void
    {
        self::$instance = null;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    public function register(string $id, array $definition): bool
    {
        $error = $this->definition_error($id, $definition);
        if ($error !== null) {
            _doing_it_wrong(__METHOD__, esc_html("AI resource {$id}: {$error}"), '1.1.0');

            return false;
        }

        $actions = [];
        foreach ((array) ($definition['actions'] ?? []) as $name => $action) {
            $actions[$name] = [
                'label' => (string) ($action['label'] ?? $name),
                'description' => (string) ($action['description'] ?? ''),
                'fields' => (array) ($action['fields'] ?? []),
                'handler' => $action['handler'],
            ];
        }
        $this->resources[$id] = [
            'id' => $id,
            'label' => (string) ($definition['label'] ?? $id),
            'description' => (string) ($definition['description'] ?? ''),
            'fields' => (array) ($definition['fields'] ?? []),
            'relationships' => (array) ($definition['relationships'] ?? []),
            'filters' => (array) ($definition['filters'] ?? []),
            'operations' => array_intersect_key((array) ($definition['operations'] ?? []), array_flip(self::OPERATIONS)),
            'actions' => $actions,
            'validate' => $definition['validate'] ?? null,
        ];

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $id): ?array
    {
        return $this->resources[$id] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->resources;
    }

    /**
     * WordPress REST schema for one field, used for validation and sanitization.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    public static function field_schema(array $field): array
    {
        $schema = ['type' => $field['type'] ?? 'string'];
        if (! empty($field['nullable'])) {
            $schema['type'] = [$schema['type'], 'null'];
        }
        foreach (['enum', 'format', 'items', 'minimum', 'maximum', 'maxLength', 'minLength', 'properties', 'pattern'] as $key) {
            if (array_key_exists($key, $field)) {
                $schema[$key] = $field[$key];
            }
        }

        return $schema;
    }

    /**
     * Public description of a field for discovery (no callables).
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    public static function describe_field(array $field): array
    {
        $out = self::field_schema($field);
        foreach (['description', 'readonly', 'required', 'relation'] as $key) {
            if (array_key_exists($key, $field)) {
                $out[$key] = $field[$key];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function definition_error(string $id, array $definition): ?string
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return 'invalid id';
        }
        if (isset($this->resources[$id])) {
            return 'already registered';
        }
        foreach ((array) ($definition['operations'] ?? []) as $op => $handler) {
            if (! in_array($op, self::OPERATIONS, true)) {
                return "unsupported operation {$op}";
            }
            if (! is_callable($handler)) {
                return "operation {$op} handler is not callable";
            }
        }
        foreach ((array) ($definition['fields'] ?? []) as $name => $field) {
            if (! is_string($name) || ! is_array($field) || ! in_array($field['type'] ?? '', self::FIELD_TYPES, true)) {
                return "invalid field {$name}";
            }
        }
        foreach ((array) ($definition['actions'] ?? []) as $name => $action) {
            if (! is_string($name) || preg_match('/^[a-z][a-z0-9_]{1,47}$/D', $name) !== 1
                || in_array($name, ['read', 'create', 'update', 'delete'], true)) {
                return "invalid action name {$name}";
            }
            if (! is_array($action) || ! is_callable($action['handler'] ?? null)) {
                return "action {$name} handler is not callable";
            }
        }
        if (isset($definition['validate']) && ! is_callable($definition['validate'])) {
            return 'validate is not callable';
        }

        return null;
    }
}

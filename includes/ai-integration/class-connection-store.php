<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Per-integration API keys.
 *
 * Key format: omiai_<8 hex prefix>_<43 char base64url secret>. Only SHA-256 of the 256-bit secret is stored;
 * the full key is returned once by create()/rotate() and cannot be recovered afterwards.
 */
final class Connection_Store
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_REVOKED = 'revoked';

    public const KEY_PATTERN = '/^omiai_([a-f0-9]{8})_([A-Za-z0-9_-]{43})$/D';

    private const TOUCH_INTERVAL = 60;

    /**
     * @param  list<string>  $scopes
     * @return array{connection: array<string, mixed>, key: string}|\WP_Error
     */
    public static function create(string $label, array $scopes, int $createdBy)
    {
        global $wpdb;

        $label = self::clean_label($label);
        if ($label === '') {
            return new \WP_Error('omi_ai_label_required', 'Cần nhập tên kết nối.');
        }
        [$prefix, $secret] = self::generate_unique_credentials();
        $now = current_time('mysql', true);
        $ok = $wpdb->insert(Integration::connections_table(), [
            'label' => $label,
            'key_prefix' => $prefix,
            'secret_hash' => self::hash_secret($secret),
            'scopes' => (string) wp_json_encode(Scopes::normalize($scopes)),
            'status' => self::STATUS_ACTIVE,
            'created_by' => $createdBy,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s']);
        if ($ok === false) {
            return new \WP_Error('omi_ai_store_failed', 'Không thể lưu kết nối.');
        }

        $connection = self::find((int) $wpdb->insert_id);

        return ['connection' => (array) $connection, 'key' => self::format_key($prefix, $secret)];
    }

    /**
     * Issues a new key (new prefix and secret); the previous key stops working immediately.
     *
     * @return array{connection: array<string, mixed>, key: string}|\WP_Error
     */
    public static function rotate(int $id)
    {
        global $wpdb;

        $connection = self::find($id);
        if ($connection === null || $connection['status'] === self::STATUS_REVOKED) {
            return new \WP_Error('omi_ai_connection_not_rotatable', 'Kết nối không tồn tại hoặc đã thu hồi.');
        }
        [$prefix, $secret] = self::generate_unique_credentials();
        $now = current_time('mysql', true);
        $wpdb->update(Integration::connections_table(), [
            'key_prefix' => $prefix,
            'secret_hash' => self::hash_secret($secret),
            'rotated_at' => $now,
            'updated_at' => $now,
        ], ['id' => $id], ['%s', '%s', '%s', '%s'], ['%d']);

        return ['connection' => (array) self::find($id), 'key' => self::format_key($prefix, $secret)];
    }

    public static function set_status(int $id, string $status): bool
    {
        global $wpdb;

        $connection = self::find($id);
        if ($connection === null || $connection['status'] === self::STATUS_REVOKED
            || ! in_array($status, [self::STATUS_ACTIVE, self::STATUS_DISABLED, self::STATUS_REVOKED], true)) {
            return false;
        }
        $now = current_time('mysql', true);
        $data = ['status' => $status, 'updated_at' => $now];
        if ($status === self::STATUS_REVOKED) {
            // A revoked key can never be re-enabled; the hash is wiped as well.
            $data['revoked_at'] = $now;
            $data['secret_hash'] = str_repeat('0', 64);
        }

        return $wpdb->update(Integration::connections_table(), $data, ['id' => $id]) !== false;
    }

    /**
     * @param  list<string>  $scopes
     */
    public static function update(int $id, string $label, array $scopes): bool
    {
        global $wpdb;

        $connection = self::find($id);
        $label = self::clean_label($label);
        if ($connection === null || $connection['status'] === self::STATUS_REVOKED || $label === '') {
            return false;
        }

        return $wpdb->update(Integration::connections_table(), [
            'label' => $label,
            'scopes' => (string) wp_json_encode(Scopes::normalize($scopes)),
            'updated_at' => current_time('mysql', true),
        ], ['id' => $id], ['%s', '%s', '%s'], ['%d']) !== false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Integration::connections_table().' WHERE id = %d', $id), ARRAY_A);

        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results('SELECT * FROM '.Integration::connections_table().' ORDER BY id DESC', ARRAY_A);

        return array_map([self::class, 'hydrate'], is_array($rows) ? $rows : []);
    }

    /**
     * Resolves a presented key. Returns the connection regardless of status so callers can report inactive keys;
     * null means the key is malformed or does not match any stored secret.
     *
     * @return array<string, mixed>|null
     */
    public static function authenticate(string $key): ?array
    {
        global $wpdb;

        if (preg_match(self::KEY_PATTERN, $key, $m) !== 1) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM '.Integration::connections_table().' WHERE key_prefix = %s',
            $m[1]
        ), ARRAY_A);
        $expected = is_array($row) ? (string) $row['secret_hash'] : str_repeat('0', 64);
        if (! hash_equals($expected, self::hash_secret($m[2])) || ! is_array($row)) {
            return null;
        }

        return self::hydrate($row);
    }

    public static function touch(array $connection): void
    {
        global $wpdb;

        $last = isset($connection['last_used_at']) ? strtotime((string) $connection['last_used_at'].' UTC') : 0;
        if ($last !== false && time() - (int) $last < self::TOUCH_INTERVAL) {
            return;
        }
        $wpdb->update(
            Integration::connections_table(),
            ['last_used_at' => current_time('mysql', true)],
            ['id' => (int) $connection['id']],
            ['%s'],
            ['%d']
        );
    }

    public static function hash_secret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array
    {
        $scopes = json_decode((string) ($row['scopes'] ?? '[]'), true);
        unset($row['secret_hash']);
        $row['id'] = (int) $row['id'];
        $row['created_by'] = (int) $row['created_by'];
        $row['scopes'] = is_array($scopes) ? Scopes::normalize($scopes) : [];

        return $row;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function generate_unique_credentials(): array
    {
        global $wpdb;

        do {
            $prefix = bin2hex(random_bytes(4));
            $exists = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM '.Integration::connections_table().' WHERE key_prefix = %s',
                $prefix
            ));
        } while ($exists > 0);

        return [$prefix, rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')];
    }

    private static function format_key(string $prefix, string $secret): string
    {
        return 'omiai_'.$prefix.'_'.$secret;
    }

    private static function clean_label(string $label): string
    {
        return mb_substr(trim(sanitize_text_field($label)), 0, 100);
    }
}

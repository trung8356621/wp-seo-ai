<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Request trail for omi-ai/v1. Stores metadata only: never headers, keys, query strings or bodies.
 * Old rows are pruned opportunistically on write; no WP-Cron event is scheduled. Requests without a valid key
 * are written only while their client is within the unauthenticated limit (see Gateway) and kept for a shorter time.
 */
final class Audit_Log
{
    public const OPTION_RETENTION_DAYS = 'omi_ai_audit_retention_days';

    private const DEFAULT_RETENTION_DAYS = 90;

    public const UNAUTH_RETENTION_DAYS = 7;

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function record(array $entry): void
    {
        global $wpdb;

        if (! Integration::schema_ready()) {
            return;
        }
        $wpdb->insert(Integration::audit_table(), [
            'created_at' => current_time('mysql', true),
            'connection_id' => (int) ($entry['connection_id'] ?? 0),
            'key_prefix' => substr((string) ($entry['key_prefix'] ?? ''), 0, 8),
            'method' => substr((string) ($entry['method'] ?? ''), 0, 10),
            'route' => substr((string) ($entry['route'] ?? ''), 0, 191),
            'resource' => substr((string) ($entry['resource'] ?? ''), 0, 64),
            'operation' => substr((string) ($entry['operation'] ?? ''), 0, 64),
            'object_id' => substr((string) ($entry['object_id'] ?? ''), 0, 64),
            'status' => (int) ($entry['status'] ?? 0),
            'outcome' => substr((string) ($entry['outcome'] ?? ''), 0, 16),
            'error_code' => substr((string) ($entry['error_code'] ?? ''), 0, 64),
            'ip' => self::mask_ip(Client_Ip::resolve()),
            'duration_ms' => max(0, (int) ($entry['duration_ms'] ?? 0)),
        ]);

        if (random_int(1, 100) === 1) {
            self::prune();
        }
    }

    public static function prune(): int
    {
        global $wpdb;

        $days = max(1, (int) get_option(self::OPTION_RETENTION_DAYS, self::DEFAULT_RETENTION_DAYS));
        $deleted = (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM '.Integration::audit_table().' WHERE created_at < %s LIMIT 5000',
            gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
        ));

        return $deleted + (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM '.Integration::audit_table().' WHERE connection_id = 0 AND created_at < %s LIMIT 5000',
            gmdate('Y-m-d H:i:s', time() - min($days, self::UNAUTH_RETENTION_DAYS) * DAY_IN_SECONDS)
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function recent(int $limit = 50): array
    {
        global $wpdb;

        if (! Integration::schema_ready()) {
            return [];
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM '.Integration::audit_table().' ORDER BY id DESC LIMIT %d',
            max(1, min(500, $limit))
        ), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    public static function mask_ip(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return (string) preg_replace('/\.\d+$/', '.0', $ip);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);

            return $packed === false ? '' : (string) inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10));
        }

        return '';
    }
}

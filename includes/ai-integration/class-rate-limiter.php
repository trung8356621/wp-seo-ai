<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Fixed-window request counters shared by every PHP worker.
 *
 * Each hit is a single INSERT … ON DUPLICATE KEY UPDATE on the bucket row, so concurrent requests are counted by
 * the database rather than by read-modify-write in PHP. Expired rows are removed opportunistically; no WP-Cron
 * event is scheduled.
 */
final class Rate_Limiter
{
    public const PRUNE_GRACE = 600;

    /**
     * Counts one hit and returns the total for the current window.
     *
     * @return array{count: int, retry_after: int}
     */
    public static function hit(string $bucket, int $window): array
    {
        global $wpdb;

        $now = time();
        $start = $now - $now % $window;
        $expires = $start + $window;
        $key = substr($bucket, 0, 100).'@'.$start;
        $table = Integration::rate_limit_table();

        $ok = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (bucket, hits, expires_at) VALUES (%s, 1, %d) ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)",
            $key,
            $expires
        ));
        if ($ok === false) {
            error_log('omi-ai: rate limiter storage unavailable');

            // Fail closed: a storage error must not switch the limit off.
            return ['count' => PHP_INT_MAX, 'retry_after' => $window];
        }
        // One affected row means the bucket was created by this hit; otherwise LAST_INSERT_ID() carries the new total.
        $count = (int) $wpdb->rows_affected === 1 ? 1 : (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');

        if (random_int(1, 200) === 1) {
            self::prune();
        }

        return ['count' => $count, 'retry_after' => max(1, $expires - $now)];
    }

    /**
     * Current total without counting a hit.
     */
    public static function peek(string $bucket, int $window): int
    {
        global $wpdb;

        $now = time();

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT hits FROM '.Integration::rate_limit_table().' WHERE bucket = %s',
            substr($bucket, 0, 100).'@'.($now - $now % $window)
        ));
    }

    /**
     * Deletes counters that expired more than PRUNE_GRACE seconds ago.
     */
    public static function prune(): int
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM '.Integration::rate_limit_table().' WHERE expires_at < %d LIMIT 5000',
            time() - self::PRUNE_GRACE
        ));
    }
}

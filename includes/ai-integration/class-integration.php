<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Feature switch and storage for the opt-in AI Integration connection (REST namespace omi-ai/v1).
 *
 * Independent of SEO-OPS: credentials, scopes and audit trail never reuse the legacy read/write tokens.
 */
final class Integration
{
    public const NAMESPACE = 'omi-ai/v1';

    public const OPTION_ENABLED = 'omi_ai_integration_enabled';

    public const OPTION_DB_VERSION = 'omi_ai_db_version';

    public const DB_VERSION = '2';

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'upgrade_schema'], 1);
        add_action('admin_init', [self::class, 'upgrade_schema'], 1);
        add_action('rest_api_init', [Gateway::class, 'register_routes']);
        add_action('admin_init', [Admin::class, 'handle_post']);
        add_action('admin_init', [\OmiSeoAiBridge\Runtime_Mode::class, 'handle_settings_post']);
        add_action('admin_notices', [\OmiSeoAiBridge\Runtime_Mode::class, 'admin_notice']);
    }

    public static function enabled(): bool
    {
        return get_option(self::OPTION_ENABLED, '0') === '1';
    }

    public static function set_enabled(bool $enabled): void
    {
        if ($enabled) {
            self::ensure_schema();
        }
        update_option(self::OPTION_ENABLED, $enabled ? '1' : '0', false);
    }

    public static function connections_table(): string
    {
        global $wpdb;

        return $wpdb->prefix.'omi_ai_connections';
    }

    public static function audit_table(): string
    {
        global $wpdb;

        return $wpdb->prefix.'omi_ai_audit_log';
    }

    public static function rate_limit_table(): string
    {
        global $wpdb;

        return $wpdb->prefix.'omi_ai_rate_limits';
    }

    /**
     * Sites that enabled the feature on an older schema get new tables without being switched off and on.
     */
    public static function upgrade_schema(): void
    {
        if (self::enabled() && ! self::schema_ready()) {
            self::ensure_schema();
        }
    }

    /**
     * Tables are created only when an administrator turns the feature on (or on upgrade of an enabled site).
     */
    public static function ensure_schema(): void
    {
        if (get_option(self::OPTION_DB_VERSION, '') === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $connections = self::connections_table();
        $audit = self::audit_table();

        dbDelta("CREATE TABLE {$connections} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  label varchar(100) NOT NULL DEFAULT '',
  key_prefix char(8) NOT NULL,
  secret_hash char(64) NOT NULL,
  scopes longtext NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'active',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  rotated_at datetime NULL DEFAULT NULL,
  last_used_at datetime NULL DEFAULT NULL,
  revoked_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY key_prefix (key_prefix),
  KEY status (status)
) {$charset};");

        dbDelta("CREATE TABLE {$audit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
  key_prefix varchar(8) NOT NULL DEFAULT '',
  method varchar(10) NOT NULL DEFAULT '',
  route varchar(191) NOT NULL DEFAULT '',
  resource varchar(64) NOT NULL DEFAULT '',
  operation varchar(64) NOT NULL DEFAULT '',
  object_id varchar(64) NOT NULL DEFAULT '',
  status smallint(5) unsigned NOT NULL DEFAULT 0,
  outcome varchar(16) NOT NULL DEFAULT '',
  error_code varchar(64) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY connection_id (connection_id)
) {$charset};");

        $limits = self::rate_limit_table();
        dbDelta("CREATE TABLE {$limits} (
  bucket varchar(120) NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL,
  PRIMARY KEY  (bucket),
  KEY expires_at (expires_at)
) {$charset};");

        update_option(self::OPTION_DB_VERSION, self::DB_VERSION, false);
    }

    public static function schema_ready(): bool
    {
        return get_option(self::OPTION_DB_VERSION, '') === self::DB_VERSION;
    }
}

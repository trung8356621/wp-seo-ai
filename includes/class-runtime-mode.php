<?php

declare(strict_types=1);

namespace OmiSeoAiBridge;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Decides whether SEO-OPS features run on this site.
 *
 * seo_ops    — legacy behaviour: sync/outbox/push, frontend helpers, WP-Cron blocking and revision disabling by default.
 * standalone — plugin only provides its admin tools, shortcodes and the opt-in AI Integration; nothing is sent to
 *              SEO-OPS, WP-Cron and revisions stay as WordPress configures them unless an admin opts in.
 * auto       — SEO-OPS sync when SEO-OPS tokens or a Laravel URL are configured, otherwise standalone. WP-Cron
 *              blocking and revision disabling are never switched on by auto: they need the explicit seo_ops mode
 *              (which upgraded SEO-OPS sites are pinned to) or an explicit per-feature choice.
 */
final class Runtime_Mode
{
    public const OPTION_MODE = 'omi_seo_ai_runtime_mode';

    public const OPTION_BLOCK_WP_CRON = 'omi_seo_ai_block_wp_cron';

    public const OPTION_MIGRATED = 'omi_seo_ai_runtime_migrated';

    public const MODES = ['auto', 'seo_ops', 'standalone'];

    public const SETTINGS_NONCE = 'omi_seo_ai_runtime_settings';

    public static function configured_mode(): string
    {
        $mode = (string) get_option(self::OPTION_MODE, 'auto');

        return in_array($mode, self::MODES, true) ? $mode : 'auto';
    }

    public static function legacy_configured(): bool
    {
        return omi_seo_ai_bridge_is_connected() || omi_seo_ai_bridge_laravel_api_url() !== '';
    }

    public static function is_seo_ops(): bool
    {
        return match (self::configured_mode()) {
            'seo_ops' => true,
            'standalone' => false,
            default => self::legacy_configured(),
        };
    }

    /**
     * Tri-state option: '1' / '0' when an admin chose explicitly, otherwise on only in the explicit seo_ops mode.
     * Entering SEO-OPS tokens on an auto site therefore never starts blocking WP-Cron or disabling revisions.
     */
    public static function flag(string $option): bool
    {
        $value = get_option($option, null);
        if ($value === '1' || $value === '0') {
            return $value === '1';
        }

        return self::configured_mode() === 'seo_ops';
    }

    /**
     * Auto site that is connected to SEO-OPS: sync runs, but the SEO-OPS-only WP-Cron/revision behaviour is off
     * until an administrator chooses it, so say so where they manage the plugin.
     */
    public static function admin_notice(): void
    {
        if (! current_user_can('manage_options') || self::configured_mode() !== 'auto' || ! self::legacy_configured()) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen !== null && $screen->id !== 'plugins' && ! str_contains((string) $screen->id, 'omi-seo-ai')) {
            return;
        }
        printf(
            '<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
            esc_html__('WP SEO AI Bridge đang ở chế độ Tự động và đã có kết nối SEO-OPS: đồng bộ SEO-OPS đang chạy, nhưng plugin KHÔNG chặn WP-Cron và KHÔNG tắt revision. Chọn chế độ SEO-OPS (hoặc bật từng mục) nếu website cần hành vi này.', 'omi-seo-ai-bridge'),
            esc_url(admin_url('admin.php?page=omi-seo-ai-integration')),
            esc_html__('Cài đặt chế độ vận hành', 'omi-seo-ai-bridge')
        );
    }

    public static function block_wp_cron(): bool
    {
        return self::flag(self::OPTION_BLOCK_WP_CRON);
    }

    public static function revisions_disabled(): bool
    {
        return self::flag(Revision_Manager::OPTION_DISABLED);
    }

    /**
     * One-time upgrade step: sites already connected to SEO-OPS keep their effective behaviour pinned,
     * so later token or URL edits never silently switch cron/revision handling.
     */
    public static function migrate(): void
    {
        if (get_option(self::OPTION_MIGRATED, '') !== '') {
            return;
        }
        if (self::configured_mode() === 'auto' && self::legacy_configured()) {
            update_option(self::OPTION_MODE, 'seo_ops', false);
            if (get_option(self::OPTION_BLOCK_WP_CRON, null) === null) {
                add_option(self::OPTION_BLOCK_WP_CRON, '1', '', false);
            }
            if (get_option(Revision_Manager::OPTION_DISABLED, null) === null) {
                add_option(Revision_Manager::OPTION_DISABLED, '1', '', false);
            }
        }
        update_option(self::OPTION_MIGRATED, OMI_SEO_AI_BRIDGE_VERSION, false);
    }

    /**
     * Standalone frontend: plugin styles load only on pages that actually render its shortcodes.
     */
    public static function register_lazy_frontend_assets(): void
    {
        remove_action('wp_enqueue_scripts', [Faq_Shortcode::class, 'enqueue_assets']);
        remove_action('wp_enqueue_scripts', [Cta_Shortcode::class, 'enqueue']);

        add_filter('do_shortcode_tag', static function ($output, string $tag) {
            if ($tag === 'omi_faq' && is_string($output) && $output !== '') {
                Faq_Shortcode::enqueue_assets();
            }
            if ($tag === 'seo_ops_cta' && is_string($output) && $output !== '') {
                Cta_Shortcode::enqueue();
            }

            return $output;
        }, 10, 2);
        $enqueueWhenRendered = static function ($html) {
            if (is_string($html) && str_contains($html, 'omi-faq-container')) {
                Faq_Shortcode::enqueue_assets();
            }

            return $html;
        };
        add_filter('the_content', $enqueueWhenRendered, 13);
        add_filter('term_description', $enqueueWhenRendered, 13);
    }

    public static function handle_settings_post(): void
    {
        if (! is_admin() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || ! isset($_POST['omi_seo_ai_runtime_save'])) {
            return;
        }
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('Bạn không có quyền thực hiện thao tác này.', 'omi-seo-ai-bridge'), '', ['response' => 403]);
        }
        check_admin_referer(self::SETTINGS_NONCE);

        $mode = sanitize_key((string) wp_unslash($_POST['omi_seo_ai_runtime_mode'] ?? 'auto'));
        update_option(self::OPTION_MODE, in_array($mode, self::MODES, true) ? $mode : 'auto', false);
        foreach ([
            'omi_seo_ai_block_wp_cron' => self::OPTION_BLOCK_WP_CRON,
            'omi_seo_ai_revisions_disabled' => Revision_Manager::OPTION_DISABLED,
        ] as $field => $option) {
            $choice = sanitize_key((string) wp_unslash($_POST[$field] ?? 'default'));
            if ($choice === 'on' || $choice === 'off') {
                update_option($option, $choice === 'on' ? '1' : '0', false);
            } else {
                delete_option($option);
            }
        }

        wp_safe_redirect(add_query_arg(['page' => 'omi-seo-ai-integration', 'runtime_saved' => '1'], admin_url('admin.php')));
        exit;
    }
}

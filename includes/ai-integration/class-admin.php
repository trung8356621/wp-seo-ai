<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Admin actions for the AI Integration page (manage_options + nonce on every action).
 *
 * A newly created or rotated key is rendered in the response to that POST only; it is not stored in plaintext,
 * not put in a transient and not placed in a redirect URL.
 */
final class Admin
{
    public const PAGE = 'omi-seo-ai-integration';

    public const NONCE = 'omi_ai_admin';

    /** @var array{key: string, label: string}|null */
    public static ?array $revealed = null;

    public static string $notice = '';

    public static function handle_post(): void
    {
        if (! is_admin() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || ! isset($_POST['omi_ai_action'])) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key((string) wp_unslash($_GET['page'])) : '';
        if ($page !== self::PAGE) {
            return;
        }
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('Bạn không có quyền thực hiện thao tác này.', 'omi-seo-ai-bridge'), '', ['response' => 403]);
        }
        check_admin_referer(self::NONCE);

        $action = sanitize_key((string) wp_unslash($_POST['omi_ai_action']));
        $id = isset($_POST['connection_id']) ? absint($_POST['connection_id']) : 0;

        switch ($action) {
            case 'enable':
            case 'disable':
                Integration::set_enabled($action === 'enable');
                self::redirect($action === 'enable' ? 'enabled' : 'disabled');
                // no break
            case 'create':
            case 'rotate':
                if (! Integration::schema_ready()) {
                    self::redirect('not_enabled');
                }
                if (! self::claim_request()) {
                    self::$notice = 'duplicate';

                    return;
                }
                $result = $action === 'create'
                    ? Connection_Store::create(
                        (string) wp_unslash($_POST['label'] ?? ''),
                        self::posted_scopes(),
                        get_current_user_id()
                    )
                    : Connection_Store::rotate($id);
                if ($result instanceof \WP_Error) {
                    self::$notice = $result->get_error_code();

                    return;
                }
                self::$revealed = ['key' => $result['key'], 'label' => (string) $result['connection']['label']];
                self::$notice = $action === 'create' ? 'created' : 'rotated';

                return;
            case 'update':
                self::redirect(Connection_Store::update($id, (string) wp_unslash($_POST['label'] ?? ''), self::posted_scopes()) ? 'updated' : 'failed');
                // no break
            case 'proxies':
                update_option(Client_Ip::OPTION_TRUSTED_PROXIES, implode("\n", Client_Ip::parse((string) wp_unslash($_POST['trusted_proxies'] ?? ''))), false);
                self::redirect('proxies');
                // no break
            case 'disable_key':
            case 'enable_key':
            case 'revoke':
                $status = [
                    'disable_key' => Connection_Store::STATUS_DISABLED,
                    'enable_key' => Connection_Store::STATUS_ACTIVE,
                    'revoke' => Connection_Store::STATUS_REVOKED,
                ][$action];
                self::redirect(Connection_Store::set_status($id, $status) ? $action : 'failed');
        }
    }

    /**
     * Only scopes that exist in the registry can be granted.
     *
     * @return list<string>
     */
    private static function posted_scopes(): array
    {
        $posted = isset($_POST['scopes']) && is_array($_POST['scopes'])
            ? array_map('strval', (array) wp_unslash($_POST['scopes']))
            : [];

        return Scopes::normalize(array_values(array_intersect(
            $posted,
            array_keys(Scopes::available(Resource_Registry::instance()))
        )));
    }

    /**
     * Prevents a browser resubmit of the same form from issuing a second key.
     */
    private static function claim_request(): bool
    {
        $requestId = isset($_POST['request_id']) ? sanitize_key((string) wp_unslash($_POST['request_id'])) : '';
        if ($requestId === '') {
            return false;
        }
        $key = 'omi_ai_req_'.md5(get_current_user_id().':'.$requestId);
        if (get_transient($key) !== false) {
            return false;
        }
        set_transient($key, 1, DAY_IN_SECONDS);

        return true;
    }

    /**
     * @return never
     */
    private static function redirect(string $notice): void
    {
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'omi_ai_notice' => $notice], admin_url('admin.php')));
        exit;
    }
}

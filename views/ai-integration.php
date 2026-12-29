<?php
/**
 * AI Integration: kết nối AI độc lập (omi-ai/v1) + chế độ vận hành.
 *
 * @package OmiSeoAiBridge
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

use OmiSeoAiBridge\AiIntegration\Admin;
use OmiSeoAiBridge\AiIntegration\Audit_Log;
use OmiSeoAiBridge\AiIntegration\Client_Ip;
use OmiSeoAiBridge\AiIntegration\Connection_Store;
use OmiSeoAiBridge\AiIntegration\Gateway;
use OmiSeoAiBridge\AiIntegration\Integration;
use OmiSeoAiBridge\AiIntegration\Resource_Registry;
use OmiSeoAiBridge\AiIntegration\Scopes;
use OmiSeoAiBridge\Revision_Manager;
use OmiSeoAiBridge\Runtime_Mode;

$enabled = Integration::enabled() && Integration::schema_ready();
$available = Scopes::available(Resource_Registry::instance());
$registry = Resource_Registry::instance()->all();
$connections = Integration::schema_ready() ? Connection_Store::all() : [];
$audit = Audit_Log::recent(50);
$notice = Admin::$notice !== ''
    ? Admin::$notice
    : (isset($_GET['omi_ai_notice']) ? sanitize_key((string) wp_unslash($_GET['omi_ai_notice'])) : '');
$messages = [
    'enabled' => ['success', 'Đã bật AI Integration.'],
    'disabled' => ['success', 'Đã tắt AI Integration. Mọi request tới omi-ai/v1 sẽ trả 404.'],
    'created' => ['success', 'Đã tạo kết nối.'],
    'rotated' => ['success', 'Đã đổi key. Key cũ hết hiệu lực ngay.'],
    'updated' => ['success', 'Đã cập nhật quyền.'],
    'disable_key' => ['success', 'Đã tạm tắt key.'],
    'enable_key' => ['success', 'Đã bật lại key.'],
    'revoke' => ['success', 'Đã thu hồi key vĩnh viễn.'],
    'proxies' => ['success', 'Đã lưu danh sách proxy tin cậy.'],
    'duplicate' => ['warning', 'Yêu cầu này đã được xử lý trước đó; không tạo thêm key.'],
    'not_enabled' => ['error', 'Cần bật AI Integration trước.'],
    'omi_ai_label_required' => ['error', 'Cần nhập tên kết nối.'],
    'failed' => ['error', 'Thao tác không thành công.'],
];
$requestId = wp_generate_password(20, false);
$statusLabels = [
    Connection_Store::STATUS_ACTIVE => 'Đang hoạt động',
    Connection_Store::STATUS_DISABLED => 'Tạm tắt',
    Connection_Store::STATUS_REVOKED => 'Đã thu hồi',
];
$scopeCheckboxes = static function (array $granted) use ($available, $registry): void {
    $byResource = [];
    foreach ($available as $scope => $meta) {
        $byResource[$meta['resource']][$scope] = $meta;
    }
    foreach ($byResource as $resourceId => $scopes) {
        echo '<fieldset style="margin:0 0 8px;"><strong>'.esc_html((string) ($registry[$resourceId]['label'] ?? $resourceId)).'</strong> <code>'.esc_html($resourceId).'</code><br />';
        foreach ($scopes as $scope => $meta) {
            printf(
                '<label style="margin-right:14px;"><input type="checkbox" name="scopes[]" value="%1$s" %2$s /> %3$s <code>%1$s</code></label>',
                esc_attr($scope),
                checked(in_array($scope, $granted, true), true, false),
                esc_html($meta['label'])
            );
        }
        echo '</fieldset>';
    }
};
$triState = static function (string $name, string $option): void {
    $value = get_option($option, null);
    $current = $value === '1' ? 'on' : ($value === '0' ? 'off' : 'default');
    echo '<select name="'.esc_attr($name).'">';
    foreach (['default' => 'Theo chế độ (chỉ bật ở chế độ SEO-OPS)', 'on' => 'Bật', 'off' => 'Tắt'] as $key => $label) {
        echo '<option value="'.esc_attr($key).'" '.selected($current, $key, false).'>'.esc_html($label).'</option>';
    }
    echo '</select>';
};
?>
<div class="wrap omi-seo-ai-bridge-wrap">
    <?php if (isset($messages[$notice])) : ?>
        <div class="notice notice-<?php echo esc_attr($messages[$notice][0]); ?> omi-seo-ai-notice"><p><?php echo esc_html($messages[$notice][1]); ?></p></div>
    <?php endif; ?>
    <?php if (isset($_GET['runtime_saved'])) : ?>
        <div class="notice notice-success omi-seo-ai-notice"><p>Đã lưu chế độ vận hành.</p></div>
    <?php endif; ?>

    <?php if (Admin::$revealed !== null) : ?>
        <div class="omi-seo-ai-bridge-card" style="border-left:4px solid #d63638;">
            <h2>Key cho “<?php echo esc_html(Admin::$revealed['label']); ?>”</h2>
            <p><strong>Key chỉ hiển thị một lần.</strong> Sao chép và lưu vào nơi an toàn của hệ thống AI ngay bây giờ; plugin chỉ lưu bản băm và không thể hiển thị lại.</p>
            <p><input type="text" readonly class="large-text code" value="<?php echo esc_attr(Admin::$revealed['key']); ?>" onclick="this.select();" autocomplete="off" /></p>
        </div>
    <?php endif; ?>

    <div class="omi-seo-ai-bridge-card">
        <h2>AI Integration</h2>
        <p class="omi-seo-ai-bridge-subtitle">
            Kết nối riêng cho hệ thống AI của khách qua REST <code><?php echo esc_html(rest_url(Integration::NAMESPACE.'/')); ?></code>.
            Mỗi kết nối có key riêng, chỉ được thao tác trên resource/quyền đã cấp; không dùng token SEO-OPS,
            không gọi được updater, xóa media, thay đổi cài đặt hệ thống hay endpoint nội bộ SEO-OPS.
        </p>
        <p>
            <strong>Trạng thái:</strong>
            <?php echo $enabled ? 'Đang bật' : 'Đang tắt (mặc định) — các route omi-ai/v1 không tồn tại.'; ?>
        </p>
        <form method="post" action="">
            <?php wp_nonce_field(Admin::NONCE); ?>
            <input type="hidden" name="omi_ai_action" value="<?php echo $enabled ? 'disable' : 'enable'; ?>" />
            <button type="submit" class="button <?php echo $enabled ? '' : 'button-primary'; ?>"><?php echo $enabled ? 'Tắt AI Integration' : 'Bật AI Integration'; ?></button>
        </form>
        <p class="description">Gửi key qua header <code>Authorization: Bearer omiai_…</code> hoặc <code>X-Omi-AI-Key: omiai_…</code>. Bắt đầu bằng <code>GET /discovery</code> để xem resource được cấp quyền.</p>
        <p class="description">
            Giới hạn: <?php echo (int) Gateway::RATE_LIMIT_PER_MINUTE; ?> request/phút cho mỗi kết nối (đổi key không đặt lại bộ đếm).
            Request không có key hợp lệ: <?php echo (int) Gateway::UNAUTH_PER_IP_LIMIT; ?> request/<?php echo (int) (Gateway::UNAUTH_WINDOW / 60); ?> phút cho mỗi IP và <?php echo (int) Gateway::UNAUTH_GLOBAL_LIMIT; ?> cho toàn site; không ảnh hưởng key hợp lệ dùng chung IP. Vượt giới hạn trả HTTP 429 kèm <code>Retry-After</code>.
        </p>
        <?php if ($enabled) : ?>
            <form method="post" action="">
                <?php wp_nonce_field(Admin::NONCE); ?>
                <input type="hidden" name="omi_ai_action" value="proxies" />
                <p>
                    <label for="omi-ai-trusted-proxies"><strong>Proxy tin cậy</strong> (IP hoặc CIDR, mỗi dòng một mục)</label><br />
                    <textarea id="omi-ai-trusted-proxies" name="trusted_proxies" rows="3" cols="50" class="code"><?php echo esc_textarea(implode("\n", Client_Ip::parse((string) get_option(Client_Ip::OPTION_TRUSTED_PROXIES, '')))); ?></textarea>
                </p>
                <p class="description">Để trống nếu website không đứng sau reverse proxy/CDN. Chỉ khi request đến từ một địa chỉ trong danh sách này, plugin mới đọc <code>X-Forwarded-For</code> để xác định IP khách; ngược lại header này bị bỏ qua.</p>
                <p><button type="submit" class="button">Lưu proxy tin cậy</button></p>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($enabled) : ?>
        <div class="omi-seo-ai-bridge-card">
            <h2>Tạo kết nối mới</h2>
            <?php if ($available === []) : ?>
                <p>Chưa có resource nào được plugin khác đăng ký (action <code>omi_ai_register_resources</code>).</p>
            <?php else : ?>
                <form method="post" action="">
                    <?php wp_nonce_field(Admin::NONCE); ?>
                    <input type="hidden" name="omi_ai_action" value="create" />
                    <input type="hidden" name="request_id" value="<?php echo esc_attr($requestId); ?>" />
                    <p><label>Tên kết nối <input type="text" name="label" maxlength="100" required class="regular-text" /></label></p>
                    <p class="description">Mặc định không có quyền nào. Chỉ chọn những quyền hệ thống AI thực sự cần.</p>
                    <?php $scopeCheckboxes([]); ?>
                    <p><button type="submit" class="button button-primary">Tạo key</button></p>
                </form>
            <?php endif; ?>
        </div>

        <div class="omi-seo-ai-bridge-card">
            <h2>Kết nối hiện có</h2>
            <?php if ($connections === []) : ?>
                <p>Chưa có kết nối.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead><tr><th>Tên</th><th>Key</th><th>Trạng thái</th><th>Quyền</th><th>Tạo lúc (UTC)</th><th>Dùng gần nhất (UTC)</th><th>Thao tác</th></tr></thead>
                    <tbody>
                    <?php foreach ($connections as $connection) : ?>
                        <?php $revoked = $connection['status'] === Connection_Store::STATUS_REVOKED; ?>
                        <tr>
                            <td><?php echo esc_html((string) $connection['label']); ?></td>
                            <td><code>omiai_<?php echo esc_html((string) $connection['key_prefix']); ?>_…</code></td>
                            <td><?php echo esc_html($statusLabels[$connection['status']] ?? (string) $connection['status']); ?></td>
                            <td><?php echo $connection['scopes'] === [] ? '—' : '<code>'.implode('</code><br /><code>', array_map('esc_html', $connection['scopes'])).'</code>'; ?></td>
                            <td><?php echo esc_html((string) $connection['created_at']); ?></td>
                            <td><?php echo esc_html((string) ($connection['last_used_at'] ?? '—')); ?></td>
                            <td>
                                <?php if (! $revoked) : ?>
                                    <details>
                                        <summary>Sửa quyền</summary>
                                        <form method="post" action="">
                                            <?php wp_nonce_field(Admin::NONCE); ?>
                                            <input type="hidden" name="omi_ai_action" value="update" />
                                            <input type="hidden" name="connection_id" value="<?php echo esc_attr((string) $connection['id']); ?>" />
                                            <p><input type="text" name="label" value="<?php echo esc_attr((string) $connection['label']); ?>" maxlength="100" required /></p>
                                            <?php $scopeCheckboxes($connection['scopes']); ?>
                                            <p><button type="submit" class="button">Lưu quyền</button></p>
                                        </form>
                                    </details>
                                    <?php foreach ([
                                        'rotate' => ['Đổi key', 'Key hiện tại sẽ ngừng hoạt động ngay. Tiếp tục?'],
                                        $connection['status'] === Connection_Store::STATUS_ACTIVE ? 'disable_key' : 'enable_key' => [
                                            $connection['status'] === Connection_Store::STATUS_ACTIVE ? 'Tạm tắt' : 'Bật lại',
                                            '',
                                        ],
                                        'revoke' => ['Thu hồi', 'Thu hồi vĩnh viễn, không thể bật lại. Tiếp tục?'],
                                    ] as $action => [$label, $confirm]) : ?>
                                        <form method="post" action="" style="display:inline-block;margin:4px 4px 0 0;" <?php echo $confirm !== '' ? 'onsubmit="return confirm('.esc_attr(wp_json_encode($confirm)).');"' : ''; ?>>
                                            <?php wp_nonce_field(Admin::NONCE); ?>
                                            <input type="hidden" name="omi_ai_action" value="<?php echo esc_attr($action); ?>" />
                                            <input type="hidden" name="connection_id" value="<?php echo esc_attr((string) $connection['id']); ?>" />
                                            <input type="hidden" name="request_id" value="<?php echo esc_attr($requestId.'-'.$connection['id']); ?>" />
                                            <button type="submit" class="button button-small <?php echo $action === 'revoke' ? 'button-link-delete' : ''; ?>"><?php echo esc_html($label); ?></button>
                                        </form>
                                    <?php endforeach; ?>
                                <?php else : ?>
                                    <?php echo esc_html((string) $connection['revoked_at']); ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="omi-seo-ai-bridge-card">
            <h2>Nhật ký truy cập (50 gần nhất)</h2>
            <p class="description">Chỉ lưu metadata (không lưu key, header, query hay nội dung). IP được che octet cuối. Tự xóa sau <?php echo esc_html((string) max(1, (int) get_option(Audit_Log::OPTION_RETENTION_DAYS, 90))); ?> ngày; request không có key hợp lệ chỉ được ghi khi còn trong giới hạn và tự xóa sau <?php echo (int) Audit_Log::UNAUTH_RETENTION_DAYS; ?> ngày.</p>
            <?php if ($audit === []) : ?>
                <p>Chưa có request.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead><tr><th>Thời gian (UTC)</th><th>Key</th><th>Method</th><th>Route</th><th>Thao tác</th><th>HTTP</th><th>Kết quả</th><th>Mã lỗi</th><th>IP</th><th>ms</th></tr></thead>
                    <tbody>
                    <?php foreach ($audit as $row) : ?>
                        <tr>
                            <td><?php echo esc_html((string) $row['created_at']); ?></td>
                            <td><?php echo $row['key_prefix'] !== '' ? '<code>'.esc_html((string) $row['key_prefix']).'</code>' : '—'; ?></td>
                            <td><?php echo esc_html((string) $row['method']); ?></td>
                            <td><code><?php echo esc_html((string) $row['route']); ?></code></td>
                            <td><?php echo esc_html(trim($row['resource'].' '.$row['operation'])); ?></td>
                            <td><?php echo esc_html((string) $row['status']); ?></td>
                            <td><?php echo esc_html((string) $row['outcome']); ?></td>
                            <td><?php echo esc_html((string) $row['error_code']); ?></td>
                            <td><?php echo esc_html((string) $row['ip']); ?></td>
                            <td><?php echo esc_html((string) $row['duration_ms']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="omi-seo-ai-bridge-card">
        <h2>Chế độ vận hành</h2>
        <p class="omi-seo-ai-bridge-subtitle">
            <strong>SEO-OPS</strong>: đồng bộ với SEO-OPS, outbox, công cụ frontend, mặc định chặn WP-Cron và tắt revision (hành vi cũ).
            <strong>Độc lập</strong>: không gửi dữ liệu sang SEO-OPS, không chặn WP-Cron, không tắt revision, không nạp CSS frontend khi không dùng shortcode.
            <strong>Tự động</strong>: đồng bộ SEO-OPS nếu đã cấu hình token/URL SEO-OPS, ngược lại là Độc lập.
            Chế độ Tự động <strong>không bao giờ</strong> tự chặn WP-Cron hay tắt revision; hai hành vi này chỉ bật khi chọn chế độ SEO-OPS hoặc bật riêng từng mục bên dưới.
        </p>
        <p>
            Chế độ đã chọn: <strong><?php echo esc_html(['auto' => 'Tự động', 'seo_ops' => 'SEO-OPS', 'standalone' => 'Độc lập'][Runtime_Mode::configured_mode()]); ?></strong>;
            hiện tại: <strong><?php echo Runtime_Mode::is_seo_ops() ? 'đồng bộ SEO-OPS' : 'Độc lập'; ?></strong>;
            WP-Cron: <strong><?php echo Runtime_Mode::block_wp_cron() ? 'bị chặn bởi plugin' : 'hoạt động bình thường'; ?></strong>;
            Revision: <strong><?php echo Runtime_Mode::revisions_disabled() ? 'bị tắt bởi plugin' : 'theo cấu hình WordPress'; ?></strong>.
        </p>
        <form method="post" action="">
            <?php wp_nonce_field(Runtime_Mode::SETTINGS_NONCE); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Chế độ</th>
                    <td>
                        <select name="omi_seo_ai_runtime_mode">
                            <?php foreach (['auto' => 'Tự động', 'seo_ops' => 'SEO-OPS', 'standalone' => 'Độc lập'] as $key => $label) : ?>
                                <option value="<?php echo esc_attr($key); ?>" <?php selected(Runtime_Mode::configured_mode(), $key); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr><th scope="row">Chặn WP-Cron</th><td><?php $triState('omi_seo_ai_block_wp_cron', Runtime_Mode::OPTION_BLOCK_WP_CRON); ?></td></tr>
                <tr><th scope="row">Tắt revision</th><td><?php $triState('omi_seo_ai_revisions_disabled', Revision_Manager::OPTION_DISABLED); ?></td></tr>
            </table>
            <p><button type="submit" name="omi_seo_ai_runtime_save" value="1" class="button">Lưu chế độ vận hành</button></p>
        </form>
    </div>
</div>

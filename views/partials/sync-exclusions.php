<?php
declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

use OmiSeoAiBridge\Admin_Frontend_Edit_Link;
use OmiSeoAiBridge\Sync_Exclusions;

$omi_ex_result = isset($_GET['exclusions_result']) ? sanitize_key((string) wp_unslash($_GET['exclusions_result'])) : '';
$omi_ex_msg = isset($_GET['exclusions_msg']) ? sanitize_text_field((string) wp_unslash(rawurldecode((string) $_GET['exclusions_msg']))) : '';
$omi_ex_state = Sync_Exclusions::state();
$omi_ex_summary = is_array($omi_ex_state['summary'] ?? null) ? $omi_ex_state['summary'] : [];
$omi_ex_preserved = is_array($omi_ex_state['preserved'] ?? null) ? $omi_ex_state['preserved'] : [];
$omi_ex_pending = Sync_Exclusions::needs_reconcile();
$omi_ex_error = (string) ($omi_ex_state['last_error'] ?? '');
$omi_ex_next_retry = (int) ($omi_ex_state['next_retry_at'] ?? 0);
$omi_ex_acked_at = (int) ($omi_ex_state['acked_at'] ?? 0);
$omi_ex_reimport = count((array) get_option(Sync_Exclusions::OPTION_REIMPORT, []));

$omi_ex_selected_terms = [];
foreach (Sync_Exclusions::selected_term_ids() as $omi_ex_term_id) {
    $omi_ex_term = get_term($omi_ex_term_id);
    if ($omi_ex_term instanceof \WP_Term) {
        $omi_ex_selected_terms[] = Sync_Exclusions::term_option($omi_ex_term);
    }
}
$omi_ex_selected_posts = [];
foreach (Sync_Exclusions::selected_post_ids() as $omi_ex_post_id) {
    $omi_ex_post = get_post($omi_ex_post_id);
    if ($omi_ex_post instanceof \WP_Post) {
        $omi_ex_selected_posts[] = Sync_Exclusions::post_option($omi_ex_post);
    }
}

$omi_ex_picker = static function (string $kind, string $name, string $label, string $placeholder, array $selected): void {
    ?>
    <div class="omi-seo-ai-bridge-row">
        <label><?php echo esc_html($label); ?></label>
        <div class="omi-exclusion-picker" data-kind="<?php echo esc_attr($kind); ?>" data-name="<?php echo esc_attr($name); ?>">
            <ul class="omi-exclusion-picker__chips">
                <?php foreach ($selected as $item) : ?>
                    <li class="omi-exclusion-picker__chip" data-id="<?php echo esc_attr((string) $item['id']); ?>">
                        <span><?php echo esc_html($item['label']); ?></span>
                        <button type="button" class="omi-exclusion-picker__remove" aria-label="<?php esc_attr_e('Bỏ chọn', 'omi-seo-ai-bridge'); ?>">&times;</button>
                        <input type="hidden" name="<?php echo esc_attr($name); ?>[]" value="<?php echo esc_attr((string) $item['id']); ?>" />
                    </li>
                <?php endforeach; ?>
            </ul>
            <input type="search" class="omi-seo-ai-bridge-input omi-exclusion-picker__search" placeholder="<?php echo esc_attr($placeholder); ?>" autocomplete="off" />
            <ul class="omi-exclusion-picker__results" role="listbox" hidden></ul>
        </div>
    </div>
    <?php
};
?>
<div id="omi-sync-exclusions">
    <h3 style="margin: 0 0 12px;"><?php esc_html_e('Loại trừ đồng bộ SEO-OPS (WP Sync Exclusions)', 'omi-seo-ai-bridge'); ?></h3>
    <p class="description" style="margin-bottom: 16px;">
        <?php esc_html_e('Chuyên mục và bài viết được chọn sẽ không đồng bộ sang SEO-OPS và bị loại khỏi Viết lại, SEO Audit, gợi ý liên kết nội bộ và mọi quy trình tự động. Bài gốc trên WordPress (nội dung, URL, trạng thái xuất bản) không bị thay đổi. Bản sao chưa chỉnh sửa trên SEO-OPS sẽ được ẩn (xóa mềm); bản sao đã chỉnh sửa được giữ lại và cảnh báo bên dưới. Bỏ loại trừ sẽ khôi phục / nhập lại bài mà không tạo trùng.', 'omi-seo-ai-bridge'); ?>
    </p>

    <?php if ($omi_ex_result !== '') : ?>
        <div class="omi-seo-ai-bridge-notice<?php echo $omi_ex_result === 'ok' ? '' : ' omi-seo-ai-bridge-notice--warn'; ?>" role="status">
            <?php echo esc_html($omi_ex_msg); ?>
        </div>
    <?php endif; ?>

    <?php if ($omi_ex_pending) : ?>
        <div class="omi-seo-ai-bridge-notice omi-seo-ai-bridge-notice--warn" role="status">
            <?php
            echo esc_html(__('Loại trừ chưa được SEO-OPS xác nhận — plugin tự thử lại.', 'omi-seo-ai-bridge'));
            if ($omi_ex_error !== '') {
                echo ' ' . esc_html($omi_ex_error);
            }
            if ($omi_ex_next_retry > time()) {
                echo ' ' . esc_html(sprintf(
                    /* translators: %s: local time of the next retry */
                    __('Lần thử tiếp theo: %s.', 'omi-seo-ai-bridge'),
                    wp_date('H:i:s d/m/Y', $omi_ex_next_retry)
                ));
            }
            ?>
        </div>
    <?php elseif ($omi_ex_acked_at > 0) : ?>
        <p class="description" style="margin-bottom: 12px;">
            <?php
            echo esc_html(sprintf(
                /* translators: 1: time, 2: excluded, 3: soft deleted, 4: preserved, 5: not imported */
                __('Đã đồng bộ với SEO-OPS lúc %1$s — %2$d bài loại trừ: %3$d bản sao đã ẩn, %4$d được giữ lại, %5$d chưa từng nhập.', 'omi-seo-ai-bridge'),
                wp_date('H:i:s d/m/Y', $omi_ex_acked_at),
                (int) ($omi_ex_summary['excluded'] ?? 0),
                (int) ($omi_ex_summary['soft_deleted'] ?? 0),
                (int) ($omi_ex_summary['preserved'] ?? 0),
                (int) ($omi_ex_summary['not_imported'] ?? 0)
            ));
            if ($omi_ex_reimport > 0) {
                echo ' ' . esc_html(sprintf(
                    /* translators: %d: posts waiting to be re-imported */
                    __('%d bài đang chờ nhập lại vào SEO-OPS.', 'omi-seo-ai-bridge'),
                    $omi_ex_reimport
                ));
            }
            ?>
        </p>
    <?php endif; ?>

    <?php if ($omi_ex_preserved !== []) : ?>
        <div class="omi-seo-ai-bridge-notice omi-seo-ai-bridge-notice--warn omi-exclusion-preserved" role="alert">
            <strong>
                <?php
                echo esc_html(sprintf(
                    /* translators: %d: number of preserved articles */
                    __('%d bài bị loại trừ nhưng vẫn được giữ trên SEO-OPS vì đã có chỉnh sửa hoặc dữ liệu quy trình. Hãy xử lý trực tiếp trong SEO-OPS:', 'omi-seo-ai-bridge'),
                    (int) ($omi_ex_state['preserved_total'] ?? count($omi_ex_preserved))
                ));
                ?>
            </strong>
            <ul>
                <?php foreach ($omi_ex_preserved as $omi_ex_row) : ?>
                    <?php
                    $omi_ex_wp_id = (int) ($omi_ex_row['wp_post_id'] ?? 0);
                    $omi_ex_url = Admin_Frontend_Edit_Link::laravel_edit_url_for_post($omi_ex_wp_id);
                    $omi_ex_title = (string) ($omi_ex_row['title'] ?? '');
                    if ($omi_ex_title === '') {
                        $omi_ex_title = (string) get_the_title($omi_ex_wp_id);
                    }
                    ?>
                    <li>
                        <?php echo esc_html(sprintf('%s (WP #%d)', $omi_ex_title !== '' ? $omi_ex_title : __('(không tiêu đề)', 'omi-seo-ai-bridge'), $omi_ex_wp_id)); ?>
                        — <em><?php echo esc_html(implode('; ', (array) ($omi_ex_row['reason_labels'] ?? []))); ?></em>
                        <?php if ($omi_ex_url !== '') : ?>
                            — <a href="<?php echo esc_url($omi_ex_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Mở Edit Article trên SEO-OPS', 'omi-seo-ai-bridge'); ?></a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=omi-seo-ai-settings')); ?>" class="omi-seo-ai-bridge-form" style="width: 100%;">
        <?php wp_nonce_field('omi_seo_ai_bridge_save_settings'); ?>
        <?php
        $omi_ex_picker(
            'term',
            'omi_seo_sync_excluded_terms',
            __('Chuyên mục loại trừ (gồm chuyên mục con)', 'omi-seo-ai-bridge'),
            __('Tìm chuyên mục bài viết / sản phẩm…', 'omi-seo-ai-bridge'),
            $omi_ex_selected_terms
        );
        $omi_ex_picker(
            'post',
            'omi_seo_sync_excluded_posts',
            __('Bài viết / trang / sản phẩm loại trừ', 'omi-seo-ai-bridge'),
            __('Tìm theo tiêu đề hoặc ID…', 'omi-seo-ai-bridge'),
            $omi_ex_selected_posts
        );
        ?>
        <div class="omi-seo-ai-bridge-submit-wrap">
            <button type="submit" name="omi_seo_save_sync_exclusions" value="1" class="button button-primary">
                <?php esc_html_e('Lưu loại trừ & đồng bộ SEO-OPS', 'omi-seo-ai-bridge'); ?>
            </button>
            <?php if ($omi_ex_pending) : ?>
                <button type="submit" name="omi_seo_retry_sync_exclusions" value="1" class="button button-secondary" formnovalidate>
                    <?php esc_html_e('Thử đồng bộ lại ngay', 'omi-seo-ai-bridge'); ?>
                </button>
            <?php endif; ?>
        </div>
    </form>
</div>

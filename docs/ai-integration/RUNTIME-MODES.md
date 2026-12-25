# Chế độ vận hành và migration (1.0.97 → 1.1.0)

## 1. Ba chế độ

Cấu hình tại *TVH SEO AI → AI Integration → Chế độ vận hành* (`manage_options` + nonce). Option `omi_seo_ai_runtime_mode`.

| | `seo_ops` | `standalone` | `auto` (mặc định) |
|---|---|---|---|
| Đồng bộ SEO-OPS (change log, outbox, push, sync exclusions, taxonomy catalog, local SEO engine, post analysis) | Có | Không | `seo_ops` nếu đã có token SEO-OPS hoặc Laravel URL, ngược lại `standalone` |
| Gửi dữ liệu ra ngoài | Tới SEO-OPS như 1.0.97 | Không gửi gì tới SEO-OPS (updater chỉ hỏi GitHub Releases như mọi bản trước) | Theo chế độ thực tế |
| Chặn WP-Cron | Mặc định có | Mặc định không | **Không**, kể cả khi đang đồng bộ SEO-OPS |
| Tắt revisions | Mặc định có | Mặc định không | **Không**, kể cả khi đang đồng bộ SEO-OPS |
| CSS frontend | 3 file trên mọi trang (như 1.0.97) | Chỉ khi trang render FAQ/CTA | Theo chế độ thực tế |
| Virtual comments, nút sửa trên frontend cho admin | Có | Không | Theo chế độ thực tế |
| Shortcode FAQ/CTA, redirection, missed-schedule fixer, revision cleanup, updater | Có | Có | Có |
| Route legacy `omi-seo-ai/v1` | Có | Có (không có token → 401) | Có |
| AI Integration `omi-ai/v1` | Opt-in, độc lập với chế độ | Opt-in | Opt-in |

"Chặn WP-Cron" và "Tắt revision" là tùy chọn 3 trạng thái: *Theo chế độ* (xóa option; chỉ bật khi chế độ được chọn là `seo_ops`), *Bật* (`1`), *Tắt* (`0`). Admin có thể giữ `seo_ops` nhưng bỏ chặn cron, hoặc dùng `standalone` mà vẫn tắt revisions.

Hai hành vi can thiệp toàn site này chỉ xảy ra khi admin chủ động chọn `seo_ops` hoặc bật từng mục. Nhập token SEO-OPS ở chế độ `auto` chỉ bật đồng bộ; màn hình Plugins và màn hình addon hiện thông báo để admin chọn chế độ tường minh nếu cần hành vi cũ. (Trước bản sửa sau audit độc lập, `auto` + token tự chặn cron và tắt revisions — phát hiện RT-07.)

## 2. Migration khi nâng cấp

`Runtime_Mode::migrate()` chạy một lần ở `plugins_loaded` (đánh dấu bằng `omi_seo_ai_runtime_migrated = 1.1.0`):

- Site đang ở `auto` **và** đã có token SEO-OPS hoặc Laravel URL → ghim `omi_seo_ai_runtime_mode = seo_ops`, `omi_seo_ai_block_wp_cron = 1`, `omi_seo_revisions_disabled = 1` (chỉ khi admin chưa chọn). Hành vi giữ y như 1.0.97; sau này sửa token cũng không âm thầm đổi cron/revisions.
- Site chưa kết nối SEO-OPS → giữ `auto`, tức `standalone`. Không còn chặn cron hay tắt revisions.
- Không xóa dữ liệu, bảng hay option nào. AI Integration vẫn tắt cho tới khi admin bật.

## 3. Kết quả runtime trên lab

| Kịch bản | Evidence | Chế độ | Cron | Revisions | Hook SEO-OPS | Kết quả |
|---|---|---|---|---|---|---|
| 1.0.97 có token (baseline) | `runtime-1.0.97-legacy.json`, `acceptance-legacy-1.0.97.json` | — | bị chặn | tắt | có | 26/26 |
| Nâng cấp 1.1.0, có token, AI tắt (**legacy**) | `runtime-1.1.0-upgraded-legacy.json`, `acceptance-legacy-1.1.0-seo_ops.json` | `seo_ops` (ghim) | bị chặn | tắt | có | 26/26, không regression |
| 1.1.0 có token + AI bật (**both**) | `runtime-1.1.0-both.json`, `acceptance-legacy-1.1.0-both.json`, `acceptance-phase5-both.json` | `seo_ops` | bị chặn | tắt | có | legacy 31/31, Phase 5 148/148 |
| 1.1.0 site mới, không token, AI bật (**standalone**) | `runtime-1.1.0-standalone.json`, `assets-1.1.0-standalone.json`, `smoke-1.1.0-standalone.json`, `acceptance-phase5-standalone.json`, `acceptance-admin-ui-standalone.json` | `auto` → `standalone` | lên lịch được | bật (2/2) | không | Phase 5 148/148, admin UI 18/18 |

Trong mọi kịch bản `outbound_http_hosts` rỗng (lab bật `WP_HTTP_BLOCK_EXTERNAL`; không có request nào tới SEO-OPS).

Ma trận tổ hợp option (auto/seo_ops/standalone × có/không token × migration) được kiểm tra lại sau bản sửa bằng `tests/ai-integration/gateway-regression.php --suites=runtime` (RT-01…10).

## 4. Chuyển chế độ thủ công

- `seo_ops` → `standalone`: không mất dữ liệu; event cron SEO-OPS đã lên lịch chạy rỗng (xem `SECURITY-DEBT-LEGACY.md` R-4).
- `standalone` → `seo_ops`: các thành phần SEO-OPS đăng ký lại ở request kế tiếp.
- WP-CLI (chỉ dùng trong lab/khẩn cấp): `wp option update omi_seo_ai_runtime_mode standalone`.

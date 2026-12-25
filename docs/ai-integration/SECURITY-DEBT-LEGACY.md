# Security debt — token legacy SEO-OPS và các phát hiện có sẵn

Tài liệu này ghi riêng các rủi ro **đã tồn tại từ 1.0.97** mà 1.1.0 cố ý không sửa để giữ tương thích ngược với SEO-OPS Backend và Desktop Agent. Chúng không bị che giấu, không được "giải quyết" bằng AI Integration, và **không được cấp token legacy cho khách hàng hay hệ thống AI bên thứ ba**. Khách hàng chỉ nhận AI Integration key (`omi-ai/v1`).

Nguồn: `WP-SEO-AI-AUDIT-REPORT.md` (audit 1.0.97) và kiểm thử runtime lab `aozoom-lab/evidence/acceptance-legacy-*.json`.

## 1. Token legacy (`omi_seo_read_token`, `omi_seo_write_token`)

| # | Mức | Rủi ro | Bằng chứng | Trạng thái 1.1.0 | Hướng xử lý đề xuất (cần owner duyệt, phối hợp SEO-OPS) |
|---|---|---|---|---|---|
| L-1 | Cao | Write token có quyền gần như admin: cập nhật/trash mọi post ID thuộc mọi post type, xóa attachment vĩnh viễn, cài bản cập nhật plugin, ghi HTML không lọc | Audit WRITE-03/04; source `class-rest-controller.php` | Giữ nguyên | Allowlist post type, bỏ xóa vĩnh viễn, tách updater sang credential riêng |
| L-2 | Cao | Thao tác ghi chạy dưới danh nghĩa administrator có ID nhỏ nhất (`with_write_capabilities`) | Source | Giữ nguyên cho legacy; **không** dùng ở AI Integration (bài tạo qua gateway có `post_author = 0`) | Dùng user dịch vụ riêng có quyền tối thiểu |
| L-3 | Trung bình | Read token đọc mọi post ID và mọi taxonomy, kể cả private/draft và taxonomy không công khai | Audit READ-03/04/05/07, lặp lại không đổi ở suite legacy 1.1.0 | Giữ nguyên | Allowlist post type/taxonomy, lọc `post_status` |
| L-4 | Trung bình | Token lưu plaintext trong `wp_options`; HMAC fallback của outbox dẫn xuất từ read token | `class-site-sync-outbox.php` | Giữ nguyên | Lưu hash; khóa HMAC riêng |
| L-5 | Trung bình | Một cặp token cho toàn site: không có kết nối riêng, scope, lịch sử hay thu hồi từng client | Audit mục 3 | Giữ nguyên (AI Integration có đủ các tính năng này nhưng không áp dụng cho legacy) | Chuyển SEO-OPS sang mô hình connection có scope |
| L-6 | Trung bình | Response lỗi có `error_file` (đường dẫn máy chủ) kể cả khi tắt debug | `Rest_Debug::error_response()` | Giữ nguyên | Chỉ trả khi bật debug |
| L-7 | Thấp | `GET /omi-seo-ai/v1/plugin-update/check` trả 404 do khai báo `methods` sai | Audit UPD-01, suite legacy | Giữ nguyên để không đổi hợp đồng API | Sửa khi SEO-OPS xác nhận client dùng method nào |

Kiểm soát đã có, giữ nguyên: `hash_equals`, token rỗng luôn bị từ chối, không nhận token qua query string, read token không ghi được, write token không đọc heartbeat.

## 2. Hành vi runtime của chế độ `seo_ops`

| # | Mức | Phát hiện | Trạng thái 1.1.0 |
|---|---|---|---|
| R-1 | Cao | Chặn WP-Cron toàn site qua `pre_schedule_event` / `pre_reschedule_event` → bài hẹn giờ, WooCommerce, Action Scheduler mất lịch | Chỉ khi chế độ **được chọn tường minh** là `seo_ops` (hoặc admin bật từng mục). Site đã kết nối SEO-OPS khi nâng cấp được **ghim** `seo_ops` giữ hành vi cũ (`omi_seo_ai_block_wp_cron = 1`); admin tắt được trong *AI Integration → Chế độ vận hành*. Chế độ `auto` không bao giờ chặn cron, kể cả khi admin nhập token SEO-OPS sau này (sửa phát hiện RT-07 của audit độc lập; `gateway-regression.php` RT-02, RT-10). Site mới / `standalone`: không chặn |
| R-2 | Cao | Tắt revisions mặc định | Như R-1: chỉ ở `seo_ops` tường minh; `auto` + token giữ revisions |
| R-3 | Thấp | `remove_action('init', 'wp_cron')` không còn tác dụng từ WP 5.7 (cron spawn chạy ở `wp_loaded`). Chặn thực sự đến từ filter `pre_schedule_event` | Ghi nhận, không đổi |
| R-4 | Thấp | Event cron SEO-OPS (`omi_seo_ai_reconcile_sync_exclusions`, `omi_seo_ai_sync_changes_cleanup`, `omi_seo_ai_cleanup_sync_outbox`) đã lên lịch khi ở `seo_ops` vẫn còn sau khi chuyển `standalone`; handler không được đăng ký nên chạy rỗng | Vô hại. Xóa thủ công nếu muốn: `wp cron event delete <hook>` |
| R-5 | Trung bình | Bảng `wp_omi_seo_sync_outbox` không bao giờ được tạo (`maybe_install_table` được hook vào `init` priority 5 từ bên trong callback `init`) → log lỗi SQL "doesn't exist" | Lỗi có sẵn, giữ nguyên để không đổi hành vi SEO-OPS; cần SEO-OPS xác nhận trước khi sửa |
| R-6 | — | Fatal `ArgumentCountError` khi xóa term (callback `pre_delete_term` nhận 2 tham số từ WP 7.2) | **Đã sửa** trong 1.1.0 (`class-site-sync-change-log.php`), tương thích cả chữ ký cũ |
| R-7 | — | 3 CSS (`omi-align-fix`, `omi-faq-accordion`, `seo-ops-cta`) tải trên mọi trang | `seo_ops` giữ nguyên; `standalone` chỉ tải khi trang thực sự render FAQ/CTA (`assets-1.1.0-standalone.json`) |
| R-8 | — | Release 1.0.97 không khớp tag Git (bản vá `Admin_Frontend_Edit_Link` chỉ có trong ZIP) | **Đã đưa vào source**; build tái lập byte-identical (`RELEASE-1.1.0.md`) |

## 3. Môi trường (ngoài phạm vi code)

- Site `aozoom.test` từng được public qua Cloudflare Tunnel, làm lộ toàn bộ route addon ra internet (audit TUN-01). Chỉ bật tunnel khi cần.
- `aozoom.test` còn 4 bảng và 6 option của lần audit; giữ nguyên theo chỉ đạo, không dọn ngoài phạm vi.

## 4. Phát hiện của audit độc lập 1.1.0 (`independent-audit/INDEPENDENT-AUDIT-REPORT.md`)

| Phát hiện | Trạng thái | Xử lý | Kiểm thử trong repo |
|---|---|---|---|
| Bộ đếm lỗi/rate limit dùng transient read-modify-write, mất lượt khi nhiều worker (RL-01: 150 request song song đều 200) | Đã sửa | Bảng `omi_ai_rate_limits`, tăng nguyên tử bằng 1 câu SQL; lỗi lưu trữ → fail closed | RATE-03, 03b |
| Một request bị đếm 2–3 lần (permission callback chạy lại khi dựng header Allow) (CNT-01…03) | Đã sửa | Xác thực ghi nhớ theo đối tượng `WP_REST_Request` | RATE-01, 02 |
| Key giả từ một IP khóa luôn key hợp lệ dùng chung IP (LOCK-01, CNT-04) | Đã sửa | Key hợp lệ chỉ bị giới hạn theo kết nối; giới hạn IP chỉ áp cho request không có key hợp lệ | RATE-09…12, 16 |
| Khóa theo IP tin `X-Forwarded-For`/IP proxy chung (LOCK-02) | Đã sửa | Chỉ `REMOTE_ADDR`; XFF chỉ khi đến từ proxy tin cậy admin khai báo | RATE-14, 15 |
| 429 không có `Retry-After` | Đã sửa | Header `Retry-After` + `data.retry_after` | RATE-04, 10 |
| Audit log ghi không giới hạn request ẩn danh (AUD-01) | Đã sửa | Tối đa 31 dòng / IP / 300 giây, 601 toàn site; giữ 7 ngày | AUDIT-01…04 |
| `auto` + admin nhập token SEO-OPS → tự chặn WP-Cron, tắt revisions (RT-07) | Đã sửa | Xem R-1/R-2; notice ở màn hình Plugins/addon khi `auto` đang đồng bộ SEO-OPS | RT-01…10 |
| Route legacy vẫn đăng ký khi không cấu hình token | Giữ nguyên (tương thích ngược) | Token rỗng không bao giờ được chấp nhận; AI key không dùng được ở route legacy | LEG-01…06 |
| OpenAPI khai báo POST/PUT cho update, thiếu 401/403/409/413/429 | Đã sửa | Update chỉ `PATCH`; `openapi.yaml` bổ sung mã lỗi, `Retry-After`, limits | SCOPE-08, 09; luminvora CON-02, 03 |
| Trùng fitment rule: private/draft, status-only, tạo song song (BUG-DUP-01/02, RACE-01) | Đã sửa (luminvora) | Định danh trên mọi status chưa xóa, mọi đường ghi, khóa MySQL dùng chung | luminvora FR-01…21 |
| Create product/taxonomy copy song song đều 201 (RACE-02, RACE-03b) | Đã sửa (luminvora) | 201 chỉ cho request tạo; còn lại 409 + `existing_id`, `copy_id` | luminvora PC-RACE-01, TC-RACE-01 |
| Scope matrix ghi kses ở adapter | Đã sửa (tài liệu) | Ghi đúng: kses của WordPress core vì request gateway không có user | luminvora DL-G-01, PC-G-01 |

Chạy lại bộ kiểm thử của auditor (`repro-audit`) sau khi sửa — chỉ để đối chiếu, không thay independent retest: BUG-DUP-01, RACE-01, RACE-02, RB-PUB-01, CNT-01…04 chuyển FAIL → PASS; LOCK-01 PASS. Các ca còn FAIL không phải lỗi sản phẩm:

- BUG-DUP-02 phụ thuộc bước trước: trước khi sửa, bước BUG-DUP-01 tạo được rule trùng nên publish rule private bị coi là trùng. Sau khi sửa, BUG-DUP-01 bị chặn (409), không còn rule trùng, nên publish rule private là hợp lệ (200). Kịch bản đúng (đổi status khi đã có rule trùng) do FR-08…14 kiểm tra.
- RACE-03 tạo copy cho product 60 vốn đã có copy thật (#202, tạo 2026-12-12) → cả 4 request 409 là đúng; RACE-03b trên product chưa có copy cho 1×201 + 3×409.
- RL-01: lab xử lý khoảng 112 request/phút, 150 request trải trên 2 cửa sổ (107 + 43), không cửa sổ nào vượt 120. RATE-03/03b đo chính xác theo cửa sổ.
- AUD-01 luôn ghi FAIL trong script; +30 dòng cho 30 request, nằm trong giới hạn 31/IP/cửa sổ. N-RB-05 gọi `profiles.json` không kèm `version` → 503 theo thiết kế (luminvora RB-P-03), không thuộc danh sách phát hiện.

## 5. Quy tắc vận hành bắt buộc

1. Không cấp, gửi, hay cấu hình token legacy cho khách hàng hoặc AI bên thứ ba.
2. Mọi tích hợp mới dùng AI Integration với scope tối thiểu, mỗi hệ thống một kết nối.
3. Không dùng API key / token production trong lab hay tài liệu.

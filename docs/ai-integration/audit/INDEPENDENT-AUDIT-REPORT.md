# Independent code & security audit — 2026-12-25

Phạm vi: WP SEO AI Bridge `feature/ai-integration` (HEAD `16c8462…`, plugin 1.1.0) và Luminvora `feature/aozoom-rest-sync` (HEAD `b695840…`).
Lab: `https://aozoom-lab.test:18443`, WordPress 7.2 / PHP 8.3.30 / WooCommerce 11.3.2, DB `luminvora_qa_20261225_1`.
Plugin trên lab khớp byte với source của branch (bỏ qua CRLF): 117 + 41 file, 0 khác biệt.
Ràng buộc: không sửa source, không deploy. Lab đã được khôi phục từ dump chụp trước audit (SHA-256 `AC733970…B4F6`).

## Kết luận: NO-GO cho production (cho phép tiếp tục ở staging)

Lớp bảo mật cốt lõi (xác thực, cô lập scope, rotate/revoke, chặn leo thang quyền) **đạt hoàn toàn**.
NO-GO vì các lỗi toàn vẹn dữ liệu fitment, rate limit/lockout sai so với thiết kế và có thể bị lạm dụng để DoS chéo tenant, và release chưa được commit/tag.

## Kết quả kiểm thử chạy lại trên lab

| Bộ test | Kết quả | Bằng chứng |
|---|---|---|
| Auth, scope, rotate/revoke, leo thang quyền | 53/53 PASS | `evidence/suite-auth.json` |
| Validation 7 API, native vs gateway, concurrency | 72/78 | `evidence/suite-domain.json` |
| Lạm dụng: lockout, rate limit, audit log | 3 phát hiện | `evidence/suite-abuse.json`, `evidence/probe-count.json` |
| Runtime mode, WP-Cron, revisions | 7 kịch bản, 1 rủi ro | `evidence/runtime-scenarios.json` |
| Tương thích legacy so với 1.0.97 | 18/18 PASS | `evidence/suite-legacy.json` |
| Build lại release (2 lần, ngoài source) | SHA giống nhau | `rebuild/r1`, `rebuild/r2` |
| `php -l` | 145 file, 0 lỗi | — |

## Blocker

1. **Trùng fitment rule (High, toàn vẹn dữ liệu tương thích public).**
   - `fitment.php:157`: truy vấn kiểm trùng bỏ qua `private`, nên rule private trùng vẫn tạo được (BUG-DUP-01).
   - `rest-api.php:159`: update native chỉ đổi status thì bỏ qua `fitment_prepare`, nên publish được hai rule trùng (BUG-DUP-02, post 908/909).
   - Không có lock: 6 lệnh tạo song song sinh 3 bản trùng (RACE-01, post 911–913).
2. **Rate limit và lockout sai, có thể bị lạm dụng (Medium).**
   - `class-gateway.php:100-101`: get/set không atomic, 150 request đồng thời được cho qua 144 (RL-01).
   - `rest_send_allow_header` gọi lại `permission_callback`, nên bộ đếm bị nhân 2–3 lần. Giới hạn thực tế khoảng 40/phút cho `/resources/{r}` thay vì 120; lockout kích hoạt ở request sai thứ 8 thay vì 20 (CNT-01..04). Trái với tài liệu và `limits` trong discovery.
   - `class-gateway.php:77-79`: lockout theo `REMOTE_ADDR`, nên 22 key giả từ một IP khoá mọi connection hợp lệ khác cùng IP. Sau proxy hay tunnel thì tất cả client dùng chung một IP (LOCK-01).
3. **Release không tái lập được từ Git.**
   - ZIP `ed09a3ea…ca4e0` (76 file) build lại 2 lần cho ra cùng SHA, nhưng chỉ từ working tree.
   - `includes/ai-integration/*`, `class-runtime-mode.php`, `ai-adapter.php`, `rest-services.php` **không có trong HEAD** của cả hai branch. Không có tag `1.1.0`, manifest có `source_sha: null`.
   - Không có test tự động cho gateway, runtime mode hay adapter.

## Phát hiện khác (không chặn, nên xử lý)

- **Runtime mode (Medium):** site standalone ở mode `auto` mà sau này được nhập token SEO-OPS sẽ âm thầm chặn WP-Cron và tắt revisions (RT-07, `class-runtime-mode.php:40-48`). `migrate()` chỉ pin trạng thái một lần lúc nâng cấp.
- **Audit log (Low):** request chưa xác thực ghi audit row không giới hạn (AUD-01, 30 request tạo 30 row).
- **Hợp đồng create (Low):** tạo product copy hoặc taxonomy copy song song trả 201 cho cùng một bản ghi đã có. Dữ liệu đúng (một bản), nhưng client không phân biệt được tạo mới với bản đã có (RACE-02, RACE-03b).
- **Tài liệu và OpenAPI không khớp:**
  - Scope matrix ghi "`wp_kses_post` ở adapter", nhưng adapter không gọi kses. Lọc XSS thực tế đến từ kses core vì user hiện tại là 0; runtime xác nhận lọc hoạt động.
  - OpenAPI chỉ khai báo PATCH, trong khi POST và PUT cũng được chấp nhận. Thiếu 401/413/429 cho gateway.
- **Legacy:** `Rest_Controller` vẫn được đăng ký ở mọi mode và chỉ đóng nhờ token rỗng.
- **Vận hành:** thư mục fitment cache nằm trong `sys_get_temp_dir()`, mà CLI và php-cgi có thể dùng temp dir khác nhau.

## Những phần đạt

- **Xác thực:** key thiếu, rác, prefix giả hoặc sửa một ký tự đều trả 401. Key truyền qua query string bị bỏ qua. DB chỉ lưu SHA-256, không có secret dạng plaintext.
- **Cô lập:** key AI bị từ chối ở `omi-seo-ai`, `wp/v2` (users, settings, media), `wc/v3` và `luminvora/v1`. Gửi kèm Basic auth admin cũng không nâng quyền. Handler chạy dưới user 0, bài AI ghi có `post_author` 0.
- **Scope:** discovery lọc theo scope. Resource ngoài scope trả 404, operation ngoài scope trả 403 kèm `required_scope`. Không có DELETE, kể cả qua method override.
- **Vòng đời key:**
  - Thu hẹp scope có hiệu lực ngay; disable trả 401.
  - Rotate làm key cũ mất hiệu lực; key đang disable thì rotate vẫn giữ disable.
  - Revoke có hiệu lực ngay; key đã revoke không bật lại hay rotate được.
- **Domain dùng chung:** native REST và gateway gọi cùng `rest-services.php` / `fitment_validate()`, trả cùng mã lỗi cho cả 7 API.
- **Phân quyền native:** anonymous 401, editor 403, shop manager 403, admin 200. wc/v3 với `az_collection` sai trả 400 và không ghi gì.
- **Concurrency:** rebuild cache song song trả 200 hoặc 409, không có 500. Copy được bảo vệ bằng `GET_LOCK`.
- **Legacy 1.0.97:** status và shape khớp ở 18 ca (AUTH, DISC, READ, WRITE, UPD-01 = 404).

## Điều kiện để chuyển GO

1. Kiểm trùng fitment bao gồm `private`, luôn chạy khi status đổi, và chạy dưới lock (`GET_LOCK` hoặc ràng buộc unique).
2. Bộ đếm rate/lockout atomic (ví dụ `wp_cache_incr` hoặc `INSERT … ON DUPLICATE KEY`) và chỉ đếm một lần mỗi request. Lockout gắn với prefix key, hoặc có cấu hình trusted proxy.
3. Commit, tag `1.1.0`, build bằng `--source-sha=<commit>`, đối chiếu SHA ZIP. Bổ sung test cho gateway và runtime mode.
4. Cập nhật tài liệu: kses, giới hạn thực tế, phương thức và mã lỗi trong OpenAPI. Cân nhắc pin mode khi admin nhập token lần đầu.

## Giới hạn của audit

- Hook chặn `git status` / `git log`, nên không xem được lịch sử commit. Đã xác minh bằng `git rev-parse` và `git ls-tree HEAD`.
- Không có PHPUnit trong môi trường nên không chạy unit test.
- Dữ liệu tạo trong lúc test (connection 10–16, user `ind_*`, post 904–923) đã bị xoá khi khôi phục dump DB. Fitment cache đã được rebuild.

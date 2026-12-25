# AI Integration — Ma trận bảo mật và scope

Ma trận scope cụ thể của AOZOOM (20 scope, 9 resource) nằm ở `luminvora-wp/docs/api/SECURITY-SCOPE-MATRIX.md`, vì resource do `luminvora-core` đăng ký. File này mô tả các quy tắc chung mà mọi resource phải tuân theo và các thao tác bị cấm tuyệt đối.

Mã kiểm thử trỏ tới bằng chứng runtime ở `aozoom-lab/evidence/acceptance-*.json` (chạy HTTP thật trên lab cục bộ, không dùng static test thay thế). Mã `AUTH-*`, `SCOPE-*`, `LIFE-*`, `RATE-*`, `AUDIT-*`, `RT-*`, `LEG-*` là harness trong repo: `tests/ai-integration/gateway-regression.php` (xem `TESTING.md`).

## 1. Quy tắc scope

| Quy tắc | Hành vi | Kiểm thử |
|---|---|---|
| Mặc định từ chối | Kết nối mới không có scope nào; admin phải chọn từng scope | A-08 |
| Chỉ scope có thật | Scope không có trong registry (ví dụ `settings:write`) bị bỏ khi lưu | A-08 |
| Resource ngoài scope bị ẩn | Discovery không liệt kê; gọi trực tiếp trả 404 `omi_ai_unknown_resource` (không tiết lộ resource tồn tại) | G-SCOPE-01, 02, 04, 06, G-FC-02 |
| Có resource nhưng thiếu thao tác | 403 `omi_ai_scope_denied` kèm `required_scope` | G-SCOPE-03, 05, A-10 |
| `read` bao gồm `list` + `get` | Không có scope list/get riêng | G-SCOPE-07 |
| Action là scope riêng | `fitment_cache:rebuild` không suy ra từ `update` | G-SCOPE-04, G-FC-01/02 |
| Body không đổi được resource/ID | Tham số route chỉ đọc từ URL | G-DL-10, G-VAL-04 |

## 2. Thao tác bị cấm với AI key (bất kể scope)

| Thao tác | Kết quả runtime | Kiểm thử |
|---|---|---|
| Cài/kiểm tra bản cập nhật plugin (`omi-seo-ai/v1/plugin-update/install`) | 401 | G-DENY-02 |
| Xóa media qua route legacy (`omi-seo-ai/v1/attachments/delete`) | 401 | G-DENY-03 |
| `DELETE /wp/v2/media/{id}?force=true` | 401 | G-DENY-04 |
| Sửa `POST /wp/v2/settings` | 401 | G-DENY-05 |
| Route nội bộ SEO-OPS (`omi-seo-ai/v1/sync/v3/discover`, `heartbeat`) | 401 | G-DENY-06, X-01…03 |
| Resource/action không đăng ký (`updater/actions/install`) | 404 | G-DENY-07 |
| `GET /wp/v2/users?context=edit` | 401 | G-DENY-08 |
| `wc/v3` | 401 | G-DENY-09 |
| REST native `luminvora/v1/*` | 401 | G-DENY-10 |
| `DELETE` trong `omi-ai/v1` | 404 | G-DENY-01 |

AI key không phải là WordPress user, không có Application Password, và gateway không bao giờ gọi `wp_set_current_user` với user có quyền. Vì vậy AI key không thể "leo thang" thành admin qua bất kỳ namespace nào khác.

## 3. Xác thực và chống lạm dụng

| Tình huống | Kết quả | Kiểm thử |
|---|---|---|
| Không có key | 401 `omi_ai_missing_key` | G-AUTH-01 |
| Key sai định dạng / sai secret | 401 `omi_ai_invalid_key` | G-AUTH-02, 03 |
| Key qua header `X-Omi-AI-Key` / `Authorization: Bearer` | 200 | G-AUTH-04, 05 |
| Key qua query string | 401 (bị bỏ qua) | G-AUTH-10 |
| Key bị disable | 401 `omi_ai_key_inactive` | G-AUTH-06 |
| Key bị revoke | 401 `omi_ai_invalid_key` (hash đã bị xóa) | G-AUTH-07, A-14 |
| Key cũ sau rotate / key mới | 401 / 200 | G-AUTH-08, 09, A-13 |
| Token legacy trên `omi-ai/v1` | 401 | G-AUTH-11, X-04, X-05 |
| > 30 request không có key hợp lệ (thiếu, sai, disable, revoke, route lạ) từ một IP trong 300 giây | 429 `omi_ai_too_many_failures` + `Retry-After` **chỉ cho request không có key hợp lệ** | RATE-09, 10, 13 |
| > 600 request không có key hợp lệ toàn site trong 300 giây | 429 `omi_ai_too_many_failures` | (cấu hình) |
| Flood key giả từ cùng IP với key hợp lệ | Key hợp lệ vẫn 200 (không DoS chéo tenant) | RATE-11, 12, 16 |
| `X-Forwarded-For` giả | Bị bỏ qua trừ khi `REMOTE_ADDR` là proxy tin cậy do admin khai báo | RATE-14, 15 |
| > 120 request / 60 giây / kết nối | 429 `omi_ai_rate_limited` + `Retry-After`; đếm nguyên tử, 1 lần/request | RATE-01…04 |
| Rotate / revoke để né giới hạn | Rotate giữ bộ đếm của kết nối; key revoke → 401 và rơi vào giới hạn chưa xác thực | RATE-06…08 |
| Payload > 1 MB | 413 | G-VAL-06, SCOPE-10 |
| per_page > 100, filter lạ, field lạ/readonly, body không phải object | 400 | G-VAL-01…08 |
| `PUT`/`POST` lên item | 404 `rest_no_route` (chỉ PATCH) | SCOPE-08, 09 |
| HTML `<script>`, `on*=`, `javascript:` trong content | Bị lọc bởi kses của **WordPress core** (`content_save_pre`/`title_save_pre`), áp dụng vì gateway chạy không có user (`wp_set_current_user(0)`) nên không có `unfiltered_html`. Addon và adapter không tự gọi sanitizer HTML. | G-DL-06, G-PC-03; luminvora `tests/api` DL-G-01, PC-G-01, TC-G-01 |

## 4. Màn hình quản trị

| Kiểm thử | Kết quả |
|---|---|
| A-01 | Khách chưa đăng nhập bị chuyển về `wp-login.php` |
| A-03, A-04 | Editor (không có `manage_options`) không mở được trang, POST tạo key bị 403, không sinh bản ghi |
| A-06, A-07 | Admin POST thiếu nonce / nonce giả → 403 (chống CSRF) |
| A-08 | Key hiện đúng 1 lần trong response tạo |
| A-09 | DB chỉ có SHA-256; plaintext không có trong bảng kết nối, `wp_options` hay audit log |
| A-11, A-12 | Gửi lại form không sinh key thứ hai; tải lại trang không hiện lại key |
| A-16…A-18 | Đổi chế độ vận hành cần `manage_options` + nonce |

## 5. Lưu trữ và log

- `wp_omi_ai_connections`: `key_prefix`, `secret_hash` (SHA-256), scope, trạng thái, mốc thời gian, `created_by`.
- `wp_omi_ai_audit_log`: không có key, header, body, query string; IP đã che. Request không có key hợp lệ chỉ ghi tối đa 31 dòng / IP / 300 giây (601 toàn site), giữ 7 ngày (AUDIT-01…04).
- `wp_omi_ai_rate_limits`: chỉ `bucket` (`c:<connection_id>@<cửa sổ>` hoặc `u:<md5(IP)>@<cửa sổ>`), số lượt, thời điểm hết hạn. Không có key hay IP plaintext.
- Response `omi-ai/v1` luôn có `Cache-Control: no-store` (G-AUD-01); WordPress thêm `X-Robots-Tag: noindex`.
- Evidence và tài liệu được quét bằng `aozoom-lab/tools/secret-scan.php`: không có key, token, Application Password hay mật khẩu QA.

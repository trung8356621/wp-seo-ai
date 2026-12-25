# AI Integration (`omi-ai/v1`) — Kiến trúc

Phiên bản: wp-seo-ai **1.1.0**. Tài liệu nằm trong `docs/` nên không được đóng gói vào ZIP release.

AI Integration là kiểu kết nối thứ hai của addon, độc lập với SEO-OPS:

| | SEO-OPS (legacy) | AI Integration (mới) |
|---|---|---|
| Namespace | `omi-seo-ai/v1` | `omi-ai/v1` |
| Credential | 2 token dùng chung (`omi_seo_read_token`, `omi_seo_write_token`), plaintext trong `wp_options` | Mỗi kết nối 1 key riêng, chỉ lưu SHA-256 |
| Phân quyền | read / write cho toàn site | Scope theo resource + thao tác, mặc định không có quyền |
| Người dùng WordPress khi xử lý | Ghi dưới danh nghĩa administrator đầu tiên (`with_write_capabilities`) | Không có user (`wp_set_current_user(0)`); bài tạo mới có `post_author = 0` |
| Nghiệp vụ | Cài sẵn trong addon | Addon không biết nghiệp vụ; plugin sở hữu dữ liệu tự đăng ký resource |
| Bật/tắt | Có token là chạy | Mặc định **tắt**; admin bật ở *TVH SEO AI → AI Integration* |

Credential của hai loại không dùng chéo được: AI key bị từ chối ở `omi-seo-ai/v1`, `wp/v2`, `wc/v3`, `luminvora/v1`; token legacy bị từ chối ở `omi-ai/v1` (AI key trên route legacy: X-01…03, G-DENY-*; token legacy trên `omi-ai/v1`: X-04, X-05, G-AUTH-11).

Tài liệu liên quan: `SECURITY-SCOPE-MATRIX.md`, `SECURITY-DEBT-LEGACY.md`, `RUNTIME-MODES.md`, `RELEASE-1.1.0.md`, `openapi.yaml` (gateway generic). Resource AOZOOM, ví dụ request/response thật (đã che) và hướng dẫn kết nối cho khách: `luminvora-wp/docs/api/`.

## 1. Thành phần

| File | Vai trò |
|---|---|
| `includes/ai-integration/class-integration.php` | Công tắc `omi_ai_integration_enabled` (mặc định `0`). Bảng chỉ được tạo khi admin bật lần đầu. |
| `class-connection-store.php` | Bảng `{prefix}omi_ai_connections`: tạo, rotate, disable/enable, revoke, xác thực key. |
| `class-scopes.php` | Chuẩn hóa scope, ánh xạ thao tác → scope (`list`/`get` → `:read`). |
| `class-resource-registry.php` | Registry generic; plugin khác đăng ký resource qua action `omi_ai_register_resources`. |
| `class-gateway.php` | Route REST, xác thực (1 lần/request), rate limit, kiểm tra schema, gọi handler, header `no-store`/`Retry-After`, ghi audit. |
| `class-rate-limiter.php` | Bộ đếm cửa sổ cố định trong bảng `{prefix}omi_ai_rate_limits`, tăng nguyên tử bằng `INSERT … ON DUPLICATE KEY UPDATE`. |
| `class-client-ip.php` | IP client: `REMOTE_ADDR`, chỉ đọc `X-Forwarded-For` khi request đến từ proxy tin cậy do admin khai báo. |
| `class-audit-log.php` | Bảng `{prefix}omi_ai_audit_log`, chỉ lưu metadata. |
| `class-admin.php`, `views/ai-integration.php` | Màn hình quản trị (bật/tắt, tạo/rotate/revoke key, chọn scope, xem audit, chế độ vận hành). |
| `includes/class-runtime-mode.php` | Chế độ `seo_ops` / `standalone` / `auto`, migration, lazy asset (xem `RUNTIME-MODES.md`). |

## 2. Luồng một request

```text
Client AI ──HTTPS──> /wp-json/omi-ai/v1/...
  1. permission_callback = Gateway::authenticate (ghi nhớ theo request: WordPress gọi lại callback
     khi dựng header Allow, nhưng request chỉ được xác thực và đếm 1 lần)
     a. Không có key hợp lệ đang active (thiếu, sai, disable, revoke):
        - đếm bucket IP (30 / 300 giây) và bucket toàn site (600 / 300 giây)
        - vượt giới hạn                 → 429 omi_ai_too_many_failures (+ Retry-After)
        - không có key                  → 401 omi_ai_missing_key
        - key sai / đã revoke           → 401 omi_ai_invalid_key
        - key bị disable                → 401 omi_ai_key_inactive
     b. Key hợp lệ: chỉ đếm bucket của kết nối, không xét bucket IP
        - > 120 request / 60 giây       → 429 omi_ai_rate_limited (+ Retry-After)
        - wp_set_current_user(0)
  2. resolve(resource, operation)
     - resource không tồn tại hoặc key không có scope nào của resource → 404 omi_ai_unknown_resource
     - resource không hỗ trợ thao tác   → 405 omi_ai_operation_not_supported
     - thiếu scope cho thao tác         → 403 omi_ai_scope_denied (+ required_scope)
  3. Kiểm tra input theo schema field của resource
     - JSON object ≤ 1 MB, field lạ / readonly / sai kiểu / thiếu field bắt buộc → 400 kèm danh sách lỗi
     - list: page ≥ 1, 1 ≤ per_page ≤ 100, chỉ filter đã khai báo
  4. validate() của resource (nghiệp vụ) → handler của plugin sở hữu dữ liệu
  5. rest_post_dispatch: Cache-Control: no-store, Retry-After cho 429, ghi audit log
     (route/method lạ dưới omi-ai/v1 không qua permission_callback nên được đếm vào bucket chưa xác thực tại đây)
```

### Rate limit

- Bộ đếm cửa sổ cố định, khóa `<bucket>@<đầu cửa sổ>`. Mỗi lần tăng là một câu `INSERT … ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)` nên nhiều PHP worker đồng thời không mất lượt đếm. Lỗi ghi bộ đếm được xử lý như vượt giới hạn (fail closed).
- Bucket kết nối là `c:<connection_id>`. Rotate giữ ID kết nối nên không đặt lại bộ đếm; key đã revoke rơi vào nhánh chưa xác thực.
- Bucket chưa xác thực là `u:<md5(IP)>` và `u:*`. Flood key giả từ một IP chỉ làm IP đó nhận 429 cho request **không có key hợp lệ**; key hợp lệ của các kết nối dùng chung IP (NAT, proxy) vẫn được phục vụ.
- IP lấy từ `REMOTE_ADDR`. Header `X-Forwarded-For` chỉ được dùng khi `REMOTE_ADDR` nằm trong danh sách proxy tin cậy (option `omi_ai_trusted_proxies`, nhập ở màn hình admin, hoặc filter `omi_ai_trusted_proxies`); khi đó lấy IP ngoài cùng bên phải không thuộc proxy tin cậy.
- Dòng hết hạn được dọn ngẫu nhiên (1/200 lần ghi) sau 10 phút ân hạn; không dùng WP-Cron.
- Kiểm thử: `tests/ai-integration/gateway-regression.php` (RATE-01…16).

ID trong URL (`{resource}`, `{id}`, `{action}`) luôn đọc từ `get_url_params()`. Body không thể ghi đè ID trên URL (kiểm thử G-DL-10, N-PC-08/09).

Không có thao tác `delete` trong API này. Route `DELETE` trả 404/405 (G-DENY-01). Cập nhật chỉ nhận `PATCH`; `PUT`/`POST` lên `/resources/{resource}/{id}` trả 404 `rest_no_route`.

## 3. Key

- Định dạng: `omiai_<8 hex prefix>_<43 ký tự base64url>` (256 bit ngẫu nhiên từ `random_bytes`).
- DB chỉ lưu `key_prefix` và `secret_hash = sha256(secret)`. Tra theo prefix rồi so bằng `hash_equals`. Khi prefix không tồn tại vẫn so với hash giả để thời gian phản hồi đồng đều.
- Key chỉ xuất hiện trong response của chính request POST tạo/rotate trên màn hình admin. Không lưu plaintext, transient hay URL redirect. Form có `request_id` một lần nên gửi lại form không sinh key thứ hai (A-08…A-12).
- Nhận key qua `X-Omi-AI-Key: <key>` hoặc `Authorization: Bearer <key>`. Query string bị bỏ qua (G-AUTH-10).
- Rotate: sinh prefix + secret mới, key cũ hết hiệu lực ngay (A-13, G-AUTH-08/09).
- Disable/enable: tạm khóa, giữ hash. Revoke: vĩnh viễn, xóa hash; kết nối đã revoke không rotate hay enable lại được (A-14, A-15).
- `last_used_at` cập nhật tối đa 1 lần/60 giây.

## 4. Scope

Scope có dạng `<resource>:<operation>`: `read` (list + get), `create`, `update`, hoặc tên action (ví dụ `fitment_cache:rebuild`). Màn hình admin chỉ cho chọn scope có trong registry, scope không tồn tại bị bỏ (A-08). Discovery chỉ liệt kê resource/thao tác/action mà key được cấp (G-SCOPE-01). Ma trận đầy đủ: `SECURITY-SCOPE-MATRIX.md`.

## 5. Resource Adapter Registry

Addon không đăng ký resource nào. Plugin sở hữu dữ liệu (ví dụ `luminvora-core/includes/ai-adapter.php`) gọi:

```php
add_action('omi_ai_register_resources', static function (object $registry): void {
    $registry->register('dealer', [
        'label' => 'Đại lý',
        'description' => '…',
        'fields' => [
            'id'    => ['type' => 'integer', 'readonly' => true],
            'title' => ['type' => 'string', 'maxLength' => 200, 'required' => true],
            'lat'   => ['type' => 'string', 'description' => 'Vĩ độ'],
        ],
        'filters' => ['status' => ['type' => 'string', 'enum' => ['publish', 'draft']]],
        'relationships' => [],
        'operations' => [
            'list'   => fn (array $query) => ['items' => [...], 'total' => 0],
            'get'    => fn (string $id) => [...] /* null → 404 */,
            'create' => fn (array $data) => [...] /* hoặc WP_Error */,
            'update' => fn (string $id, array $data, array $existing) => [...],
        ],
        'actions' => [
            'rebuild' => ['label' => '…', 'description' => '…', 'fields' => [], 'handler' => fn (array $input) => [...]],
        ],
        'validate' => fn (array $data, ?array $existing, string $operation) => true,
    ]);
});
```

Quy tắc:

- `id` resource và tên action: `^[a-z][a-z0-9_]{1,47}$`. Action không được trùng `read|create|update|delete`.
- Kiểu field: `string|integer|number|boolean|array|object`, kèm `enum`, `items`, `minimum`, `maximum`, `maxLength`, `nullable`, `readonly`, `required` (khi tạo), `relation`.
- Handler trả `WP_Error` với `data.status` để gateway trả đúng mã lỗi. Exception bị bắt, trả 500 `omi_ai_internal_error`, không lộ chi tiết.
- Định nghĩa sai (handler không callable, field sai kiểu, id trùng) bị từ chối bằng `_doing_it_wrong`, không làm hỏng resource khác.
- Plugin sở hữu dữ liệu chịu trách nhiệm kiểm tra nghiệp vụ và quan hệ dữ liệu. Gateway không tự nâng quyền.
- Lọc HTML: gateway chạy với `wp_set_current_user(0)`, không có `unfiltered_html`, nên các filter kses của WordPress core (`content_save_pre`, `title_save_pre`…) tự áp dụng khi handler ghi qua `wp_insert_post`/`wp_update_post`. Addon không tự gọi sanitizer HTML; handler ghi dữ liệu bằng đường khác (meta, option) phải tự sanitize.
- Create gặp bản ghi đã tồn tại (kể cả do request song song) nên trả `WP_Error` 409 kèm `existing_id`, để client phân biệt được "đã tạo" (201) với "đã có".

## 6. Audit log

Mỗi response của `omi-ai/v1` từ key hợp lệ ghi 1 dòng: thời điểm, `connection_id`, `key_prefix`, method, route, resource, operation, object id, status, outcome (`ok|denied|error`), `error_code`, IP đã che (IPv4 /24, IPv6 /48), thời gian xử lý. Không lưu header, key, query string hay body (A-09 kiểm tra trực tiếp DB).

Request không có key hợp lệ (`connection_id = 0`) chỉ được ghi cho tới request đầu tiên vượt giới hạn của mỗi cửa sổ: tối đa 31 dòng / IP / 300 giây và 601 dòng / 300 giây toàn site. Phần còn lại vẫn bị đếm và trả 429 nhưng không ghi log, nên flood không làm phình bảng. Dòng `connection_id = 0` giữ 7 ngày; dòng của kết nối giữ theo `omi_ai_audit_retention_days` (mặc định 90). Dọn ngẫu nhiên khi ghi; không đăng ký WP-Cron. Khi công tắc AI Integration tắt, không ghi gì.

## 7. Những gì AI Integration không làm được

- Gọi updater (`omi-seo-ai/v1/plugin-update/*`), xóa media (vĩnh viễn hay vào thùng rác), đổi `wp/v2/settings` hay option hệ thống, gọi route nội bộ SEO-OPS (`sync/*`, `heartbeat`…), đọc `wp/v2/users`, gọi `wc/v3` hoặc REST native của plugin khác. Kiểm chứng runtime: G-DENY-01…10.
- Xóa bất kỳ bản ghi nào.
- Hoạt động khi công tắc AI Integration tắt (route không được đăng ký).

## 8. Tương thích ngược

- Toàn bộ route, header (`Authorization: Bearer`, `x-omi-read-token`, `x-omi-write-token`), payload và hành vi của `omi-seo-ai/v1` giữ nguyên. Suite legacy 26/26 và 31/31 (kèm kiểm thử chéo) không có regression so với 1.0.97.
- Rủi ro của token legacy không bị che giấu và không được cấp cho khách: `SECURITY-DEBT-LEGACY.md`.

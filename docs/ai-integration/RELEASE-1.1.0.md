# Release 1.1.0 — manifest, checksum, rollback runbook

**Trạng thái: chờ OWNER REVIEW, sau đó independent retest. Chưa commit, chưa deploy staging/production, chưa tag, chưa tạo GitHub Release. Không phát hành 1.1.0 trước khi independent retest PASS.**

Bản này gồm các bản sửa cho báo cáo `independent-audit/INDEPENDENT-AUDIT-REPORT.md` (trùng fitment rule, rate limit/lockout, runtime mode, audit log, hợp đồng API). Trạng thái từng finding: `SECURITY-DEBT-LEGACY.md` mục 4.

## 1. Nguồn

| | Giá trị |
|---|---|
| Repo | `wp-seo-ai`, nhánh `feature/ai-integration` (tách từ `main` = tag `1.0.97` = `16c846233b3a714adc476becb4595e4b595127fe`) |
| Tag `1.0.97` | Giữ nguyên, không ghi đè |
| Phiên bản | `1.1.0` (`Version:` header và `OMI_SEO_AI_BRIDGE_VERSION`) |
| Phụ thuộc AOZOOM | `luminvora-wp` nhánh `feature/aozoom-rest-sync` (từ `b695840`), xem mục 1.2 |

Thay đổi so với ZIP 1.0.97:

- Đưa bản vá `Admin_Frontend_Edit_Link` (chỉ có trong ZIP 1.0.97) vào Git; các file sync-exclusions khác chỉ khác line ending.
- Build tái lập: staging LF cho file text, mtime cố định 1980-01-01 (hoặc `SOURCE_DATE_EPOCH`), thứ tự file ổn định, `--manifest` xuất SHA-256 từng file.
- Mới: `includes/ai-integration/*` (gồm `class-rate-limiter.php` — bộ đếm atomic trong bảng `wp_omi_ai_rate_limits`, `class-client-ip.php` — IP client chỉ lấy từ proxy tin cậy), `includes/class-runtime-mode.php`, `views/ai-integration.php`.
- Sửa: `omi-seo-ai-bridge.php` (gating theo chế độ), `class-revision-manager.php`, `class-wp-cron-disabler.php`, `views/revision-cleanup.php` (tùy chọn 3 trạng thái), `class-site-sync-change-log.php` (fatal khi xóa term), `class-release-package.php`, `class-runtime-mode.php` (lazy CSS cho FAQ trong mô tả taxonomy; chế độ `auto` không còn tự chặn cron/revisions).
- Schema AI Integration `omi_ai_db_version` = `2` (thêm bảng `wp_omi_ai_rate_limits`). Site đã bật AI Integration được nâng schema tự động; site chưa bật giữ nguyên tới khi bật.

### 1.1 File commit — `wp-seo-ai` (`feature/ai-integration`)

Đối chiếu bằng blob SHA-1 trong index với working tree (EOL chuẩn hóa). Sửa (8):

```text
bin/build-plugin-release.php
includes/class-admin-frontend-edit-link.php
includes/class-release-package.php
includes/class-revision-manager.php
includes/class-site-sync-change-log.php
includes/class-wp-cron-disabler.php
omi-seo-ai-bridge.php
views/revision-cleanup.php
```

Mới (21):

```text
docs/ai-integration/ARCHITECTURE.md
docs/ai-integration/RELEASE-1.1.0.md
docs/ai-integration/RUNTIME-MODES.md
docs/ai-integration/SECURITY-DEBT-LEGACY.md
docs/ai-integration/SECURITY-SCOPE-MATRIX.md
docs/ai-integration/TESTING.md
docs/ai-integration/openapi.yaml
includes/ai-integration/bootstrap.php
includes/ai-integration/class-admin.php
includes/ai-integration/class-audit-log.php
includes/ai-integration/class-client-ip.php
includes/ai-integration/class-connection-store.php
includes/ai-integration/class-gateway.php
includes/ai-integration/class-integration.php
includes/ai-integration/class-rate-limiter.php
includes/ai-integration/class-resource-registry.php
includes/ai-integration/class-scopes.php
includes/class-runtime-mode.php
tests/ai-integration/gateway-regression.php
tests/ai-integration/harness.php
views/ai-integration.php
```

Không có file nào ngoài 29 file trên. Không có fixture, secret, `wp-cli.phar`, file audit tạm hay ZIP trong repo (`_upd.php` đã có sẵn trong `1.0.97`, không đổi, không vào ZIP). Nếu `git status` hiện thêm file chỉ khác line ending (CRLF), không commit các file đó.

### 1.2 File commit — `luminvora-wp` (`feature/aozoom-rest-sync`, worktree `luminvora-wp-rest-sync`)

Sửa (5): `plugins/luminvora-core/{editor,fitment-csv,fitment,luminvora-core,taxonomy-content}.php`.

Mới (42):

```text
plugins/luminvora-core/ai-adapter.php
plugins/luminvora-core/rest-api.php
plugins/luminvora-core/rest-services.php
tests/api/README.md
tests/api/harness.php
tests/api/regression.php
docs/api/README.md
docs/api/HUONG-DAN-KET-NOI-AI.md
docs/api/SECURITY-SCOPE-MATRIX.md
docs/api/openapi.yaml
docs/api/data-dictionary.json
docs/api/examples/gateway/01..19-*.json   (19 file)
docs/api/examples/native/n01..n12-*.json  (12 file)
```

Không commit `plugins/luminvora-core/patterns/aozoom-camp-200.html`, `scripts/migrate-extended-content.php` (không thuộc nhánh này), thư mục `aozoom-lab/`, `independent-audit/`, `repro-audit/`, `private/`, `wp-cli.phar`.

## 2. Build và manifest

Chạy **sau khi commit**, từ working tree sạch:

```powershell
cd D:\jpb-2027\wp-seo-ai-audit\src
git status --porcelain            # phải rỗng
$sha = git rev-parse HEAD
php bin/build-plugin-release.php 1.1.0 --source-sha=$sha --manifest --dist=D:/work/build/wp-seo-ai-1.1.0
Get-FileHash D:/work/build/wp-seo-ai-1.1.0/wp-seo-ai-1.1.0.zip -Algorithm SHA256
```

Kết quả gồm `wp-seo-ai-1.1.0.zip` và `wp-seo-ai-1.1.0.manifest.json` (`plugin`, `version`, `source_sha`, `zip_mtime`, `php`, `zip_sha256`, danh sách `files[]` với `path`, `sha256`, `bytes`).

Kiểm chứng trước commit (cùng nội dung working tree đã nghiệm thu):

| Build | ZIP SHA-256 | Số file |
|---|---|---|
| `build-test/1.1.0-fix-a` | `3dbb8284598af06f0c1a6097c75328fabcaa5928cc57e050cc7f4547bfb0fabb` | 78 |
| `build-test/1.1.0-fix-b` | `3dbb8284598af06f0c1a6097c75328fabcaa5928cc57e050cc7f4547bfb0fabb` | 78 |

Hai lần build độc lập cho ZIP giống hệt từng byte. So với bản trước audit (`ed09a3ea…`, 76 file) thêm `class-client-ip.php` và `class-rate-limiter.php`. SHA-256 từng file trong manifest khớp với source đã chạy kiểm thử hồi quy trên lab. Nếu commit đúng nội dung này, ZIP build sau commit phải có cùng SHA-256; manifest chỉ khác trường `source_sha`. SHA chính thức là SHA owner build lại từ commit thực tế.

`docs/`, `tests/`, `bin/`, `scripts/`, file ẩn và file trợ lý (`AGENTS.md`, `cmd.md`…) không vào ZIP.

## 3. Kiểm tra trước khi phát hành (owner)

0. Independent retest PASS trên commit thực tế (kiểm thử hồi quy: `TESTING.md`; luminvora: `tests/api/README.md`).
1. Đối chiếu SHA-256 ZIP với manifest; giải nén, kiểm tra `Version: 1.1.0`.
2. Cài trên staging (không phải production) đang kết nối SEO-OPS → xác nhận *Chế độ vận hành* hiển thị `SEO-OPS`, cron/revisions giữ như cũ, SEO-OPS đồng bộ bình thường.
3. Bật AI Integration, tạo key scope tối thiểu, chạy discovery.
4. Chỉ sau đó mới tag `1.1.0` trên đúng commit và tạo GitHub Release với ZIP + manifest.

## 4. Rollback runbook

Chọn mức thấp nhất giải quyết được sự cố.

### Mức 0 — Tắt AI Integration (không đổi code)

*TVH SEO AI → AI Integration → Tắt AI Integration.* Route `omi-ai/v1` biến mất ngay; SEO-OPS không bị ảnh hưởng. Nếu nghi lộ key: **Thu hồi** kết nối liên quan (không khôi phục được) rồi tạo kết nối mới.

### Mức 1 — Đổi chế độ vận hành

Nếu sự cố do cron/revisions/CSS: chỉnh *Chế độ vận hành* hoặc hai tùy chọn 3 trạng thái. Không mất dữ liệu.

### Mức 2 — Hạ về 1.0.97

1. Backup DB (ít nhất `wp_options`, `wp_omi_ai_connections`, `wp_omi_ai_audit_log`, `wp_omi_ai_rate_limits`) và thư mục `wp-content/plugins/wp-seo-ai`.
2. Lấy ZIP chính thức `wp-seo-ai-1.0.97.zip`, kiểm tra SHA-256 `2866BDDBE24AED8895D538867A171084DB8D10FFDF65836C10F1A5137FF122FD`.
3. *Plugins → Add New → Upload* chọn ZIP → *Replace current with uploaded*, hoặc `wp plugin install wp-seo-ai-1.0.97.zip --force`.
4. Kiểm tra: `GET /wp-json/omi-seo-ai/v1/heartbeat` bằng read token SEO-OPS trả 200; `GET /wp-json/omi-ai/v1/discovery` trả 404 (namespace không còn).

Hệ quả cần biết:

- 1.0.97 bỏ qua các option/bảng mới (`omi_seo_ai_runtime_*`, `omi_seo_ai_block_wp_cron`, `omi_ai_*` gồm `omi_ai_trusted_proxies`, `omi_ai_db_version`; bảng `wp_omi_ai_connections`, `wp_omi_ai_audit_log`, `wp_omi_ai_rate_limits`); không cần xóa. Nâng cấp lại 1.1.0 dùng lại đúng cấu hình, key cũ vẫn hợp lệ. Bộ đếm trong `wp_omi_ai_rate_limits` chỉ sống một cửa sổ (≤ 5 phút + 10 phút dọn), có thể `TRUNCATE` an toàn.
- Hạ về bản 1.1.0 trước audit (`ed09a3ea…`) **không được khuyến nghị**: bản đó còn lỗi đếm rate limit, lockout theo IP chung và chế độ `auto` chặn cron. Nếu bắt buộc, bảng `wp_omi_ai_rate_limits` bị bỏ qua và bộ đếm quay về transient.
- 1.0.97 **luôn chặn WP-Cron** và tắt revisions (trừ khi `omi_seo_revisions_disabled = 0`), kể cả với site đang `standalone`. Site không dùng SEO-OPS nên ở Mức 0/1 thay vì hạ cấp.
- 1.0.97 có lỗi fatal khi xóa term ở chế độ SEO-OPS trên WP 7.2 (R-6).
- Adapter AOZOOM trong `luminvora-core` chỉ gắn vào action `omi_ai_register_resources`; khi addon không có registry thì adapter không chạy, REST native `luminvora/v1` vẫn hoạt động.

### Mức 3 — Hạ `luminvora-core` về `b695840`

Thay thư mục plugin bằng bản `b695840`. Kiểm tra định danh rule (private/draft, status-only, khóa đồng thời) cũng mất theo; trước khi hạ, chạy truy vấn bộ ba trùng trong `luminvora-wp/tests/api/README.md` để biết trạng thái hiện tại. Endpoint native mới (`luminvora/v1/product-copies`, `taxonomy-copies`, `fitment-cache/rebuild`, REST cho `az_vehicle_profile`/`az_fitment_rule`, meta dealer, `az_collection` trên `wc/v3`) biến mất; dữ liệu không đổi vì dùng cùng meta key. Sau đó bấm rebuild cache ở trang Fitment CSV trong wp-admin (task `rebuild`, có sẵn ở `b695840`).

### Mức 4 — Khôi phục DB

Chỉ khi dữ liệu bị ghi sai hàng loạt: khôi phục bản backup trước khi bật AI Integration, rồi rebuild cache tra cứu (trang Fitment CSV, hoặc `POST /wp-json/luminvora/v1/fitment-cache/rebuild` bằng Application Password của admin). Audit log `wp_omi_ai_audit_log` cho biết kết nối, route, object id và thời điểm để khoanh vùng trước khi quyết định.

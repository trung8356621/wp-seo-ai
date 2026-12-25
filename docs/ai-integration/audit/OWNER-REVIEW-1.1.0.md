# OWNER REVIEW — AI Integration 1.1.0 + AOZOOM REST API

**Trạng thái: OWNER REVIEW.** Chưa tag, chưa phát hành 1.1.0, chưa deploy staging/production. Phát hành chỉ sau khi independent retest PASS trên commit thực tế.

| Repo | Nhánh | Base |
|---|---|---|
| `wp-seo-ai` | `feature/ai-integration` | `16c846233b3a714adc476becb4595e4b595127fe` (tag `1.0.97`) |
| `luminvora-wp` | `feature/aozoom-rest-sync` | `b695840834ccca44769d98642858b873b26f166a` |

Tài liệu liên quan: báo cáo audit gốc `INDEPENDENT-AUDIT-REPORT.md` (thư mục này, giữ nguyên nội dung), `../RELEASE-1.1.0.md` (manifest, checksum, rollback), `../SECURITY-DEBT-LEGACY.md` (mục 4: phát hiện ↔ kiểm thử), `../TESTING.md`, `../openapi.yaml`; phía AOZOOM: `luminvora-wp/docs/api/`.

## 1. Trạng thái từng phát hiện

| Phát hiện (mã audit) | Trạng thái | Bằng chứng |
|---|---|---|
| Trùng fitment rule private/draft (BUG-DUP-01) | FIXED | repro FAIL → PASS (409); luminvora FR-01…07 |
| Đổi status-only tạo bản trùng (BUG-DUP-02) | FIXED | luminvora FR-08…14 (native, gateway, Quick Edit, khôi phục thùng rác, meta box) |
| Tạo rule song song sinh bản trùng (RACE-01) | FIXED | repro 3 bản → 1 bản; FR-18 (8 request đồng thời → 1×201 + 7×409 cùng `existing_id`), FR-19 |
| Rate limit không atomic, đếm 2–3 lần/request (RL-01, CNT-01…04) | FIXED | repro CNT-01…04 FAIL → PASS; gateway RATE-01…03b (150 request đồng thời, đối chiếu chính xác theo cửa sổ) |
| Key giả khóa key hợp lệ cùng IP; tin IP proxy (LOCK-01/02) | FIXED | RATE-09…16 (40 key giả + 80 key hợp lệ đồng thời, cùng IP), RATE-14/15 |
| 429 thiếu Retry-After; rotate/revoke lách giới hạn | FIXED | RATE-04, RATE-10, LIFE-* |
| Runtime `auto` + token SEO-OPS chặn cron/revisions (RT-07) | FIXED | RT-01…10; notice trong Admin |
| Audit log không giới hạn (AUD-01) | FIXED | AUDIT-01…04: ≤ 31 dòng/IP/300 giây, giữ 7 ngày |
| Copy tạo song song đều 201 (RACE-02, RACE-03b) | FIXED | repro FAIL → PASS; luminvora PC/TC-RACE-01/02 |
| OpenAPI / scope matrix / kses / data dictionary lệch runtime | FIXED | luminvora CON-01…05; cả hai OpenAPI qua `openapi-spec-validator`; path/method khớp discovery; PUT gateway → 404 |
| Route legacy đăng ký khi không có token | ACCEPTED (tương thích ngược) | LEG-01…06; ghi ở security debt |
| Thư mục fitment cache trong `sys_get_temp_dir()` | DEFERRED | Vận hành, ngoài phạm vi batch này |
| Independent retest | UNVERIFIED | Chờ auditor |

Ca còn FAIL khi chạy lại bộ của auditor (`evidence/repro-after-fix/`) không phải lỗi sản phẩm: BUG-DUP-02 phụ thuộc bản trùng do bước trước tạo (nay bị chặn), RACE-03 dùng product đã có copy thật, RL-01 do lab chỉ xử lý ~112 request/phút (150 request rơi vào 2 cửa sổ 107 + 43), AUD-01 luôn ghi FAIL (+30 dòng, dưới giới hạn 31), N-RB-05 gọi `profiles.json` không kèm `version` (503 theo thiết kế). Chi tiết: `../SECURITY-DEBT-LEGACY.md` mục 4.

## 2. Kết quả kiểm thử hồi quy (lab cục bộ, HTTP thật)

| Bộ | Kết quả | File |
|---|---|---|
| `wp-seo-ai/tests/ai-integration/gateway-regression.php` | 67/67 PASS | `evidence/regression/regression-gateway.json` |
| `luminvora-wp/tests/api/regression.php` | 102/102 PASS | `evidence/regression/regression-api.json` |
| Bộ của auditor chạy lại sau sửa | auth 53/53, legacy 18/18, probe-count 5/5, domain 75/78, abuse 5/7 | `evidence/repro-after-fix/` |
| Bộ của auditor trước sửa | | `evidence/repro-before-fix/`, `evidence/independent-audit/` |

Lab chạy trên DB khôi phục từ snapshot (schema AI Integration 1 → 2 được nâng khi bật). Sau kiểm thử: 59 rule publish + 4 trash như ban đầu, không có rule trùng, không còn user/fixture test, AI Integration tắt.

## 3. Release

- ZIP `wp-seo-ai-1.1.0.zip` build 2 lần từ working tree: SHA-256 `3dbb8284598af06f0c1a6097c75328fabcaa5928cc57e050cc7f4547bfb0fabb`, 78 file. `docs/`, `tests/`, `bin/` không vào ZIP nên thư mục này không làm đổi checksum. SHA chính thức là bản owner build lại bằng `--source-sha=<commit>`.
- Secret scan (mẫu token/key/password, hostname lab trong tài liệu repo): 0 phát hiện. Evidence trong thư mục này đã thay hostname lab bằng `lab.example`, đường dẫn máy cục bộ bằng `<local-path>`; không chứa key, Application Password hay dữ liệu khách hàng.

## 4. Việc của owner

1. Review, commit và push hai nhánh (danh sách file: `../RELEASE-1.1.0.md` mục 1.1, 1.2).
2. Build từ SHA thực tế, đối chiếu checksum.
3. Gửi independent retest. Không tag/phát hành trước khi retest PASS. Không deploy production.

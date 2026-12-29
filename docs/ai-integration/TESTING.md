# AI Integration — kiểm thử hồi quy runtime

Repo không có PHPUnit. Kiểm thử là harness PHP CLI chạy trên một site WordPress thật (lab), gửi HTTP request thật và tự dọn fixture. Thư mục `tests/` không được đóng gói vào ZIP release.

## Yêu cầu

- Site WordPress có WP SEO AI Bridge 1.1.0 đang active, chạy qua HTTPS (hoặc HTTP) mà máy chạy test gọi được.
- PHP CLI 8.1+ với `curl`, cùng PHP major với site.
- Ít nhất 2 resource đã đăng ký qua `omi_ai_register_resources` (ví dụ Luminvora Core), trong đó có 1 resource có `list` + `get`.
- Không chạy trên production. Không chạy song song với harness khác trên cùng site (bộ đếm rate limit dùng chung).

## Chạy

```text
php tests/ai-integration/gateway-regression.php \
  --wp=/đường/dẫn/wordpress \
  --base=https://site.test \
  [--resolve=site.test:443:127.0.0.1] [--cacert=/đường/dẫn/ca.pem] \
  [--suites=auth,scope,lifecycle,rate,audit,runtime,legacy] \
  [--concurrency=64] [--out=report.json]
```

Ví dụ lab cục bộ (nginx HTTPS ở cổng riêng, CA tự ký):

```text
php tests/ai-integration/gateway-regression.php --wp=<lab>/site --base=https://<lab-host>:<port> --resolve=<lab-host>:<port>:127.0.0.1 --cacert=<lab>/nginx/ssl/lab.crt --out=<lab>/evidence/regression-gateway.json
```

Exit code: `0` tất cả PASS, `1` có FAIL, `2` lỗi cấu hình. Thời gian chạy đầy đủ khoảng 7–15 phút vì suite `rate` và `audit` chờ đầu cửa sổ đếm.

`--concurrency` giới hạn số kết nối HTTP đồng thời của harness (mặc định 64). Mỗi request đồng thời chiếm 2 kết nối nginx (client + upstream), nên giữ giá trị này dưới một nửa `worker_connections`.

## Phạm vi

| Suite | Nội dung |
|---|---|
| `auth` | Thiếu key, key sai/giả/sửa 1 ký tự, key trong query bị bỏ qua, Bearer, AI key bị từ chối ở `wp/v2`, `omi-seo-ai/v1`; AI key + Basic admin vẫn chỉ theo scope của key; DB không lưu secret plaintext. |
| `scope` | Discovery chỉ liệt kê resource được cấp và công bố đúng limits; 404/403 + `required_scope`; không có DELETE/method override; update chỉ PATCH; body > 1 MB → 413. |
| `lifecycle` | Thu hẹp scope có hiệu lực ngay; disable → 401; rotate khi disable; key cũ sau rotate → 401; revoke vĩnh viễn, không enable/rotate lại được. |
| `rate` | Đếm 1 lần/request; 150 request đồng thời với kết toán chính xác theo từng cửa sổ; 60 request đồng thời khi cửa sổ đã có 100 hit → đúng 20×200 + 40×429; Retry-After; rotate không đặt lại bộ đếm; revoke; 40 key giả đồng thời → 30×401 + 10×429; key hợp lệ cùng IP không bị ảnh hưởng (kể cả khi chạy xen kẽ đồng thời); `X-Forwarded-For` chỉ được tin khi có proxy tin cậy. |
| `audit` | Flood ẩn danh và route lạ chỉ ghi tối đa 31 dòng/IP/cửa sổ; request hợp lệ ghi `key_prefix` và IP đã che; audit không chứa secret. |
| `runtime` | Các tổ hợp `Runtime_Mode` (auto, seo_ops, standalone, có/không token, migration từ 1.0.97). Tự SKIP nếu site đang có token SEO-OPS thật. |
| `legacy` | Route legacy từ chối AI key và Bearer rỗng/bất kỳ khi chưa cấu hình token; token legacy tạm thời vẫn hoạt động; token legacy không dùng được ở `omi-ai/v1`. Tự SKIP phần ghi token nếu site đang có token thật. |

## Fixture và dọn dẹp

- Kết nối `QA-REG <run> …` được tạo bằng `Connection_Store` và **revoke** khi kết thúc (hash bị xóa; dòng revoked được giữ như mọi kết nối đã thu hồi).
- User `qa_reg_<run>_administrator` có application password, bị xóa khi kết thúc.
- Các option harness chạm tới (`omi_ai_integration_enabled`, `omi_ai_trusted_proxies`, option runtime, token legacy tạm) được khôi phục đúng giá trị cũ (hoặc xóa nếu trước đó chưa có).
- Bucket rate limit `u:*` bị xóa giữa các suite và khi kết thúc.
- Dọn dẹp chạy cả khi script dừng giữa chừng (shutdown handler). Key, application password và token tạm chỉ tồn tại trong tiến trình và bị che (`[REDACTED]`) trong output và file `--out`.

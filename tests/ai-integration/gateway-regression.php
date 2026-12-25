<?php

declare(strict_types=1);

/**
 * AI Integration (omi-ai/v1) runtime regression: auth, scopes, key lifecycle, atomic rate limits, shared-IP
 * isolation, audit-log limits, runtime mode and legacy compatibility.
 *
 * Runs against a live site: fixtures are created through the loaded WordPress install, behaviour is checked over
 * HTTP. Keys and application passwords exist only in this process; every fixture is removed in the shutdown
 * handler, and options the run touches are restored. Do not point it at production.
 *
 *   php tests/ai-integration/gateway-regression.php --wp=/path/to/wordpress --base=https://site.test
 *       [--resolve=site.test:443:127.0.0.1] [--cacert=/path/ca.pem] [--suites=auth,scope,lifecycle,rate,audit,runtime,legacy]
 *       [--out=report.json]
 *
 * Exit code 0 when every executed case passes, 1 otherwise, 2 for a configuration error.
 */

require __DIR__.'/harness.php';

use OmiSeoAiBridge\AiIntegration\Connection_Store;
use OmiSeoAiBridge\AiIntegration\Gateway;
use OmiSeoAiBridge\AiIntegration\Integration;
use OmiSeoAiBridge\AiIntegration\Rate_Limiter;
use OmiSeoAiBridge\AiIntegration\Resource_Registry;
use OmiSeoAiBridge\AiIntegration\Scopes;
use OmiSeoAiBridge\Revision_Manager;
use OmiSeoAiBridge\Runtime_Mode;

$h = Harness::boot($argv, ['auth', 'scope', 'lifecycle', 'rate', 'audit', 'runtime', 'legacy']);
if (! class_exists(Gateway::class)) {
    $h->abort('WP SEO AI Bridge with AI Integration is not active on this site.');
}
global $wpdb;

/* ------------------------------------------------------------------ fixtures */

$h->remember_option(Integration::OPTION_ENABLED);
$h->remember_option('omi_ai_trusted_proxies');
Integration::set_enabled(true);
$resources = Resource_Registry::instance()->all();
$available = array_keys(Scopes::available(Resource_Registry::instance()));
$readable = null;
foreach ($resources as $id => $resource) {
    if (isset($resource['operations']['list'], $resource['operations']['get'])) {
        $readable = $id;
        break;
    }
}
if ($readable === null || count($resources) < 2) {
    $h->abort('Need at least two registered resources, one with list+get (register them via omi_ai_register_resources).');
}
$other = array_values(array_diff(array_keys($resources), [$readable]))[0];
$writable = null;
foreach ($resources as $id => $resource) {
    if (isset($resource['operations']['create']) && $id !== $readable) {
        $writable = $id;
        break;
    }
}

$keys = [];
$ids = [];
$connection = static function (string $name, array $scopes) use ($h, &$keys, &$ids): void {
    $created = Connection_Store::create('QA-REG '.$h->run.' '.$name, $scopes, 0);
    $keys[$name] = $created['key'];
    $ids[$name] = (int) $created['connection']['id'];
    $h->on_cleanup(static fn () => Connection_Store::set_status((int) $created['connection']['id'], Connection_Store::STATUS_REVOKED));
};
$read = Scopes::for_operation($readable, 'list');
$narrowed = array_values(array_filter($available, static fn ($s) => str_starts_with($s, $readable.':') && $s !== $read));
$connection('full', $available);
$connection('read', [$read]);
$connection('rl', [$read]);
$connection('rl_peer', [$read]);
$connection('life', [$read]);
$connection('rotate', [$read]);
$h->secrets(array_values($keys));

$admin = $h->user('administrator');
$ai = static function (string $name) use (&$keys): array {
    return ['X-Omi-AI-Key: '.$keys[$name]];
};
$G = '/omi-ai/v1';
$resetUnauth = static function () use ($wpdb): void {
    $wpdb->query('DELETE FROM '.Integration::rate_limit_table()." WHERE bucket LIKE 'u:%'");
};
$resetUnauth();
$h->on_cleanup($resetUnauth);

/* ------------------------------------------------------------------ auth */

if ($h->suite('auth')) {
    $h->expect('AUTH-01', 'Thiếu key → 401 omi_ai_missing_key', $h->http('GET', "$G/discovery"), 401, 'omi_ai_missing_key');
    $h->expect('AUTH-02', 'Key rác → 401 omi_ai_invalid_key', $h->http('GET', "$G/discovery", null, ['X-Omi-AI-Key: garbage']), 401, 'omi_ai_invalid_key');
    $h->expect('AUTH-03', 'Prefix giả → 401', $h->http('GET', "$G/discovery", null, ['X-Omi-AI-Key: omiai_deadbeef_'.str_repeat('A', 43)]), 401, 'omi_ai_invalid_key');
    $tampered = substr($keys['read'], 0, -1).(substr($keys['read'], -1) === 'A' ? 'B' : 'A');
    $h->expect('AUTH-04', 'Sửa 1 ký tự secret → 401', $h->http('GET', "$G/discovery", null, ['X-Omi-AI-Key: '.$tampered]), 401, 'omi_ai_invalid_key');
    $h->expect('AUTH-05', 'Key qua query string bị bỏ qua', $h->http('GET', "$G/discovery?key=".rawurlencode($keys['read'])), 401, 'omi_ai_missing_key');
    $r = $h->http('GET', "$G/discovery", null, ['Authorization: Bearer '.$keys['read']]);
    $h->expect('AUTH-06', 'Bearer hợp lệ → 200, no-store', $r, 200, null, static fn ($r) => ($r['headers']['cache-control'] ?? '') === 'no-store' ?: 'cache-control');
    $h->expect('AUTH-07', 'AI key trên wp/v2/users/me → 401', $h->http('GET', '/wp/v2/users/me', null, $ai('full')), 401);
    $h->expect('AUTH-08', 'AI key trên wp/v2/settings → 401', $h->http('GET', '/wp/v2/settings', null, $ai('full')), 401);
    $h->expect('AUTH-09', 'AI key trên route legacy omi-seo-ai → 401/403', $h->http('GET', '/omi-seo-ai/v1/heartbeat', null, $ai('full')), [401, 403]);
    $r = $h->http('GET', "$G/discovery", null, array_merge($ai('read'), [$admin['basic']]));
    $h->expect('AUTH-10', 'AI key + Basic admin: vẫn chỉ theo scope của key', $r, 200, null,
        static fn ($r) => array_column($r['json']['resources'] ?? [], 'id') === [$readable] ?: json_encode(array_column($r['json']['resources'] ?? [], 'id')));
    $plain = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Integration::connections_table().' WHERE secret_hash LIKE %s', '%'.$wpdb->esc_like(substr($keys['read'], 15)).'%'));
    $h->record('AUTH-11', 'DB không lưu secret dạng plaintext', (int) $plain === 0, "plaintext rows=$plain");
}

/* ------------------------------------------------------------------ scope */

if ($h->suite('scope')) {
    $r = $h->http('GET', "$G/discovery", null, $ai('read'));
    $h->expect('SCOPE-01', 'Discovery chỉ liệt kê resource được cấp', $r, 200, null,
        static fn ($r) => array_column($r['json']['resources'] ?? [], 'id') === [$readable] ?: 'resources');
    $h->expect('SCOPE-02', 'Discovery công bố giới hạn đúng cấu hình', $r, 200, null, static fn ($r) => ($r['json']['limits'] ?? []) === [
        'requests_per_minute' => Gateway::RATE_LIMIT_PER_MINUTE, 'max_per_page' => Gateway::MAX_PER_PAGE, 'max_body_bytes' => Gateway::MAX_BODY_BYTES,
        'unauthenticated_per_ip' => ['requests' => Gateway::UNAUTH_PER_IP_LIMIT, 'window_seconds' => Gateway::UNAUTH_WINDOW],
    ] ?: json_encode($r['json']['limits'] ?? null));
    $h->expect('SCOPE-03', 'Resource ngoài scope → 404', $h->http('GET', "$G/resources/$other", null, $ai('read')), 404, 'omi_ai_unknown_resource');
    if ($writable !== null && $writable !== $readable) {
        $h->expect('SCOPE-04', 'Resource ngoài scope (create) → 404', $h->http('POST', "$G/resources/$writable", ['x' => 1], $ai('read')), 404, 'omi_ai_unknown_resource');
    }
    if (isset($resources[$readable]['operations']['create'])) {
        $h->expect('SCOPE-05', 'Thao tác ngoài scope → 403 + required_scope', $h->http('POST', "$G/resources/$readable", ['x' => 1], $ai('read')), 403, 'omi_ai_scope_denied',
            static fn ($r) => ($r['json']['data']['required_scope'] ?? '') === "{$readable}:create" ?: 'required_scope');
    }
    $h->expect('SCOPE-06', 'DELETE không tồn tại', $h->http('DELETE', "$G/resources/$readable/1", null, $ai('full')), [404, 405]);
    $h->expect('SCOPE-07', 'Method override DELETE không tồn tại', $h->http('POST', "$G/resources/$readable/1", null, array_merge($ai('full'), ['X-HTTP-Method-Override: DELETE'])), [404, 405]);
    $h->expect('SCOPE-08', 'Update chỉ nhận PATCH (PUT → 404)', $h->http('PUT', "$G/resources/$readable/1", ['x' => 1], $ai('full')), 404, 'rest_no_route');
    $h->expect('SCOPE-09', 'Update chỉ nhận PATCH (POST → 404)', $h->http('POST', "$G/resources/$readable/1", ['x' => 1], $ai('full')), 404, 'rest_no_route');
    if ($writable !== null) {
        $big = '{"title":"'.str_repeat('a', Gateway::MAX_BODY_BYTES + 10).'"}';
        $h->expect('SCOPE-10', 'Body > 1 MB → 413', $h->http('POST', "$G/resources/$writable", $big, $ai('full')), 413, 'omi_ai_payload_too_large');
    }
}

/* ------------------------------------------------------------------ lifecycle */

if ($h->suite('lifecycle')) {
    $h->expect('LIFE-01', 'Key hợp lệ → 200', $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('life')), 200);
    if ($narrowed !== []) {
        Connection_Store::update($ids['life'], 'QA-REG '.$h->run.' life', [$narrowed[0]]);
        $h->expect('LIFE-02', 'Thu hẹp scope có hiệu lực ngay (list → 403)', $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('life')), 403, 'omi_ai_scope_denied');
    } else {
        $h->skip('LIFE-02', "Resource $readable không có scope nào khác ngoài read.");
    }
    Connection_Store::set_status($ids['life'], Connection_Store::STATUS_DISABLED);
    $h->expect('LIFE-03', 'Tạm tắt → 401 omi_ai_key_inactive', $h->http('GET', "$G/discovery", null, $ai('life')), 401, 'omi_ai_key_inactive');
    $rot = Connection_Store::rotate($ids['life']);
    $h->secrets([$rot['key']]);
    $h->record('LIFE-04', 'Rotate khi đang tắt giữ trạng thái tắt', ($rot['connection']['status'] ?? '') === Connection_Store::STATUS_DISABLED, 'status='.($rot['connection']['status'] ?? '?'));
    $h->expect('LIFE-05', 'Key cũ sau rotate → 401 invalid', $h->http('GET', "$G/discovery", null, $ai('life')), 401, 'omi_ai_invalid_key');
    $keys['life'] = $rot['key'];
    Connection_Store::set_status($ids['life'], Connection_Store::STATUS_ACTIVE);
    $h->expect('LIFE-06', 'Key mới sau khi bật lại → 200', $h->http('GET', "$G/discovery", null, $ai('life')), 200);
    Connection_Store::set_status($ids['life'], Connection_Store::STATUS_REVOKED);
    $h->expect('LIFE-07', 'Thu hồi → 401 ngay', $h->http('GET', "$G/discovery", null, $ai('life')), 401);
    $h->record('LIFE-08', 'Không bật lại được key đã thu hồi', ! Connection_Store::set_status($ids['life'], Connection_Store::STATUS_ACTIVE)
        && (Connection_Store::find($ids['life'])['status'] ?? '') === Connection_Store::STATUS_REVOKED, 'status='.(Connection_Store::find($ids['life'])['status'] ?? '?'));
    $again = Connection_Store::rotate($ids['life']);
    $h->record('LIFE-09', 'Không rotate được key đã thu hồi', $again instanceof WP_Error, $again instanceof WP_Error ? $again->get_error_code() : 'rotated');
}

/* ------------------------------------------------------------------ rate */

if ($h->suite('rate')) {
    $bucket = static fn (string $name): int => Rate_Limiter::peek('c:'.$ids[$name], Gateway::RATE_WINDOW);
    $h->wait_window_start(Gateway::RATE_WINDOW, 35);
    for ($i = 0; $i < 10; $i++) {
        $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('rl'));
    }
    $h->record('RATE-01', '10 request tuần tự /resources/{r} → bộ đếm = 10 (đếm 1 lần/request)', $bucket('rl') === 10, 'bucket='.$bucket('rl'));
    for ($i = 0; $i < 5; $i++) {
        $h->http('GET', "$G/discovery", null, $ai('rl_peer'));
    }
    $h->record('RATE-02', '5 request /discovery → bộ đếm = 5', $bucket('rl_peer') === 5, 'bucket='.$bucket('rl_peer'));

    /*
     * Concurrent bursts: the outcome is checked against the counter rows, so the check is exact even when a slow
     * site spreads the burst over two windows. With lost updates the hit total would fall short of the requests
     * that reached PHP; with a non-atomic check the 200/429 split would not match max(0, hits - limit) per window.
     */
    $burstCheck = static function (string $id, string $desc, int $requests, int $preset) use ($h, $wpdb, $ids, $ai, $G): array {
        $table = Integration::rate_limit_table();
        $prefix = 'c:'.$ids['rl'].'@';
        $h->wait_window_start(Gateway::RATE_WINDOW, 2);
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE bucket LIKE %s", $wpdb->esc_like($prefix).'%'));
        $first = time() - time() % Gateway::RATE_WINDOW;
        if ($preset > 0) {
            $wpdb->query($wpdb->prepare("INSERT INTO $table (bucket, hits, expires_at) VALUES (%s, %d, %d)", $prefix.$first, $preset, $first + 2 * Gateway::RATE_WINDOW));
        }
        $started = microtime(true);
        $burst = $h->multi(array_fill(0, $requests, ['GET', "$G/discovery", null, $ai('rl')]));
        $elapsed = round(microtime(true) - $started, 1);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT bucket, hits FROM $table WHERE bucket LIKE %s ORDER BY bucket", $wpdb->esc_like($prefix).'%'), ARRAY_A);
        $hits = [];
        foreach ($rows as $row) {
            $hits[substr($row['bucket'], strlen($prefix))] = (int) $row['hits'];
        }
        $histogram = array_count_values(array_map(static fn ($r) => (string) $r['status'], $burst));
        ksort($histogram);
        $ok = $histogram['200'] ?? 0;
        $limited = $histogram['429'] ?? 0;
        $expected429 = 0;
        foreach ($hits as $window => $n) {
            $base = (int) $window === $first ? $preset : 0;
            $expected429 += max(0, $n - max(Gateway::RATE_LIMIT_PER_MINUTE, $base));
        }
        $pass = $ok + $limited === $requests && array_sum($hits) - $preset === $requests && $limited === $expected429 && ($preset === 0 || $limited > 0);
        $h->record($id, $desc, $pass, 'status='.json_encode($histogram).' hits_per_window='.json_encode($hits)." preset=$preset expected_429=$expected429 elapsed={$elapsed}s");

        return array_values(array_filter($burst, static fn ($r) => $r['status'] === 429));
    };
    $limited = $burstCheck('RATE-03', '150 request đồng thời (giới hạn 120/phút): bộ đếm nguyên tử, số 429 = phần vượt 120 của từng cửa sổ', 150, 0);
    $limited = array_merge($limited, $burstCheck('RATE-03b', '60 request đồng thời khi cửa sổ đã có 100 hit → 20×200 + 40×429', 60, 100));
    $retry = array_unique(array_map(static fn ($r) => (int) ($r['headers']['retry-after'] ?? 0), $limited));
    $h->record('RATE-04', '429 có Retry-After trong (0, 60] và mã omi_ai_rate_limited', $limited !== [] && min($retry) > 0 && max($retry) <= 60
        && array_values(array_unique(array_map(static fn ($r) => $r['json']['code'] ?? '', $limited))) === ['omi_ai_rate_limited'], 'retry_after='.json_encode(array_values($retry)));
    $h->expect('RATE-05', 'Kết nối khác cùng IP không bị ảnh hưởng', $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('rl_peer')), 200);

    $wpdb->query($wpdb->prepare('REPLACE INTO '.Integration::rate_limit_table().' (bucket, hits, expires_at) VALUES (%s, %d, %d)',
        'c:'.$ids['rotate'].'@'.(time() - time() % Gateway::RATE_WINDOW), Gateway::RATE_LIMIT_PER_MINUTE, time() + Gateway::RATE_WINDOW));
    $h->expect('RATE-06', 'Kết nối đã hết lượt → 429', $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('rotate')), 429, 'omi_ai_rate_limited');
    $rot = Connection_Store::rotate($ids['rotate']);
    $h->secrets([$rot['key']]);
    $keys['rotate'] = $rot['key'];
    $h->expect('RATE-07', 'Rotate không đặt lại bộ đếm (key mới vẫn 429 trong cửa sổ)', $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('rotate')), 429, 'omi_ai_rate_limited');
    Connection_Store::set_status($ids['rotate'], Connection_Store::STATUS_REVOKED);
    $h->expect('RATE-08', 'Revoke: key bị từ chối bằng 401, không dùng được để vượt giới hạn', $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('rotate')), 401);

    $resetUnauth();
    $h->wait_window_start(Gateway::UNAUTH_WINDOW, Gateway::UNAUTH_WINDOW - 60);
    $fake = ['X-Omi-AI-Key: omiai_deadbeef_'.str_repeat('B', 43)];
    $flood = $h->multi(array_fill(0, Gateway::UNAUTH_PER_IP_LIMIT + 10, ['GET', "$G/discovery", null, $fake]));
    $c401 = count(array_filter($flood, static fn ($r) => $r['status'] === 401));
    $c429 = array_filter($flood, static fn ($r) => $r['status'] === 429);
    $h->record('RATE-09', (Gateway::UNAUTH_PER_IP_LIMIT + 10).' key giả đồng thời từ 1 IP → đúng '.Gateway::UNAUTH_PER_IP_LIMIT.'×401 + 10×429', $c401 === Gateway::UNAUTH_PER_IP_LIMIT && count($c429) === 10, "401=$c401 429=".count($c429));
    $h->record('RATE-10', '429 chưa xác thực có Retry-After ≤ cửa sổ', $c429 !== [] && min(array_map(static fn ($r) => (int) ($r['headers']['retry-after'] ?? 0), $c429)) > 0
        && max(array_map(static fn ($r) => (int) ($r['headers']['retry-after'] ?? 0), $c429)) <= Gateway::UNAUTH_WINDOW, 'ok');
    $h->expect('RATE-11', 'Sau flood key giả: key hợp lệ cùng IP vẫn 200 (không DoS chéo)', $h->http('GET', "$G/discovery", null, $ai('full')), 200);
    $h->expect('RATE-12', 'Key hợp lệ thứ hai cùng IP vẫn 200', $h->http('GET', "$G/resources/$readable?per_page=1", null, $ai('read')), 200);
    $h->expect('RATE-13', 'Thiếu key cũng bị giới hạn (429)', $h->http('GET', "$G/discovery"), 429, 'omi_ai_too_many_failures');
    $h->expect('RATE-14', 'X-Forwarded-For giả không thoát được giới hạn (không có proxy tin cậy)', $h->http('GET', "$G/discovery", null, array_merge($fake, ['X-Forwarded-For: 203.0.113.'.random_int(1, 254)])), 429, 'omi_ai_too_many_failures');
    $resetUnauth();
    $h->wait_window_start(Gateway::UNAUTH_WINDOW, Gateway::UNAUTH_WINDOW - 120);
    $mixed = [];
    for ($i = 0; $i < 40; $i++) {
        $mixed[] = ['GET', "$G/discovery", null, $fake];
        $mixed[] = ['GET', "$G/discovery", null, $ai('rl_peer')];
        $mixed[] = ['GET', "$G/resources/$readable?per_page=1", null, $ai('read')];
    }
    $mixedOut = $h->multi($mixed);
    $by = static fn (int $offset): array => array_count_values(array_map(static fn ($r) => (string) $r['status'], array_values(array_filter($mixedOut, static fn ($k) => $k % 3 === $offset, ARRAY_FILTER_USE_KEY))));
    $fakeStats = $by(0);
    $peerStats = $by(1);
    $readStats = $by(2);
    $h->record('RATE-16', '120 request đồng thời từ 1 IP: 40 key giả + 2×40 key hợp lệ → key giả 30×401+10×429, key hợp lệ 100% 200',
        $fakeStats == ['401' => Gateway::UNAUTH_PER_IP_LIMIT, '429' => 40 - Gateway::UNAUTH_PER_IP_LIMIT] && $peerStats == ['200' => 40] && $readStats == ['200' => 40],
        'fake='.json_encode($fakeStats).' peer='.json_encode($peerStats).' read='.json_encode($readStats));
    update_option('omi_ai_trusted_proxies', "127.0.0.1\n::1", false);
    $h->expect('RATE-15', 'Có proxy tin cậy: IP khách lấy từ X-Forwarded-For (bộ đếm riêng)', $h->http('GET', "$G/discovery", null, array_merge($fake, ['X-Forwarded-For: 198.51.100.'.random_int(1, 254)])), 401, 'omi_ai_invalid_key');
    $h->restore_option('omi_ai_trusted_proxies');
    $resetUnauth();
}

/* ------------------------------------------------------------------ audit */

if ($h->suite('audit')) {
    $resetUnauth();
    $count = static fn (): int => (int) $wpdb->get_var('SELECT COUNT(*) FROM '.Integration::audit_table());
    // Expected rows follow the per-IP counter rows, so a burst that crosses a window boundary is still exact.
    $allowedRows = static function () use ($wpdb): array {
        $rows = $wpdb->get_col('SELECT hits FROM '.Integration::rate_limit_table()." WHERE bucket LIKE 'u:%' AND bucket NOT LIKE 'u:*@%'");

        return [array_sum(array_map(static fn ($n) => min((int) $n, Gateway::UNAUTH_PER_IP_LIMIT + 1), $rows)), count($rows)];
    };
    $h->wait_window_start(Gateway::UNAUTH_WINDOW, Gateway::UNAUTH_WINDOW - 60);
    $before = $count();
    $h->multi(array_fill(0, Gateway::UNAUTH_PER_IP_LIMIT + 20, ['GET', "$G/discovery", null, []]));
    $added = $count() - $before;
    [$expected, $windows] = $allowedRows();
    $h->record('AUDIT-01', (Gateway::UNAUTH_PER_IP_LIMIT + 20).' request ẩn danh → chỉ ghi '.(Gateway::UNAUTH_PER_IP_LIMIT + 1).' dòng audit/cửa sổ', $added === $expected && $added <= $windows * (Gateway::UNAUTH_PER_IP_LIMIT + 1), "added=$added expected=$expected windows=$windows");
    $resetUnauth();
    $h->wait_window_start(Gateway::UNAUTH_WINDOW, Gateway::UNAUTH_WINDOW - 60);
    $before = $count();
    $h->multi(array_fill(0, Gateway::UNAUTH_PER_IP_LIMIT + 5, ['GET', "$G/no-such-route", null, []]));
    $added = $count() - $before;
    [$expected, $windows] = $allowedRows();
    $h->record('AUDIT-02', 'Route không tồn tại dưới omi-ai/v1 cũng bị giới hạn ghi log', $added === $expected && $added <= $windows * (Gateway::UNAUTH_PER_IP_LIMIT + 1), "added=$added expected=$expected windows=$windows");
    $resetUnauth();
    $before = $count();
    $h->http('GET', "$G/discovery", null, $ai('full'));
    $row = $wpdb->get_row('SELECT connection_id, key_prefix, route, ip FROM '.Integration::audit_table().' ORDER BY id DESC LIMIT 1', ARRAY_A);
    $h->record('AUDIT-03', 'Request hợp lệ được ghi với key_prefix, IP đã che', $count() === $before + 1 && (int) $row['connection_id'] === $ids['full']
        && strlen((string) $row['key_prefix']) === 8 && preg_match('/\.0$|::$/', (string) $row['ip']) === 1, json_encode($row));
    $leaks = 0;
    foreach ($keys as $key) {
        $leaks += (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Integration::audit_table().' WHERE route LIKE %s OR key_prefix LIKE %s',
            '%'.$wpdb->esc_like(substr($key, 15, 20)).'%', '%'.$wpdb->esc_like(substr($key, 15, 8)).'%'));
    }
    $h->record('AUDIT-04', 'Audit log không chứa secret của key', $leaks === 0, "matches=$leaks");
}

/* ------------------------------------------------------------------ runtime */

if ($h->suite('runtime')) {
    $options = [Runtime_Mode::OPTION_MODE, Runtime_Mode::OPTION_BLOCK_WP_CRON, Revision_Manager::OPTION_DISABLED, Runtime_Mode::OPTION_MIGRATED, OMI_SEO_AI_BRIDGE_OPTION_READ, OMI_SEO_AI_BRIDGE_OPTION_WRITE];
    $tokensPresent = get_option(OMI_SEO_AI_BRIDGE_OPTION_READ, '') !== '' || get_option(OMI_SEO_AI_BRIDGE_OPTION_WRITE, '') !== '';
    if ($tokensPresent) {
        $h->skip('RT-*', 'Site đang có token SEO-OPS thật; không thay đổi cấu hình runtime của site đang kết nối.');
    } else {
        foreach ($options as $option) {
            $h->remember_option($option);
        }
        $state = static fn (): array => ['seo_ops' => Runtime_Mode::is_seo_ops(), 'cron' => Runtime_Mode::block_wp_cron(), 'revisions' => Runtime_Mode::revisions_disabled()];
        $set = static function (array $values) use ($options): void {
            foreach ($options as $option) {
                if (array_key_exists($option, $values)) {
                    $values[$option] === null ? delete_option($option) : update_option($option, $values[$option], false);
                }
            }
        };
        $tokens = [OMI_SEO_AI_BRIDGE_OPTION_READ => 'qa-reg-'.wp_generate_password(24, false), OMI_SEO_AI_BRIDGE_OPTION_WRITE => 'qa-reg-'.wp_generate_password(24, false)];
        $clear = array_fill_keys($options, null);
        $cases = [
            'RT-01' => ['Auto, chưa có token → độc lập, không can thiệp', $clear + [Runtime_Mode::OPTION_MIGRATED => '1.1.0'], ['seo_ops' => false, 'cron' => false, 'revisions' => false]],
            'RT-02' => ['Auto + admin nhập token SEO-OPS → đồng bộ, KHÔNG chặn cron/revisions', array_merge($clear, [Runtime_Mode::OPTION_MIGRATED => '1.1.0'], $tokens), ['seo_ops' => true, 'cron' => false, 'revisions' => false]],
            'RT-03' => ['SEO-OPS tường minh → chặn cron, tắt revisions (hành vi cũ)', array_merge($clear, [Runtime_Mode::OPTION_MODE => 'seo_ops', Runtime_Mode::OPTION_MIGRATED => '1.1.0']), ['seo_ops' => true, 'cron' => true, 'revisions' => true]],
            'RT-04' => ['SEO-OPS + admin tắt từng mục', array_merge($clear, [Runtime_Mode::OPTION_MODE => 'seo_ops', Runtime_Mode::OPTION_BLOCK_WP_CRON => '0', Revision_Manager::OPTION_DISABLED => '0']), ['seo_ops' => true, 'cron' => false, 'revisions' => false]],
            'RT-05' => ['Độc lập tường minh + token → không đồng bộ, không can thiệp', array_merge($clear, [Runtime_Mode::OPTION_MODE => 'standalone'], $tokens), ['seo_ops' => false, 'cron' => false, 'revisions' => false]],
            'RT-06' => ['Độc lập + admin chủ động bật chặn cron', array_merge($clear, [Runtime_Mode::OPTION_MODE => 'standalone', Runtime_Mode::OPTION_BLOCK_WP_CRON => '1']), ['seo_ops' => false, 'cron' => true, 'revisions' => false]],
        ];
        foreach ($cases as $id => [$label, $values, $expected]) {
            $set($values);
            $actual = $state();
            $h->record($id, $label, $actual === $expected, json_encode($actual));
        }
        $set(array_merge($clear, $tokens));
        Runtime_Mode::migrate();
        $pinned = $state() + ['mode' => Runtime_Mode::configured_mode()];
        $h->record('RT-07', 'Nâng cấp 1.0.97 có token SEO-OPS → ghim seo_ops, giữ chặn cron/tắt revisions', $pinned === ['seo_ops' => true, 'cron' => true, 'revisions' => true, 'mode' => 'seo_ops'], json_encode($pinned));
        $set([OMI_SEO_AI_BRIDGE_OPTION_READ => null, OMI_SEO_AI_BRIDGE_OPTION_WRITE => null]);
        $h->record('RT-08', 'Sau khi ghim, xóa token không đổi hành vi', $state() === ['seo_ops' => true, 'cron' => true, 'revisions' => true], json_encode($state()));
        $set(array_merge($clear, $tokens, [Revision_Manager::OPTION_DISABLED => '0']));
        Runtime_Mode::migrate();
        $h->record('RT-09', 'Nâng cấp khi admin 1.0.97 đã bật revisions → giữ revisions', $state()['revisions'] === false && $state()['cron'] === true, json_encode($state()));
        $set(array_merge($clear, [Runtime_Mode::OPTION_MIGRATED => '1.1.0'], $tokens));
        $h->record('RT-10', 'Wp_Cron_Disabler / Revision_Manager theo Runtime_Mode (auto + token: không can thiệp)',
            \OmiSeoAiBridge\Wp_Cron_Disabler::is_disabled() === false && Revision_Manager::is_disabled() === false, 'cron='.var_export(\OmiSeoAiBridge\Wp_Cron_Disabler::is_disabled(), true));
        foreach ($options as $option) {
            $h->restore_option($option);
        }
    }
}

/* ------------------------------------------------------------------ legacy */

if ($h->suite('legacy')) {
    $configured = get_option(OMI_SEO_AI_BRIDGE_OPTION_READ, '') !== '' || get_option(OMI_SEO_AI_BRIDGE_OPTION_WRITE, '') !== '';
    $h->expect('LEG-01', 'Route legacy với key AI → 401/403', $h->http('GET', '/omi-seo-ai/v1/heartbeat', null, ['Authorization: Bearer '.$keys['full']]), [401, 403]);
    if ($configured) {
        $h->skip('LEG-02..06', 'Site có token SEO-OPS thật; harness không đọc hay thay token.');
    } else {
        $h->expect('LEG-02', 'Chưa cấu hình token: Bearer bất kỳ → 401/403', $h->http('GET', '/omi-seo-ai/v1/heartbeat', null, ['Authorization: Bearer anything']), [401, 403]);
        $h->expect('LEG-03', 'Chưa cấu hình token: Bearer rỗng → 401/403', $h->http('GET', '/omi-seo-ai/v1/heartbeat', null, ['Authorization: Bearer ']), [401, 403]);
        $h->remember_option(OMI_SEO_AI_BRIDGE_OPTION_READ);
        $h->remember_option(OMI_SEO_AI_BRIDGE_OPTION_WRITE);
        $read = 'qa-reg-'.wp_generate_password(40, false);
        $write = 'qa-reg-'.wp_generate_password(40, false);
        $h->secrets([$read, $write]);
        update_option(OMI_SEO_AI_BRIDGE_OPTION_READ, $read, false);
        update_option(OMI_SEO_AI_BRIDGE_OPTION_WRITE, $write, false);
        $h->expect('LEG-04', 'Token read legacy vẫn hoạt động (tương thích ngược)', $h->http('GET', '/omi-seo-ai/v1/heartbeat', null, ['Authorization: Bearer '.$read]), 200);
        $h->expect('LEG-05', 'Token legacy trên omi-ai/v1 → 401', $h->http('GET', "$G/discovery", null, ['Authorization: Bearer '.$write]), 401);
        $h->expect('LEG-06', 'Token write legacy không thay được key AI (X-Omi-AI-Key)', $h->http('GET', "$G/discovery", null, ['X-Omi-AI-Key: '.$write]), 401, 'omi_ai_invalid_key');
        $h->restore_option(OMI_SEO_AI_BRIDGE_OPTION_READ);
        $h->restore_option(OMI_SEO_AI_BRIDGE_OPTION_WRITE);
    }
    $resetUnauth();
}

$h->finish();

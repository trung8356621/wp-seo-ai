<?php

declare(strict_types=1);

/**
 * WP Sync Exclusions — plugin behaviour (no WP bootstrap, in-memory stubs).
 *
 * Covers: effective set (posts + categories incl. children), SSOT merge into
 * Sync_Provider::sync_excluded_post_ids(), deterministic revision, reconcile success
 * (state, preserved warnings, re-import queue), failure + backoff retry, category drift
 * detection by cron, re-import batch, and wiring of settings save / UI links.
 *
 * php tests/SyncExclusionsTest.php
 */

namespace {
    define('ABSPATH', __DIR__.'/');
    define('OMI_SEO_AI_BRIDGE_OPTION_READ', 'omi_seo_read_token');

    final class WP_Term
    {
        public function __construct(public int $term_id, public string $taxonomy, public string $name = '', public int $count = 0)
        {
        }
    }

    final class WP_Post
    {
        public function __construct(public int $ID, public string $post_type = 'post', public string $post_status = 'publish', public string $post_title = '')
        {
        }
    }

    final class WP_Error
    {
        public function __construct(private string $message)
        {
        }

        public function get_error_message(): string
        {
            return $this->message;
        }
    }

    $GLOBALS['omi_test'] = [
        'options' => [],
        'terms' => [],          // id => WP_Term
        'children' => [],       // id => list<int>
        'objects' => [],        // term id => list<int>
        'posts' => [],          // id => WP_Post
        'responses' => [],      // queued wp_remote_post responses
        'requests' => [],
        'now_offset' => 0,
    ];

    function get_option(string $key, mixed $default = false): mixed
    {
        return $GLOBALS['omi_test']['options'][$key] ?? $default;
    }

    function update_option(string $key, mixed $value, mixed $autoload = null): bool
    {
        $GLOBALS['omi_test']['options'][$key] = $value;

        return true;
    }

    function taxonomy_exists(string $taxonomy): bool
    {
        return in_array($taxonomy, ['category', 'product_cat'], true);
    }

    function get_term(int $id): mixed
    {
        return $GLOBALS['omi_test']['terms'][$id] ?? null;
    }

    function get_term_children(int $id, string $taxonomy): array
    {
        return $GLOBALS['omi_test']['children'][$id] ?? [];
    }

    function get_objects_in_term(array $termIds, string $taxonomy): array
    {
        $out = [];
        foreach ($termIds as $termId) {
            $out = array_merge($out, $GLOBALS['omi_test']['objects'][$termId] ?? []);
        }

        return array_map('strval', array_values(array_unique($out)));
    }

    function get_post(int $id): mixed
    {
        return $GLOBALS['omi_test']['posts'][$id] ?? null;
    }

    function wp_json_encode(mixed $data, int $flags = 0, int $depth = 512): string|false
    {
        return json_encode($data, $flags, $depth);
    }

    function home_url(string $path = ''): string
    {
        return 'https://example.com'.$path;
    }

    function omi_seo_ai_bridge_laravel_api_url(): string
    {
        return 'https://seo-ops.example';
    }

    function wp_parse_url(string $url, int $component = -1): mixed
    {
        return parse_url($url, $component);
    }

    function wp_remote_post(string $url, array $args): mixed
    {
        $GLOBALS['omi_test']['requests'][] = ['url' => $url, 'body' => json_decode((string) $args['body'], true)];

        return array_shift($GLOBALS['omi_test']['responses']) ?? new WP_Error('no response queued');
    }

    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }

    function wp_remote_retrieve_response_code(array $response): int
    {
        return (int) $response['code'];
    }

    function wp_remote_retrieve_body(array $response): string
    {
        return (string) $response['body'];
    }

    function sanitize_text_field(string $value): string
    {
        return trim(strip_tags($value));
    }

    function add_action(...$args): bool
    {
        return true;
    }

    function add_filter(...$args): bool
    {
        return true;
    }
}

namespace OmiSeoAiBridge {
    // Stub: records re-import pushes; fails for ids listed in $GLOBALS['omi_test']['push_fail'].
    final class Laravel_Push_Sync
    {
        /** @var list<int> */
        public static array $pushed = [];

        public static function push_post_now(int $postId): array
        {
            if (in_array($postId, $GLOBALS['omi_test']['push_fail'] ?? [], true)) {
                return ['success' => false, 'message' => 'HTTP error'];
            }
            self::$pushed[] = $postId;

            return ['success' => true, 'message' => 'ok'];
        }
    }
}

namespace {
    require_once dirname(__DIR__).'/includes/class-sync-provider.php';
    require_once dirname(__DIR__).'/includes/class-sync-exclusions.php';

    use OmiSeoAiBridge\Laravel_Push_Sync;
    use OmiSeoAiBridge\Sync_Exclusions;
    use OmiSeoAiBridge\Sync_Provider;

    $failures = 0;

    function omi_ex_assert(bool $ok, string $message): void
    {
        global $failures;
        echo ($ok ? 'PASS  ' : 'FAIL  ').$message."\n";
        if (! $ok) {
            $failures++;
        }
    }

    function omi_ex_ok_response(array $extra = []): array
    {
        return ['code' => 200, 'body' => json_encode(array_merge([
            'success' => true,
            'excluded' => 0,
            'restored' => 0,
            'outcomes' => ['soft_deleted' => 0, 'preserved' => 0, 'not_imported' => 0],
            'released_wp_ids' => [],
            'preserved' => [],
        ], $extra))];
    }

    $t = &$GLOBALS['omi_test'];
    $t['terms'][10] = new WP_Term(10, 'category', 'News', 3);
    $t['terms'][11] = new WP_Term(11, 'category', 'News child', 1);
    $t['terms'][20] = new WP_Term(20, 'product_cat', 'Outlet', 1);
    $t['terms'][30] = new WP_Term(30, 'post_tag', 'Tag');
    $t['children'][10] = [11];
    $t['objects'][10] = [101, 102];
    $t['objects'][11] = [103];
    $t['objects'][20] = [201];
    foreach ([101, 102, 103, 104, 105, 201, 300] as $id) {
        $t['posts'][$id] = new WP_Post($id, $id === 201 ? 'product' : 'post');
    }
    $t['posts'][500] = new WP_Post(500, 'attachment');
    $t['options']['show_on_front'] = 'page';
    $t['options']['page_on_front'] = 300;
    $t['options'][OMI_SEO_AI_BRIDGE_OPTION_READ] = 'token';

    // --- Effective set + SSOT --------------------------------------------------------------
    $t['responses'][] = omi_ex_ok_response([
        'excluded' => 5,
        'outcomes' => ['soft_deleted' => 2, 'preserved' => 1, 'not_imported' => 2],
        'preserved' => [['wp_post_id' => 102, 'article_id' => 9, 'title' => 'Edited <b>copy</b>', 'reasons' => ['local_edits'], 'reason_labels' => ['Có nội dung chỉnh sửa']]],
    ]);
    $saved = Sync_Exclusions::save_settings([10, 20, 30, 999], [102, 104, 500]);

    omi_ex_assert(get_option(Sync_Exclusions::OPTION_TERMS) === [10, 20], 'Only existing category/product_cat terms are stored (tag + unknown dropped)');
    omi_ex_assert(get_option(Sync_Exclusions::OPTION_POSTS) === [102, 104], 'Only real content posts are stored (attachment dropped)');
    $map = Sync_Exclusions::effective_map();
    omi_ex_assert(array_keys($map) === [101, 102, 103, 104, 201], 'Effective set = posts + category objects incl. child category');
    omi_ex_assert($map[102]['source'] === 'both' && $map[103]['term_ids'] === [10], 'Source/term attribution (child reported under selected root)');
    $ssot = Sync_Provider::sync_excluded_post_ids();
    sort($ssot);
    omi_ex_assert($ssot === [101, 102, 103, 104, 201, 300], 'Sync_Provider SSOT merges exclusions with static front page');
    omi_ex_assert(Sync_Provider::is_sync_excluded_post(103) && ! Sync_Provider::is_sync_excluded_post(105), 'is_sync_excluded_post honours exclusions');

    // --- Reconcile success -------------------------------------------------------------------
    omi_ex_assert($saved['success'] === true, 'Save applies immediately and reconciles with SEO-OPS');
    $request = $t['requests'][0] ?? [];
    omi_ex_assert(($request['url'] ?? '') === 'https://seo-ops.example/api/seo-wp-bridge/sync-exclusions', 'Reconcile hits the bridge endpoint');
    omi_ex_assert(count($request['body']['exclusions'] ?? []) === 5 && ($request['body']['category_ids'] ?? null) === [10, 20], 'Payload carries the full rule set');
    $state = Sync_Exclusions::state();
    omi_ex_assert($state['acked_revision'] === Sync_Exclusions::payload()['revision'] && $state['attempts'] === 0, 'Acked revision recorded');
    omi_ex_assert(($state['preserved'][0]['wp_post_id'] ?? 0) === 102 && $state['preserved'][0]['title'] === 'Edited copy', 'Preserved warning stored (sanitized)');
    omi_ex_assert(Sync_Exclusions::needs_reconcile() === false, 'Nothing pending after ack');

    // --- Revision determinism + drift detection ------------------------------------------------
    $rev = Sync_Exclusions::payload()['revision'];
    Sync_Exclusions::flush();
    omi_ex_assert(Sync_Exclusions::payload()['revision'] === $rev, 'Revision is deterministic');
    $t['objects'][10][] = 105; // post moved into an excluded category
    Sync_Exclusions::flush();
    omi_ex_assert(Sync_Exclusions::needs_reconcile(), 'Category membership drift is detected');

    // --- Failure + backoff retry ---------------------------------------------------------------
    $t['responses'][] = new WP_Error('cURL error 28: timeout');
    $before = count($t['requests']);
    Sync_Exclusions::cron_tick();
    $state = Sync_Exclusions::state();
    omi_ex_assert(count($t['requests']) === $before + 1, 'Cron reconciles the drift');
    omi_ex_assert(str_contains((string) $state['last_error'], 'timeout') && (int) $state['attempts'] === 1, 'Connection failure recorded');
    omi_ex_assert((int) $state['next_retry_at'] >= time() + 59, 'Backoff schedules the retry');
    omi_ex_assert($state['acked_revision'] === $rev, 'Last acked revision kept on failure');

    Sync_Exclusions::cron_tick();
    omi_ex_assert(count($t['requests']) === $before + 1, 'No retry before backoff elapses');

    $t['options'][Sync_Exclusions::OPTION_STATE]['next_retry_at'] = time() - 1;
    $t['responses'][] = omi_ex_ok_response(['excluded' => 6]);
    Sync_Exclusions::cron_tick();
    $state = Sync_Exclusions::state();
    omi_ex_assert(count($t['requests']) === $before + 2 && $state['last_error'] === '' && $state['attempts'] === 0, 'Automatic retry succeeds and clears error');
    omi_ex_assert(! Sync_Exclusions::needs_reconcile(), 'Drift acked');

    omi_ex_assert(Sync_Exclusions::backoff_seconds(1) === 60 && Sync_Exclusions::backoff_seconds(3) === 240 && Sync_Exclusions::backoff_seconds(20) === 3600, 'Exponential backoff capped at 1h');

    $t['responses'][] = ['code' => 500, 'body' => json_encode(['success' => false, 'message' => 'boom'])];
    $failed = Sync_Exclusions::reconcile_now();
    omi_ex_assert($failed['success'] === false && str_contains(Sync_Exclusions::state()['last_error'], 'HTTP 500'), 'HTTP error is a failure, not an ack');
    $t['responses'][] = omi_ex_ok_response();
    Sync_Exclusions::reconcile_now();

    // --- Removal → released posts re-imported, no override for still-excluded ----------------
    $t['responses'][] = omi_ex_ok_response(['released_wp_ids' => [101, 103, 104, 105]]);
    Sync_Exclusions::save_settings([20], [102]);
    omi_ex_assert(get_option(Sync_Exclusions::OPTION_REIMPORT) === [101, 103, 104, 105], 'Released posts queued for re-import');

    $t['push_fail'] = [104];
    Sync_Exclusions::process_reimport_queue();
    omi_ex_assert(Laravel_Push_Sync::$pushed === [101, 103], 'Re-import pushes in order and stops on failure');
    omi_ex_assert(get_option(Sync_Exclusions::OPTION_REIMPORT) === [104, 105], 'Failed re-import kept for retry');
    $t['push_fail'] = [];
    Sync_Exclusions::process_reimport_queue();
    omi_ex_assert(get_option(Sync_Exclusions::OPTION_REIMPORT) === [] && Laravel_Push_Sync::$pushed === [101, 103, 104, 105], 'Re-import completes on retry');

    Sync_Exclusions::queue_reimport([102]);
    Sync_Exclusions::process_reimport_queue();
    omi_ex_assert(! in_array(102, Laravel_Push_Sync::$pushed, true) && get_option(Sync_Exclusions::OPTION_REIMPORT) === [], 'Still-excluded post is never re-pushed');

    // --- Missing connection → pending, retried later -----------------------------------------
    unset($t['options'][OMI_SEO_AI_BRIDGE_OPTION_READ]);
    $offline = Sync_Exclusions::save_settings([], [104]);
    omi_ex_assert($offline['success'] === false && Sync_Exclusions::needs_reconcile(), 'Unconfigured connection leaves exclusions pending for retry');

    // --- Wiring (source contracts) -------------------------------------------------------------
    $root = dirname(__DIR__);
    $bootstrap = (string) file_get_contents($root.'/omi-seo-ai-bridge.php');
    $view = (string) file_get_contents($root.'/views/partials/sync-exclusions.php');
    $push = (string) file_get_contents($root.'/includes/class-laravel-push-sync.php');
    omi_ex_assert(str_contains($bootstrap, "includes/class-sync-exclusions.php") && str_contains($bootstrap, 'Sync_Exclusions::register()'), 'Bootstrap loads and registers Sync_Exclusions');
    omi_ex_assert(str_contains($bootstrap, 'Sync_Exclusions::save_settings(') && str_contains($bootstrap, "wp_verify_nonce(\$nonce, 'omi_seo_ai_bridge_save_settings')"), 'Settings save applies exclusions behind the settings nonce');
    omi_ex_assert(str_contains($view, 'laravel_edit_url_for_post') && str_contains($view, 'esc_url($omi_ex_url)'), 'Preserved warnings link to SEO-OPS Edit Article (escaped)');
    omi_ex_assert(str_contains($push, 'Sync_Provider::is_sync_excluded_post($postId)'), 'Push paths still gate on the SSOT');
    omi_ex_assert(! str_contains((string) file_get_contents($root.'/includes/class-sync-exclusions.php'), 'wp_update_post')
        && ! str_contains((string) file_get_contents($root.'/includes/class-sync-exclusions.php'), 'wp_trash_post'), 'Exclusions never modify WordPress posts');

    echo $failures === 0 ? "\nOK\n" : "\nFAILURES: {$failures}\n";
    exit($failures === 0 ? 0 : 1);
}

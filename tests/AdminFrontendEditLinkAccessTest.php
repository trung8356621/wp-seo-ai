<?php

declare(strict_types=1);

/**
 * Frontend edit button must never reach visitors without edit permission.
 *
 * php tests/AdminFrontendEditLinkAccessTest.php
 */

namespace {
    define('ABSPATH', __DIR__.'/');
    define('OMI_SEO_AI_BRIDGE_URL', 'https://wp.test/wp-content/plugins/wp-seo-ai/');
    define('OMI_SEO_AI_BRIDGE_VERSION', '0.0.0-test');

    final class WP_Post
    {
        public function __construct(public int $ID, public string $post_type = 'post')
        {
        }
    }

    final class WP_Term
    {
        public function __construct(public int $term_id, public string $taxonomy)
        {
        }
    }

    final class WP_Admin_Bar
    {
        /** @var list<array<string, mixed>> */
        public array $nodes = [];

        /** @param array<string, mixed> $node */
        public function add_node(array $node): void
        {
            $this->nodes[] = $node;
        }
    }

    $GLOBALS['view'] = null;
    $GLOBALS['caps'] = null; // null = anonymous visitor
    $GLOBALS['styles'] = [];

    function add_action(...$args): void {}
    function add_filter(...$args): void {}
    function __(string $text, string $domain = ''): string { return $text; }
    function esc_html__(string $text, string $domain = ''): string { return $text; }
    function esc_attr__(string $text, string $domain = ''): string { return $text; }
    function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
    function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
    function esc_url(string $url): string { return htmlspecialchars($url, ENT_QUOTES); }
    function wp_json_encode(mixed $value): string { return (string) json_encode($value); }
    function wp_enqueue_style(string $handle, ...$args): void { $GLOBALS['styles'][] = $handle; }
    function get_option(string $key, mixed $default = false): mixed { return $default; }
    function home_url(string $path = ''): string { return 'https://wp.test'.$path; }
    function add_query_arg(array $args, string $url): string { return $url.'?'.http_build_query($args); }
    function is_admin(): bool { return false; }
    function is_admin_bar_showing(): bool { return $GLOBALS['caps'] !== null; }
    function is_user_logged_in(): bool { return $GLOBALS['caps'] !== null; }
    function current_user_can(string $cap, ...$args): bool { return in_array($cap, $GLOBALS['caps'] ?? [], true); }
    function get_queried_object(): mixed { return $GLOBALS['view']; }
    function get_queried_object_id(): int
    {
        $view = $GLOBALS['view'];

        return $view instanceof WP_Post ? $view->ID : ($view instanceof WP_Term ? $view->term_id : 0);
    }
    function get_post_type(int $id): string { return $GLOBALS['view'] instanceof WP_Post ? $GLOBALS['view']->post_type : 'post'; }
    function is_singular(mixed $types = ''): bool
    {
        $view = $GLOBALS['view'];

        return $view instanceof WP_Post && ($types === '' || in_array($view->post_type, (array) $types, true));
    }
    function is_product(): bool { return is_singular('product'); }
    function is_category(): bool { return $GLOBALS['view'] instanceof WP_Term && $GLOBALS['view']->taxonomy === 'category'; }
    function is_tag(): bool { return $GLOBALS['view'] instanceof WP_Term && $GLOBALS['view']->taxonomy === 'post_tag'; }
    function is_tax(string $tax = ''): bool
    {
        $view = $GLOBALS['view'];

        return $view instanceof WP_Term && ! is_category() && ! is_tag() && ($tax === '' || $view->taxonomy === $tax);
    }
    function omi_seo_ai_bridge_laravel_api_url(): string { return 'https://laravel.test/api'; }
    function omi_seo_ai_bridge_laravel_app_base_url(?string $mode = null): string
    {
        return $mode === 'dev' ? 'http://localhost:8000' : 'https://laravel.test';
    }
    function omi_seo_ai_bridge_connection_hash(): string { return str_repeat('a', 64); }
}

namespace {
    use OmiSeoAiBridge\Admin_Frontend_Edit_Link as Link;

    require dirname(__DIR__).'/includes/class-admin-frontend-edit-link.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, bool $ok) use (&$failures, &$checks): void {
        $checks++;
        if (! $ok) {
            $failures++;
            fwrite(STDERR, "FAIL: {$name}\n");
        }
    };

    /** Everything the plugin emits on one frontend request. */
    $render = static function (mixed $view, ?array $caps): string {
        $GLOBALS['view'] = $view;
        $GLOBALS['caps'] = $caps;
        $GLOBALS['styles'] = [];
        (new ReflectionProperty(Link::class, 'rendered'))->setValue(null, false);
        $bar = new WP_Admin_Bar();

        ob_start();
        Link::enqueueAssets();
        echo $view instanceof WP_Term
            ? Link::filterArchiveTitle('Title')
            : Link::filterSingularTitle('Title', get_queried_object_id());
        Link::renderAfterProductTitle();
        Link::renderStandalone();
        Link::renderFooterInjection();
        Link::addAdminBarEditLink($bar);

        return ob_get_clean().implode('', $GLOBALS['styles']).json_encode($bar->nodes);
    };

    $views = [
        'home' => null,
        'post' => new WP_Post(11, 'post'),
        'page' => new WP_Post(12, 'page'),
        'product' => new WP_Post(13, 'product'),
        'category' => new WP_Term(21, 'category'),
        'tag' => new WP_Term(22, 'post_tag'),
        'product_cat' => new WP_Term(23, 'product_cat'),
    ];

    foreach ($views as $name => $view) {
        $check("anonymous {$name} gets the plain title only", $render($view, null) === 'Title[]');
        $check("subscriber {$name} gets the plain title only", $render($view, ['read']) === 'Title[]');

        if ($view === null) {
            continue;
        }

        $cap = $view instanceof WP_Term ? 'edit_term' : 'edit_post';
        foreach (['administrator' => ['manage_options'], 'editor' => [$cap]] as $role => $caps) {
            $html = $render($view, $caps);
            $check("{$role} {$name} keeps the edit button", str_contains($html, 'omi-admin-edit-below-title__link'));
            $check("{$role} {$name} keeps the redirect link", str_contains($html, 'wp-edit-redirect'));
            $check("{$role} {$name} keeps the admin bar link", str_contains($html, 'omi-seo-ai-edit-on-laravel'));
        }
    }

    $GLOBALS['view'] = null;
    $GLOBALS['caps'] = null;
    $check('sync/settings URL builder does not depend on the frontend gate', str_contains(Link::laravel_edit_url_for_post(11), 'wp_id=11'));

    if ($failures > 0) {
        fwrite(STDERR, "{$failures}/{$checks} checks failed\n");
        exit(1);
    }

    echo "AdminFrontendEditLinkAccessTest: {$checks} checks passed\n";
}

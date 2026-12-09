<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Markdown\PageSource;
use WP_UnitTestCase;

class MarkdownTest extends WP_UnitTestCase
{
    /** @var array<string, mixed> */
    protected array $server;

    public function set_up(): void
    {
        parent::set_up();

        $this->server = $_SERVER;
        $this->set_permalink_structure('/%postname%/');
    }

    public function tear_down(): void
    {
        $_SERVER = $this->server;

        parent::tear_down();
    }

    /**
     * Extensionless, so edge caches treat it as a page rather than a file.
     */
    public function test_url_appends_md_segment_to_a_trailing_slash(): void
    {
        $this->assertSame('https://example.com/about/md/', Markdown::url('https://example.com/about/'));
        $this->assertSame('https://example.com/md/', Markdown::url('https://example.com/'));
    }

    public function test_url_appends_md_segment_without_a_trailing_slash(): void
    {
        $this->assertSame('https://example.com/about/md', Markdown::url('https://example.com/about'));
    }

    public function test_plain_permalinks_have_no_markdown_url(): void
    {
        $this->assertSame('', Markdown::url('https://example.com/?page_id=2'));
        $this->assertSame('', Markdown::url(false));
    }

    public function test_files_have_no_markdown_url(): void
    {
        $this->assertSame('', Markdown::url('https://example.com/app/uploads/datasheet.pdf'));
        $this->assertSame('', Markdown::url('https://example.com/materials/door.SVG'));
        $this->assertSame('https://example.com/about.html/md', Markdown::url('https://example.com/about.html'));
        $this->assertSame('https://example.com/v1.2/md/', Markdown::url('https://example.com/v1.2/'));
    }

    /**
     * A post type whose permalink is its file (beamex resources) gets no
     * markdown link on its own page either.
     */
    public function test_posts_whose_permalink_is_a_file_have_no_markdown(): void
    {
        $post = self::factory()->post->create();
        $this->go_to(get_permalink($post));
        add_filter('post_link', fn () => 'https://example.com/app/uploads/datasheet.pdf');

        $this->assertFalse((new Markdown)->isAvailable());
        $this->assertSame('', (new Markdown)->alternateUrl());
    }

    /**
     * Page mode stores its tags under sage-cachetags' query string for the page,
     * on the markdown URL as it is served.
     */
    public function test_stored_url_takes_only_the_query_from_cachetags(): void
    {
        $this->assertSame('https://example.org/shop/md/?_brand=x', Markdown::storedUrl('https://example.org/shop/', 'https://example.org/shop/?_brand=x'));
        $this->assertSame('https://example.org/shop/md', Markdown::storedUrl('https://example.org/shop', 'https://example.org/shop/'), 'No slash added where the site uses none.');
        $this->assertSame('https://example.org/shop/md?_brand=x', Markdown::storedUrl('https://example.org/shop', 'https://example.org/shop/?_brand=x'));
    }

    public function test_stored_url_falls_back_to_the_path_when_too_long_to_store(): void
    {
        $query = '_q='.str_repeat('a', 170);

        $this->assertSame('https://example.org/shop/md/', Markdown::storedUrl('https://example.org/shop/', 'https://example.org/shop/?'.$query));
    }

    public function test_html_path_reverses_both_forms(): void
    {
        $this->assertSame('/about/', Markdown::htmlPath('/about/md/'));
        $this->assertSame('/', Markdown::htmlPath('/md/'));
        $this->assertSame('/blog/page/2/', Markdown::htmlPath('/blog/page/2/md/'));
        $this->assertSame('/about', Markdown::htmlPath('/about/md'));
        $this->assertSame('/', Markdown::htmlPath('/md'));
        $this->assertNull(Markdown::htmlPath('/about/'));
        $this->assertNull(Markdown::htmlPath('/admd/'));
        $this->assertNull(Markdown::htmlPath('/about/index.html.md'));
    }

    public function test_request_uri_is_rewritten_and_keeps_its_query_string(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/sv/about/md/?utm_source=x';

        $this->assertTrue((new Markdown)->rewriteRequestUri());
        $this->assertSame('/sv/about/?utm_source=x', $_SERVER['REQUEST_URI']);
    }

    public function test_html_requests_are_left_alone(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/about/';

        $this->assertFalse((new Markdown)->rewriteRequestUri());
        $this->assertSame('/about/', $_SERVER['REQUEST_URI']);
    }

    public function test_post_requests_are_left_alone(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/about/md/';

        $this->assertFalse((new Markdown)->rewriteRequestUri());
    }

    /**
     * The markdown of a page that does not exist is a 404, not a redirect
     * to the HTML of a post WordPress guesses from the slug.
     */
    public function test_a_missing_pages_markdown_is_not_redirected_to_a_guessed_post(): void
    {
        self::factory()->post->create(['post_name' => 'search-data-autumn-2026']);
        $url = home_url('/search/');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/search/md/';

        $markdown = new Markdown;
        $markdown->register();
        $this->go_to($url);

        $this->assertNull(redirect_canonical($url, false));
        $this->assertFalse($markdown->isAvailable());
    }

    /**
     * A URL WordPress canonically redirects -- such as a single post of a
     * non-publicly-queryable post type that resolves to the home page --
     * redirects to the target's markdown URL rather than answering 200 with
     * the target's markdown at the requested URL.
     */
    public function test_canonical_redirect_redirects_to_the_targets_markdown_url(): void
    {
        $front = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Home']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $front);

        register_post_type('press_release', [
            'public' => true,
            'publicly_queryable' => false,
            'rewrite' => ['slug' => 'press-release'],
        ]);
        flush_rewrite_rules();

        try {
            self::factory()->post->create([
                'post_type' => 'press_release',
                'post_name' => 'some-post',
            ]);
            $url = home_url('/press-release/some-post/');
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/press-release/some-post/md/';

            $markdown = new Markdown;
            $markdown->register();
            $this->go_to($url);

            $redirect = redirect_canonical($url, false);

            $this->assertSame(home_url('/md/'), $redirect);
            // WordPress' chained-redirect guard calls redirect_canonical()
            // again with the returned target; it must not chain.
            $this->assertNull(redirect_canonical($redirect, false));
        } finally {
            unregister_post_type('press_release');
            flush_rewrite_rules();
        }
    }

    /**
     * A trailing-slash mismatch on the same page must not bounce a markdown
     * request to the HTML URL or trigger a redirect loop.
     */
    public function test_trailing_slash_canonical_redirect_is_cancelled_on_markdown_requests(): void
    {
        self::factory()->post->create(['post_type' => 'page', 'post_name' => 'about']);

        // Trailing-slash site requested without a trailing slash: /about/md.
        $url = home_url('/about');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/about/md';

        $markdown = new Markdown;
        $markdown->register();
        $this->go_to($url);

        $this->assertNull(redirect_canonical($url, false));
        $this->assertTrue($markdown->isAvailable());
    }

    public function test_trailing_slash_is_also_cancelled_on_sites_without_trailing_slashes(): void
    {
        $this->set_permalink_structure('/%postname%');
        self::factory()->post->create(['post_type' => 'page', 'post_name' => 'about']);

        $url = home_url('/about/');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/about/md/';

        $markdown = new Markdown;
        $markdown->register();
        $this->go_to($url);

        $this->assertNull(redirect_canonical($url, false));
        $this->assertTrue($markdown->isAvailable());
    }

    /**
     * A plugin filter registered after gds-llms (e.g. Polylang's static front
     * page redirect) must not bounce a markdown request to the HTML page.
     */
    public function test_later_canonical_redirect_filters_for_the_same_page_are_cancelled(): void
    {
        $front = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Home']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $front);
        $url = home_url('/?x=1');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/md/?x=1';

        $markdown = new Markdown;
        $markdown->register();
        $redirect = fn () => home_url('/');
        add_filter('redirect_canonical', $redirect);
        $this->go_to($url);

        $canonical = redirect_canonical($url, false);
        remove_filter('redirect_canonical', $redirect);

        $this->assertNull($canonical);
        $this->assertTrue($markdown->isAvailable());
    }

    public function test_filter_canonical_redirect_preserves_query_and_skips_non_html_targets(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_name' => 'about']);
        $this->go_to(get_permalink($page));
        $markdown = new Markdown;

        $this->assertSame(
            'https://example.org/md/?utm_source=x',
            $markdown->filterCanonicalRedirect('https://example.org/?utm_source=x', 'https://example.org/press-release/some-post/?utm_source=x'),
        );
        $this->assertSame(
            'https://example.org/new-post/md',
            $markdown->filterCanonicalRedirect('https://example.org/new-post', 'https://example.org/old-post'),
        );
        $this->assertSame(
            'https://example.org/about/md/',
            $markdown->filterCanonicalRedirect('https://example.org/about/', 'http://www.example.org/about/'),
        );
        $this->assertSame(
            'https://example.org/new-post/md/',
            $markdown->filterCanonicalRedirect('https://example.org/new-post/md/', 'https://example.org/old-post/'),
        );
        $this->assertFalse(
            $markdown->filterCanonicalRedirect('https://example.org/about/md/', 'https://example.org/about/md/'),
        );
        $this->assertFalse(
            $markdown->filterCanonicalRedirect('https://example.org/uploads/file.pdf', 'https://example.org/old-post/'),
        );
        $this->assertFalse(
            $markdown->filterCanonicalRedirect(false, 'https://example.org/about/'),
        );
    }

    public function test_alternate_link_is_printed_on_a_page(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_name' => 'about']);
        $this->go_to(get_permalink($page));

        $output = get_echo([new Markdown, 'printAlternateLink']);

        $this->assertStringContainsString('rel="alternate" type="text/markdown"', $output);
        $this->assertStringContainsString('/about/md/', $output);
    }

    protected function goToCategory(): void
    {
        // Taxonomies registered before the permalink structure was set have no pretty URLs.
        create_initial_taxonomies();
        flush_rewrite_rules();
        $category = self::factory()->category->create(['slug' => 'news']);
        self::factory()->post->create(['post_category' => [$category]]);
        $this->go_to(get_category_link($category));
    }

    public function test_content_mode_is_the_default(): void
    {
        $this->assertSame(Markdown::MODE_CONTENT, Markdown::mode());
    }

    /**
     * An archive has no post content of its own, but its listing is built from
     * its query (ListingsTest).
     */
    public function test_archives_have_markdown_in_content_mode(): void
    {
        $this->goToCategory();

        $this->assertStringContainsString('/category/news/md/', get_echo([new Markdown, 'printAlternateLink']));
    }

    /**
     * The whole page is converted, so archives and term pages have a markdown
     * version as much as single posts do.
     */
    public function test_archives_have_markdown_in_page_mode(): void
    {
        $this->goToCategory();
        $mode = fn () => Markdown::MODE_PAGE;

        add_filter('gds/llms/markdown_mode', $mode);
        $link = get_echo([new Markdown, 'printAlternateLink']);
        remove_filter('gds/llms/markdown_mode', $mode);

        $this->assertStringContainsString('/category/news/md/', $link);
    }

    public function test_password_protected_posts_have_no_markdown_in_content_mode(): void
    {
        $post = self::factory()->post->create(['post_password' => 'secret']);
        $this->go_to(get_permalink($post));

        $this->assertFalse((new Markdown)->isAvailable());
    }

    public function test_content_mode_converts_the_post_content_under_its_title(): void
    {
        $post = self::factory()->post->create_and_get([
            'post_title' => 'Pumps &amp; valves',
            'post_content' => '<!-- wp:heading --><h2 class="wp-block-heading">Hello</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Some <a href="/x/">link</a>.</p><!-- /wp:paragraph -->',
        ]);

        $markdown = (new Markdown)->markdown(new ContentSource($post));

        $this->assertStringContainsString("---\n\n# Pumps & valves\n\n## Hello", $markdown);
        $this->assertStringContainsString('url: "'.get_permalink($post).'"', $markdown);
        $this->assertMatchesRegularExpression('/^modified: "\d{4}-\d\d-\d\dT/m', $markdown);
        $this->assertStringContainsString('[link]('.home_url('/x/').')', $markdown);
    }

    public function test_line_breaks_in_post_title_become_spaces_in_frontmatter_and_heading(): void
    {
        // Editors/admins have unfiltered_html so <br> is preserved in post_title.
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $post = self::factory()->post->create_and_get([
            'post_title' => 'Lively Discussion at Our<br>Construction Law Event',
            'post_content' => '<p>Body.</p>',
        ]);
        wp_set_current_user(0);

        $this->assertSame('Lively Discussion at Our<br>Construction Law Event', $post->post_title);

        $markdown = (new Markdown)->markdown(new ContentSource($post));

        $this->assertStringContainsString('title: "Lively Discussion at Our Construction Law Event"', $markdown);
        $this->assertStringContainsString("# Lively Discussion at Our Construction Law Event\n\nBody.", $markdown);
        $this->assertStringNotContainsString('OurConstruction', $markdown);
        $this->assertStringNotContainsString('<br>', $markdown);
    }

    /**
     * A front page's post title is an admin label; without Yoast the site's
     * name stands in for it.
     */
    public function test_the_front_page_is_titled_after_the_site(): void
    {
        $page = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => '_HOME PAGE', 'post_content' => '<p>Welcome</p>']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $page->ID);
        update_option('blogname', 'Acme');

        $markdown = (new Markdown)->markdown(new ContentSource($page));

        $this->assertStringContainsString('title: "Acme"', $markdown);
        $this->assertStringNotContainsString('_HOME PAGE', $markdown);
    }

    /**
     * What a template renders outside the content, added for the markdown only.
     */
    public function test_content_is_filterable_before_conversion(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Pump', 'post_content' => '<p>Body</p>']);
        $filter = fn (string $html, \WP_Post $post) => '<p>Price: <strong>129 €</strong></p>'.$html;

        add_filter('gds/llms/markdown_content', $filter, 10, 2);
        $markdown = (new Markdown)->markdown(new ContentSource($post));
        remove_filter('gds/llms/markdown_content', $filter);

        $this->assertStringContainsString("---\n\n# Pump\n\nPrice: **129 €**\n\nBody", $markdown);
    }

    /**
     * A page identified by its query string has no path to append to -- and
     * must not be given the front page's markdown URL either.
     */
    public function test_query_string_pages_have_no_alternate_link(): void
    {
        $category = self::factory()->category->create();
        self::factory()->post->create(['post_category' => [$category]]);
        $this->go_to(home_url('/?cat='.$category));

        $this->assertTrue(is_category());
        $this->assertSame('', get_echo([new Markdown, 'printAlternateLink']));
    }

    public function test_not_found_pages_have_no_markdown(): void
    {
        $this->go_to(home_url('/no-such-page/'));

        $this->assertFalse((new Markdown)->isAvailable());
        $this->assertSame('', get_echo([new Markdown, 'printAlternateLink']));
    }

    public function test_feeds_have_no_markdown(): void
    {
        self::factory()->post->create();
        $this->go_to(get_feed_link());

        $this->assertFalse((new Markdown)->isAvailable());
    }

    public function test_availability_is_filterable(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page']);
        $this->go_to(get_permalink($page));
        $filter = fn (bool $available, mixed $object) => $available && ! ($object instanceof \WP_Post && $object->ID === $page);

        add_filter('gds/llms/markdown_available', $filter, 10, 2);
        $available = (new Markdown)->isAvailable();
        remove_filter('gds/llms/markdown_available', $filter);

        $this->assertFalse($available);
    }

    /**
     * PageSource marks the response 500 before invoking its handler so even an
     * uncatchable fatal error cannot leave an empty 200 for a page cache, and
     * restores the status once the handler returns normally.
     */
    public function test_page_source_sets_500_before_running_and_restores_status_on_success(): void
    {
        $source = new class extends PageSource
        {
            public int $status = 200;

            /** @var list<int> */
            public array $statusHistory = [];

            protected function statusCode(): int|false
            {
                return $this->status;
            }

            protected function sendStatus(int $code): void
            {
                $this->status = $code;
                $this->statusHistory[] = $code;
            }
        };

        $statusDuringHandler = null;
        ob_start();
        $source->start(function (string $html) use ($source, &$statusDuringHandler): string {
            $statusDuringHandler = $source->status;

            return 'markdown:'.$html;
        });
        echo '<p>Hello</p>';
        ob_end_flush();
        $output = (string) ob_get_clean();

        $this->assertSame('markdown:<p>Hello</p>', $output);
        $this->assertSame(500, $statusDuringHandler);
        $this->assertSame(200, $source->status);
        $this->assertSame([500, 200], $source->statusHistory);
    }

    public function test_page_source_failure_returns_500_with_no_store_and_empty_body(): void
    {
        $source = new class extends PageSource
        {
            public int $status = 200;

            /** @var list<string> */
            public array $headers = [];

            /** @var list<string> */
            public array $logged = [];

            protected function statusCode(): int|false
            {
                return $this->status;
            }

            protected function sendStatus(int $code): void
            {
                $this->status = $code;
            }

            protected function sendHeader(string $header): void
            {
                $this->headers[] = $header;
            }

            protected function logError(\Throwable $error): void
            {
                $this->logged[] = $error->getMessage();
            }
        };

        ob_start();
        $source->start(static function (): string {
            throw new \RuntimeException('conversion failed');
        });
        echo '<p>Raw HTML</p>';
        ob_end_flush();
        $output = (string) ob_get_clean();

        $this->assertSame('', $output);
        $this->assertSame(500, $source->status);
        $this->assertContains('Cache-Control: no-store', $source->headers);
        $this->assertSame(['conversion failed'], $source->logged);
    }

    public function test_page_source_passes_non_2xx_responses_through_untouched(): void
    {
        foreach ([403, 404, 500, 503] as $errorCode) {
            $source = new class($errorCode) extends PageSource
            {
                public function __construct(public int $status) {}

                protected function statusCode(): int|false
                {
                    return $this->status;
                }
            };

            $called = false;
            ob_start();
            $source->start(function (string $html) use (&$called): string {
                $called = true;

                return 'converted';
            });
            echo '<p>Error '.$errorCode.'</p>';
            ob_end_flush();
            $output = (string) ob_get_clean();

            $this->assertFalse($called, "Status {$errorCode} must not be converted to 200 OK markdown.");
            $this->assertSame('<p>Error '.$errorCode.'</p>', $output);
        }
    }

    public function test_rewrite_request_uri_handles_double_slash_and_skips_rest_routes(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-json/gds/v1/md/';
        $this->assertFalse((new Markdown)->rewriteRequestUri());
        $this->assertSame('/wp-json/gds/v1/md/', $_SERVER['REQUEST_URI']);

        $_SERVER['REQUEST_URI'] = '//evil.example/about/md/?x=1';
        $this->assertTrue((new Markdown)->rewriteRequestUri());
        $this->assertSame('//evil.example/about/?x=1', $_SERVER['REQUEST_URI']);
    }

    public function test_archive_pagination_links_strip_query_strings(): void
    {
        create_initial_taxonomies();
        flush_rewrite_rules();
        update_option('posts_per_page', 1);
        $category = self::factory()->category->create(['name' => 'News']);
        self::factory()->post->create_many(2, ['post_category' => [$category]]);

        $_SERVER['REQUEST_URI'] = '/category/news/?utm_source=evil';
        $this->go_to(get_category_link($category).'?utm_source=evil');

        $endpoint = new Markdown;
        $markdown = $endpoint->markdown($endpoint->source());

        $this->assertStringContainsString('/category/news/page/2/md/)', $markdown);
        $this->assertStringNotContainsString('utm_source=evil', $markdown);
    }
}

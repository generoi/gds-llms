<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\CacheControl;
use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Search;
use WP;
use WP_UnitTestCase;

class SearchTest extends WP_UnitTestCase
{
    /** @var array<string, mixed> */
    protected array $get;

    public function set_up(): void
    {
        parent::set_up();

        $this->get = $_GET;
        $this->set_permalink_structure('/%postname%/');
    }

    public function tear_down(): void
    {
        $_GET = $this->get;

        parent::tear_down();
    }

    /**
     * Cloudflare's scanner tells search results from an ordinary page by the
     * content type and either the Accept-Query header or the heading.
     */
    public function test_results_are_markdown_under_a_search_results_heading(): void
    {
        self::factory()->post->create(['post_title' => 'Centrifugal pumps', 'post_excerpt' => '', 'post_content' => '<p>How a pump works.</p>']);

        $response = (new Search)->response('pumps');

        $this->assertSame(200, $response['status']);
        $this->assertSame('text/markdown; charset=utf-8', $response['headers']['Content-Type']);
        $this->assertSame('text/plain, application/json', $response['headers']['Accept-Query']);
        $this->assertSame('noindex', $response['headers']['X-Robots-Tag']);
        $this->assertStringStartsWith("# Search results for: \"pumps\"\n\n", $response['body']);
    }

    /**
     * Each result links its page and its markdown, with the date and
     * description an archive listing gives it.
     */
    public function test_results_link_the_page_and_its_markdown(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Centrifugal pumps', 'post_excerpt' => 'How a pump works.', 'post_date' => '2026-01-02 10:00:00']);
        $url = get_permalink($post);

        $body = (new Search)->response('pumps')['body'];

        $this->assertStringContainsString('- [Centrifugal pumps]('.$url.') ([markdown]('.Markdown::url($url).')) (2026-01-02): How a pump works.', $body);
    }

    /**
     * A description generated from the content would render it for every
     * result of every query the cache has not seen.
     */
    public function test_results_without_a_written_description_have_none_and_render_no_content(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Centrifugal pumps', 'post_excerpt' => '', 'post_content' => '<p>How a pump works.</p>', 'post_date' => '2026-01-02 10:00:00']);
        $rendered = 0;
        add_filter('the_content', function (string $content) use (&$rendered) {
            $rendered++;

            return $content;
        });

        $body = (new Search)->response('pumps')['body'];

        $this->assertStringContainsString('([markdown]('.Markdown::url(get_permalink($post)).')) (2026-01-02)'."\n", $body);
        $this->assertStringNotContainsString('How a pump works', $body);
        $this->assertSame(0, $rendered);
    }

    /**
     * Short, because a page cache purging by URL can only let them expire.
     */
    public function test_results_are_cached_for_five_minutes(): void
    {
        $this->assertSame('public, max-age=0, s-maxage=300', CacheControl::searchValue());

        add_filter('gds/llms/search_cache_control', fn () => 'public, max-age=0, s-maxage=60');
        $this->assertSame('public, max-age=0, s-maxage=60', CacheControl::searchValue());

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertSame('', CacheControl::searchValue());
    }

    public function test_llms_txt_points_agents_to_the_search(): void
    {
        $this->assertStringContainsString('Search every page at `'.home_url('/.well-known/search').'?q=` followed by your query.', (new Document)->build(''));

        add_filter('gds/llms/search_enabled', '__return_false');
        $this->assertStringNotContainsString('.well-known/search', (new Document)->build(''));
    }

    public function test_no_results_say_so(): void
    {
        $response = (new Search)->response('nothing-matches-this');

        $this->assertSame(200, $response['status']);
        $this->assertSame("# Search results for: \"nothing-matches-this\"\n\nNo results.\n", $response['body']);
    }

    public function test_only_public_searchable_published_posts_are_found(): void
    {
        self::factory()->post->create(['post_title' => 'Pumps draft', 'post_status' => 'draft']);
        register_post_type('internal_note', ['public' => true, 'exclude_from_search' => true]);
        self::factory()->post->create(['post_title' => 'Pumps note', 'post_type' => 'internal_note']);
        $page = self::factory()->post->create(['post_title' => 'Pumps page', 'post_type' => 'page']);

        $response = (new Search)->response('pumps');

        $this->assertSame([$page], wp_list_pluck($response['posts'], 'ID'));
        $this->assertNotContains('internal_note', Search::postTypes());
        $this->assertNotContains('attachment', Search::postTypes());
    }

    public function test_the_result_count_is_capped_and_filterable(): void
    {
        self::factory()->post->create_many(12, ['post_title' => 'Pumps']);

        $this->assertCount(Search::PER_PAGE, (new Search)->response('pumps')['posts']);

        add_filter('gds/llms/search_per_page', fn () => 3);
        $this->assertCount(3, (new Search)->response('pumps')['posts']);
    }

    /**
     * A 400 with a usage note, rather than every post on the site.
     */
    public function test_an_empty_query_is_a_bad_request_with_usage(): void
    {
        $response = (new Search)->response('');

        $this->assertSame(400, $response['status']);
        $this->assertSame('text/markdown; charset=utf-8', $response['headers']['Content-Type']);
        $this->assertStringContainsString(home_url('/.well-known/search').'?q={query}', $response['body']);
        $this->assertSame([], $response['posts']);
    }

    public function test_the_query_is_read_cleaned_and_capped(): void
    {
        $_GET['q'] = "  pumps\nand <b>valves</b> ";
        $this->assertSame('pumps and valves', (new Search)->query());

        $_GET['q'] = str_repeat('a', 500);
        $this->assertSame(Search::MAX_QUERY, mb_strlen((new Search)->query()));

        $_GET['q'] = ['pumps'];
        $this->assertSame('', (new Search)->query());

        unset($_GET['q']);
        $this->assertSame('', (new Search)->query());
    }

    /**
     * The query is echoed back: it must not become a link, an image or markup.
     */
    public function test_the_query_is_escaped_in_the_heading(): void
    {
        $body = (new Search)->response('[click](https://evil.example) <img> `x` "q"')['body'];

        $this->assertStringStartsWith('# Search results for: "\[click\](https://evil.example) \<img\> \`x\` \"q\""', $body);
    }

    /**
     * Without Polylang `lang` means nothing; the site has one language.
     */
    public function test_lang_is_ignored_without_polylang(): void
    {
        $_GET['lang'] = 'fi';

        $this->assertSame('', Search::requestedLanguage());
    }

    public function test_only_its_own_path_is_taken_over(): void
    {
        $wp = new WP;

        $wp->request = '.well-known/search';
        $this->assertTrue((new Search)->isRequested($wp));

        foreach (['fi/.well-known/search', '.well-known/search/x', 'search'] as $request) {
            $wp->request = $request;
            $this->assertFalse((new Search)->isRequested($wp), $request);
        }
    }

    public function test_html_pages_advertise_the_endpoint_in_their_head(): void
    {
        $output = get_echo([new Search, 'printMetaTags']);

        $this->assertStringContainsString('<meta name="agent:endpoint" content="'.home_url('/.well-known/search').'?q={query}" />', $output);
        $this->assertStringContainsString('<meta name="agent:method" content="GET" />', $output);
        $this->assertStringContainsString('<meta name="agent:documentation" content="https://developers.cloudflare.com/ai-search/how-to/search-for-agents/" />', $output);
        $this->assertStringContainsString('<meta name="agent:instructions" content="Use this search API', $output);
    }

    public function test_markdown_pages_advertise_the_endpoint_in_an_agent_block(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Pump', 'post_content' => '<p>Body</p>']);

        $markdown = (new Markdown)->markdown(new ContentSource($post));

        $this->assertStringContainsString("agent:\n  instructions: \"Use this search API", $markdown);
        $this->assertStringContainsString("\n  endpoint: \"".home_url('/.well-known/search')."?q={query}\"\n  method: \"GET\"\n  documentation: \"".Search::DOCUMENTATION."\"\n---\n", $markdown);
    }

    public function test_its_own_path_is_answered_last_on_template_redirect(): void
    {
        $wp = new WP;
        $wp->request = '.well-known/search';
        $wp->query_vars = ['pagename' => '.well-known/search'];
        $search = new Search;
        $search->maybeTakeOver($wp);

        $this->assertSame(PHP_INT_MAX, has_action('template_redirect', [$search, 'send']));
        $this->assertSame([], $wp->query_vars, 'Parsed as a missing page it would 404 with no-cache headers.');
    }

    /**
     * On generogrowth.com, before this endpoint, WordPress answered
     * `/.well-known/search?q=seo` with a 301 to `/search-data-autumn-2026/`:
     * a 404, which redirect_canonical() resolves by guessing a post from the
     * path's last segment.
     */
    public function test_a_post_named_like_the_path_is_guessed_without_the_endpoint(): void
    {
        $post = self::factory()->post->create(['post_name' => 'search-data-autumn-2026']);
        add_filter('gds/llms/search_enabled', '__return_false');
        $url = home_url('/.well-known/search?q=seo');

        $this->go_to($url);

        $this->assertTrue(is_404());
        $this->assertSame(get_permalink($post).'?q=seo', redirect_canonical($url, false));
    }

    /**
     * The endpoint answers last on template_redirect, but the request is
     * no 404 by then, and canonical redirect is off for it: nothing guesses.
     */
    public function test_a_post_named_like_the_path_does_not_capture_the_endpoint(): void
    {
        self::factory()->post->create(['post_name' => 'search-data-autumn-2026']);
        $url = home_url('/.well-known/search?q=seo');

        $this->go_to($url);

        $this->assertFalse(is_404());
        $this->assertNull(redirect_canonical($url, false));
    }

    public function test_it_can_be_turned_off(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Pump', 'post_content' => '<p>Body</p>']);
        add_filter('gds/llms/search_enabled', '__return_false');

        $wp = new WP;
        $wp->request = '.well-known/search';
        $search = new Search;
        $search->maybeTakeOver($wp);

        $this->assertFalse(has_action('template_redirect', [$search, 'send']));
        $this->assertSame('', get_echo([new Search, 'printMetaTags']));
        $this->assertStringNotContainsString('agent:', (new Markdown)->markdown(new ContentSource($post)));
    }
}

<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Markdown\Listings;
use WP_UnitTestCase;

class ListingsTest extends WP_UnitTestCase
{
    protected int $category;

    protected Listings $listings;

    public function set_up(): void
    {
        parent::set_up();

        $this->set_permalink_structure('/%postname%/');
        // Categories took their permastruct from the structure they were registered under.
        create_initial_taxonomies();
        flush_rewrite_rules();
        update_option('posts_per_page', 3);
        $this->category = self::factory()->category->create(['name' => 'News']);
        $this->listings = new Listings;
    }

    public function tear_down(): void
    {
        remove_action('pre_get_posts', [$this->listings, 'expandQuery']);
        remove_filter('render_block_data', [$this->listings, 'expandQueryBlock']);

        parent::tear_down();
    }

    /**
     * @return int[]
     */
    protected function posts(int $count): array
    {
        return self::factory()->post->create_many($count, ['post_category' => [$this->category]]);
    }

    /**
     * The content-mode markdown of the page go_to() went to.
     */
    protected function markdown(): string
    {
        $endpoint = new Markdown;

        return $endpoint->markdown($endpoint->source());
    }

    protected function queryLoop(bool $pager): string
    {
        return '<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","inherit":false}} --><div class="wp-block-query">'
            .'<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
            .($pager ? '<!-- wp:query-pagination --><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->' : '')
            .'</div><!-- /wp:query -->';
    }

    public function test_an_archive_that_fits_comes_whole_on_its_first_page(): void
    {
        $this->posts(12);
        $this->listings->register();

        $this->go_to(get_category_link($this->category));

        $this->assertCount(12, $GLOBALS['wp_query']->posts);
        $this->assertSame(1, (int) $GLOBALS['wp_query']->max_num_pages);
    }

    /**
     * Page N of the markdown is page N of the HTML, which advertises it: a
     * longer archive keeps the HTML page size, and so does any page past the
     * first.
     */
    public function test_an_archive_that_does_not_fit_keeps_the_html_pages(): void
    {
        $this->posts(7);
        $this->listings->register();
        $fits = fn () => 5;

        add_filter('gds/llms/markdown_per_page', $fits);
        $this->go_to(get_category_link($this->category));
        $first = $GLOBALS['wp_query'];
        $this->go_to(get_pagenum_link(3));
        $third = $GLOBALS['wp_query'];
        remove_filter('gds/llms/markdown_per_page', $fits);

        $this->assertCount(3, $first->posts);
        $this->assertSame(3, (int) $first->max_num_pages);
        $this->assertCount(1, $third->posts);
    }

    /**
     * A theme that sets the archive's size in pre_get_posts sets it again on
     * the re-run.
     */
    public function test_an_archive_comes_whole_despite_the_theme_setting_its_size(): void
    {
        $this->posts(12);
        $this->listings->register();
        $theme = function (\WP_Query $query) {
            if ($query->is_main_query()) {
                $query->set('posts_per_page', 2);
            }
        };

        add_action('pre_get_posts', $theme, 0);
        $this->go_to(get_category_link($this->category));
        remove_action('pre_get_posts', $theme, 0);

        $this->assertCount(12, $GLOBALS['wp_query']->posts);
    }

    /**
     * Re-running an archive that fits starts from the original query vars, so
     * earlier pre_get_posts callbacks (like WC_Query::pre_get_posts()) never
     * see an associative orderby array or other vars mutated by a later hook
     * on the first pass.
     */
    public function test_rerunning_an_archive_resets_query_vars_mutated_by_pre_get_posts(): void
    {
        foreach (['Charlie', 'Alpha', 'Delta', 'Bravo'] as $title) {
            self::factory()->post->create(['post_title' => $title, 'post_category' => [$this->category]]);
        }
        $this->listings->register();

        $seenOrderby = [];
        $earlyHook = function (\WP_Query $query) use (&$seenOrderby): void {
            if (! $query->is_main_query()) {
                return;
            }
            $orderby = $query->get('orderby');
            $seenOrderby[] = $orderby;
            // Mirrors WC_Query::get_catalog_ordering_args() indexing key 0 when orderby is an array.
            $parts = is_array($orderby) ? $orderby : explode('-', (string) $orderby);
            $this->assertArrayHasKey(0, $parts);
        };
        $theme = static function (\WP_Query $query): void {
            if ($query->is_main_query()) {
                $query->set('orderby', ['title' => 'asc', 'date' => 'desc']);
            }
        };

        add_action('pre_get_posts', $earlyHook, 5);
        add_action('pre_get_posts', $theme, 20);
        try {
            $this->go_to(get_category_link($this->category));
        } finally {
            remove_action('pre_get_posts', $earlyHook, 5);
            remove_action('pre_get_posts', $theme, 20);
        }

        $this->assertSame(['', ''], $seenOrderby);
        $this->assertSame(
            ['Alpha', 'Bravo', 'Charlie', 'Delta'],
            wp_list_pluck($GLOBALS['wp_query']->posts, 'post_title'),
        );
        $this->assertSame(1, (int) $GLOBALS['wp_query']->max_num_pages);
    }

    /**
     * Re-running an archive must not inject extra keys into $query->query
     * during parse_query, which would break core's page_on_front, WooCommerce's
     * front-page shop, and Polylang's home-page checks.
     */
    public function test_rerunning_the_blog_home_adds_no_keys_to_query_during_parse_query(): void
    {
        $this->posts(5);
        $this->listings->register();

        $parseQueries = [];
        $capture = static function (\WP_Query $query) use (&$parseQueries): void {
            if ($query->is_main_query()) {
                $parseQueries[] = $query->query;
            }
        };

        add_action('parse_query', $capture);
        try {
            $this->go_to(home_url('/'));
        } finally {
            remove_action('parse_query', $capture);
        }

        $this->assertCount(2, $parseQueries);
        $this->assertSame($parseQueries[0], $parseQueries[1]);
        $this->assertSame([], $parseQueries[1]);
        $this->assertTrue($GLOBALS['wp_query']->is_home());
        $this->assertCount(5, $GLOBALS['wp_query']->posts);
        $this->assertSame(1, (int) $GLOBALS['wp_query']->max_num_pages);
    }

    public function test_page_two_of_an_archive_that_fits_still_exists(): void
    {
        $this->posts(4);
        $this->listings->register();

        $this->go_to(get_category_link($this->category));
        $this->go_to(get_pagenum_link(2));

        $this->assertCount(1, $GLOBALS['wp_query']->posts);
    }

    public function test_a_paged_query_loop_lists_up_to_a_hundred_per_page(): void
    {
        $this->posts(12);
        $this->listings->register();

        $this->assertSame(12, substr_count(do_blocks($this->queryLoop(true)), 'wp-block-post-title'));
    }

    /**
     * Without a pager a Query Loop is a selection -- "the three latest" --
     * not a listing to complete.
     */
    public function test_a_query_loop_without_a_pager_keeps_its_size(): void
    {
        $this->posts(12);
        $this->listings->register();

        $this->assertSame(3, substr_count(do_blocks($this->queryLoop(false)), 'wp-block-post-title'));
    }

    /**
     * A site sets the size per listing, or keeps one as the HTML page has it;
     * for an archive, the size up to which it comes whole.
     */
    public function test_the_page_size_is_filterable_per_listing(): void
    {
        $this->posts(12);
        $this->listings->register();
        $size = fn (int $perPage, $listing) => is_array($listing) ? 3 : 20;

        add_filter('gds/llms/markdown_per_page', $size, 10, 2);
        $this->go_to(get_category_link($this->category));
        $loop = do_blocks($this->queryLoop(true));
        remove_filter('gds/llms/markdown_per_page', $size);

        $this->assertCount(12, $GLOBALS['wp_query']->posts);
        $this->assertSame(3, substr_count($loop, 'wp-block-post-title'));
    }

    public function test_an_unlimited_listing_stays_unlimited(): void
    {
        $query = new \WP_Query;
        $query->set('posts_per_page', -1);
        $query->is_archive = true;
        $GLOBALS['wp_the_query'] = $query;

        $this->listings->expandQuery($query);

        $this->assertSame(-1, $query->get('posts_per_page'));
    }

    public function test_an_archive_has_markdown_in_content_mode(): void
    {
        $first = self::factory()->post->create(['post_title' => 'Pumps arrive', 'post_excerpt' => 'New hand pumps in stock.', 'post_category' => [$this->category]]);
        $this->posts(1);
        $url = get_category_link($this->category);

        $this->go_to($url);
        $markdown = $this->markdown();

        $this->assertTrue((new Markdown)->isAvailable());
        $this->assertStringContainsString('title: "News"', $markdown);
        $this->assertStringContainsString('# News', $markdown);
        $this->assertStringNotContainsString('Category:', $markdown);
        $this->assertStringContainsString('2 results.', $markdown);
        $this->assertStringContainsString('- [Pumps arrive]('.get_permalink($first).') ('.get_the_date('Y-m-d', $first).'): New hand pumps in stock.', $markdown);
    }

    public function test_a_taxonomy_term_archive_omits_its_taxonomy_prefix(): void
    {
        register_taxonomy('product_cat', 'post', [
            'public' => true,
            'labels' => ['singular_name' => 'Product category'],
        ]);
        flush_rewrite_rules();

        try {
            $term = self::factory()->term->create(['taxonomy' => 'product_cat', 'name' => 'Indoor sensors']);
            $post = self::factory()->post->create(['post_title' => 'Temp sensor']);
            wp_set_object_terms($post, [$term], 'product_cat');

            $this->go_to(get_term_link($term, 'product_cat'));
            $markdown = $this->markdown();

            $this->assertStringContainsString('title: "Indoor sensors"', $markdown);
            $this->assertStringContainsString('# Indoor sensors', $markdown);
            $this->assertStringNotContainsString('Product category:', $markdown);
            $this->assertStringContainsString('Product category:', get_the_archive_title());
        } finally {
            unregister_taxonomy('product_cat');
            flush_rewrite_rules();
        }
    }

    public function test_a_post_type_archive_omits_its_archives_prefix(): void
    {
        register_post_type('machine', [
            'public' => true,
            'has_archive' => true,
            'labels' => ['name' => 'Machines'],
        ]);
        flush_rewrite_rules();

        try {
            self::factory()->post->create(['post_type' => 'machine', 'post_title' => 'Hydraulic pump']);

            $this->go_to(get_post_type_archive_link('machine'));
            $markdown = $this->markdown();

            $this->assertStringContainsString('title: "Machines"', $markdown);
            $this->assertStringContainsString('# Machines', $markdown);
            $this->assertStringNotContainsString('Archives:', $markdown);
        } finally {
            unregister_post_type('machine');
            flush_rewrite_rules();
        }
    }

    public function test_line_breaks_in_post_titles_become_spaces_in_archive_listings(): void
    {
        // Editors/admins have unfiltered_html so <br> is preserved in post_title.
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $post = self::factory()->post->create([
            'post_title' => 'Lively Discussion at Our<br>Construction Law Event',
            'post_category' => [$this->category],
        ]);
        wp_set_current_user(0);

        $this->assertSame('Lively Discussion at Our<br>Construction Law Event', get_post_field('post_title', $post));

        $this->go_to(get_category_link($this->category));
        $markdown = $this->markdown();

        $this->assertStringContainsString('- [Lively Discussion at Our Construction Law Event]('.get_permalink($post).')', $markdown);
        $this->assertStringNotContainsString('<br>', $markdown);
    }

    public function test_listing_items_are_filterable(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Pumps arrive', 'post_date' => '2026-10-01 10:00:00', 'post_category' => [$this->category]]);
        $date = fn (string $item, \WP_Post $post) => $item.' ('.get_the_date('Y-m-d', $post).')';

        $this->go_to(get_category_link($this->category));
        add_filter('gds/llms/markdown_listing_item', $date, 10, 2);
        $markdown = $this->markdown();
        remove_filter('gds/llms/markdown_listing_item', $date);

        $this->assertMatchesRegularExpression('#^- \[Pumps arrive\]\('.preg_quote(get_permalink($post), '#').'\).* \(2026-10-01\)$#m', $markdown);
    }

    public function test_a_long_archive_links_its_pages(): void
    {
        $this->posts(5);
        $url = get_category_link($this->category);

        $this->go_to($url);
        $markdown = $this->markdown();

        $this->assertStringContainsString('5 results, page 1 of 2.', $markdown);
        $this->assertStringContainsString('- [Next Page »]('.Markdown::url(get_pagenum_link(2)).')', $markdown);
    }

    /**
     * A category lists the subcategories that have posts, on its first page.
     */
    public function test_a_category_links_its_subcategories(): void
    {
        $pumps = self::factory()->category->create(['name' => 'Pumps', 'parent' => $this->category]);
        self::factory()->category->create(['name' => 'Empty', 'parent' => $this->category]);
        self::factory()->post->create(['post_category' => [$pumps]]);
        $this->posts(5);

        $this->go_to(get_category_link($this->category));
        $first = $this->markdown();
        $this->go_to(get_pagenum_link(2));
        $second = $this->markdown();

        $this->assertStringContainsString("**Categories**\n\n- [Pumps](".get_category_link($pumps).")\n\n", $first);
        $this->assertStringNotContainsString('Empty', $first);
        $this->assertStringNotContainsString('**Categories**', $second);
    }

    /**
     * The blog's posts page carries its title and introduction.
     */
    public function test_the_blog_is_listed_under_its_posts_page(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Stories', 'post_content' => '<p>What we have done.</p>']);
        update_option('show_on_front', 'page');
        update_option('page_for_posts', $page);
        $this->posts(2);

        $this->go_to(get_permalink($page));

        $this->assertStringContainsString("# Stories\n\nWhat we have done.\n\n2 results.", $this->markdown());
    }

    /**
     * The page in front of a listing is its introduction; a password keeps
     * it out of the markdown as it does the page.
     */
    public function test_a_protected_posts_page_has_no_markdown(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_password' => 'secret', 'post_content' => '<p>Members only.</p>']);
        update_option('show_on_front', 'page');
        update_option('page_for_posts', $page);

        $this->go_to(get_permalink($page));

        $this->assertFalse((new Markdown)->isAvailable());
    }

    /**
     * A page whose template lists posts (sage-archive-pages) says so through
     * the filter; the markdown lists them under the page's content.
     */
    public function test_a_page_that_declares_a_listing_is_listed(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Stories', 'post_content' => '<p>What we have done.</p>']);
        $this->posts(4);
        $this->listsPosts($page);

        $this->go_to(get_permalink($page));

        $this->assertStringContainsString("# Stories\n\nWhat we have done.\n\n4 results.", $this->markdown());
    }

    public function test_a_page_without_a_listing_is_its_content(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_content' => '<p>What we have done.</p>']);
        $this->posts(4);

        $this->go_to(get_permalink($page));

        $this->assertStringNotContainsString('results.', $this->markdown());
    }

    protected function listsPosts(int $page): void
    {
        add_filter('gds/llms/markdown_listing', fn ($args, \WP_Post $post) => $post->ID === $page ? ['post_type' => 'post'] : $args, 10, 2);
    }

    /**
     * Content that already lists the posts -- a FacetWP or Query Loop block --
     * is kept as it is; a second listing would repeat it.
     */
    public function test_a_page_whose_content_lists_its_posts_is_kept(): void
    {
        $post = $this->posts(1)[0];
        $page = self::factory()->post->create(['post_type' => 'page', 'post_content' => '<h3><a href="'.get_permalink($post).'">Our story</a></h3>']);

        $this->listsPosts($page);
        $this->go_to(get_permalink($page));
        $markdown = $this->markdown();

        $this->assertStringContainsString('[Our story]', $markdown);
        $this->assertStringNotContainsString('results.', $markdown);
    }

    public function test_search_results_have_no_markdown(): void
    {
        $this->go_to(home_url('/?s=pumps'));

        $this->assertFalse((new Markdown)->isAvailable());
    }
}

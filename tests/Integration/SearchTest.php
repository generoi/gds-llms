<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\CacheControl;
use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Search\Facet;
use GeneroWP\Llms\Search\Filter;
use GeneroWP\Llms\Search\Provider;
use GeneroWP\Llms\Search\QueryFilter;
use GeneroWP\Llms\Search\Request;
use GeneroWP\Llms\Search\Response;
use GeneroWP\Llms\Search\Result;
use GeneroWP\Llms\Search\WooCommerceProvider;
use GeneroWP\Llms\Search\WordPressProvider;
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
        delete_option('woocommerce_hide_out_of_stock_items');

        parent::tear_down();
    }

    /**
     * Register a minimal WooCommerce-shaped product post type + taxonomies for
     * testing catalog visibility, stock and price filters without Woo loaded.
     */
    protected function registerProductSchema(): void
    {
        if (! post_type_exists('product')) {
            register_post_type('product', ['public' => true, 'exclude_from_search' => false, 'label' => 'Products']);
        }
        if (! taxonomy_exists('product_cat')) {
            register_taxonomy('product_cat', 'product', ['public' => true, 'label' => 'Product categories']);
        }
        if (! taxonomy_exists('product_tag')) {
            register_taxonomy('product_tag', 'product', ['public' => true, 'label' => 'Product tags']);
        }
        if (! taxonomy_exists('product_brand')) {
            register_taxonomy('product_brand', 'product', ['public' => true, 'label' => 'Product brands']);
        }
        if (! taxonomy_exists('product_visibility')) {
            register_taxonomy('product_visibility', 'product', ['public' => false]);
        }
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
        $this->assertNotContains('internal_note', WordPressProvider::postTypes());
        $this->assertNotContains('attachment', WordPressProvider::postTypes());
    }

    public function test_the_result_count_is_capped_paginated_and_filterable(): void
    {
        self::factory()->post->create_many(12, ['post_title' => 'Pumps']);

        $page1 = (new Search)->response('pumps');
        $this->assertCount(Search::PER_PAGE, $page1['posts']);
        $this->assertStringContainsString('12 results, page 1 of 2.', $page1['body']);
        $this->assertStringContainsString('Next page (2 of 2)', $page1['body']);
        $this->assertStringContainsString('page=2', $page1['body']);

        $page2 = (new Search)->response('pumps', '', [], 2);
        $this->assertCount(2, $page2['posts']);
        $this->assertStringContainsString('12 results, page 2 of 2.', $page2['body']);
        $this->assertStringContainsString('Previous page (1 of 2)', $page2['body']);

        add_filter('gds/llms/search_per_page', fn () => 3);
        $this->assertCount(3, (new Search)->response('pumps')['posts']);
    }

    /**
     * A 400 with a usage note naming available parameters when neither q nor filters are given.
     */
    public function test_an_empty_query_without_filters_is_a_bad_request_with_usage(): void
    {
        $response = (new Search)->response('');

        $this->assertSame(400, $response['status']);
        $this->assertSame('text/markdown; charset=utf-8', $response['headers']['Content-Type']);
        $this->assertStringContainsString(home_url('/.well-known/search').'?q={query}', $response['body']);
        $this->assertStringContainsString('## Parameters', $response['body']);
        $this->assertStringContainsString('- `type`:', $response['body']);
        $this->assertSame([], $response['posts']);
    }

    /**
     * Filter-only queries (without `q`) browse matching content directly.
     */
    public function test_filter_only_query_returns_matching_results_without_q(): void
    {
        self::factory()->post->create(['post_type' => 'post', 'post_title' => 'News post']);
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'About us']);

        $response = (new Search)->handle(['type' => 'page']);

        $this->assertSame(200, $response['status']);
        $this->assertStringStartsWith("# Search results\n\n", $response['body']);
        $this->assertStringContainsString('Filters: `type=page`.', $response['body']);
        $this->assertSame([$page], wp_list_pluck($response['posts'], 'ID'));
    }

    public function test_built_in_type_category_date_and_sort_filters(): void
    {
        $cat = self::factory()->category->create(['slug' => 'guides']);
        $older = self::factory()->post->create([
            'post_title' => 'Pump guide old',
            'post_date' => '2025-01-10 10:00:00',
            'post_category' => [$cat],
        ]);
        $newer = self::factory()->post->create([
            'post_title' => 'Pump guide new',
            'post_date' => '2026-06-15 10:00:00',
            'post_category' => [$cat],
        ]);
        self::factory()->post->create(['post_title' => 'Pump page', 'post_type' => 'page', 'post_date' => '2026-06-20 10:00:00']);

        $byCategory = (new Search)->handle(['q' => 'pump', 'category' => 'guides', 'sort' => 'date']);
        $this->assertSame([$newer, $older], wp_list_pluck($byCategory['posts'], 'ID'));

        $byDate = (new Search)->handle(['q' => 'pump', 'after' => '2026-01-01', 'before' => '2026-06-16']);
        $this->assertSame([$newer], wp_list_pluck($byDate['posts'], 'ID'));

        $byType = (new Search)->handle(['q' => 'pump', 'type' => 'page']);
        $this->assertCount(1, $byType['posts']);
        $this->assertSame('page', $byType['posts'][0]->post_type);
    }

    public function test_invalid_filter_sort_or_page_returns_400_with_error_message(): void
    {
        $badType = (new Search)->handle(['q' => 'pumps', 'type' => 'nonexistent']);
        $this->assertSame(400, $badType['status']);
        $this->assertStringContainsString('Invalid value `nonexistent` for `type`', $badType['body']);

        $badSort = (new Search)->handle(['q' => 'pumps', 'sort' => 'random']);
        $this->assertSame(400, $badSort['status']);
        $this->assertStringContainsString('Invalid `sort` value', $badSort['body']);

        $badPage = (new Search)->handle(['q' => 'pumps', 'page' => '0']);
        $this->assertSame(400, $badPage['status']);
        $this->assertStringContainsString('`page` must be a positive integer', $badPage['body']);

        $badDate = (new Search)->handle(['after' => '2026-99-99']);
        $this->assertSame(400, $badDate['status']);
        $this->assertStringContainsString('YYYY-MM-DD', $badDate['body']);
    }

    public function test_woocommerce_visibility_and_hide_out_of_stock_are_respected(): void
    {
        $this->registerProductSchema();
        $visible = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Silverstone Lift']);
        $hiddenFromSearch = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Silverstone Hidden']);
        $outOfStock = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Silverstone HM250']);
        $article = self::factory()->post->create(['post_type' => 'post', 'post_title' => 'Silverstone News']);

        wp_set_object_terms($hiddenFromSearch, ['exclude-from-search'], 'product_visibility');
        wp_set_object_terms($outOfStock, ['outofstock'], 'product_visibility');

        // Without hide-out-of-stock option, only exclude-from-search is hidden.
        $default = (new Search)->handle(['q' => 'Silverstone']);
        $ids = wp_list_pluck($default['posts'], 'ID');
        $this->assertContains($visible, $ids);
        $this->assertContains($outOfStock, $ids);
        $this->assertContains($article, $ids);
        $this->assertNotContains($hiddenFromSearch, $ids);

        // With WooCommerce hide-out-of-stock enabled, outofstock products drop while regular posts stay.
        update_option('woocommerce_hide_out_of_stock_items', 'yes');
        $inStockOnly = (new Search)->handle(['q' => 'Silverstone']);
        $ids = wp_list_pluck($inStockOnly['posts'], 'ID');
        $this->assertContains($visible, $ids);
        $this->assertContains($article, $ids);
        $this->assertNotContains($outOfStock, $ids);
        $this->assertNotContains($hiddenFromSearch, $ids);
    }

    public function test_woocommerce_product_cat_price_stock_and_price_sort_filters(): void
    {
        $this->registerProductSchema();
        $cat = wp_insert_term('Car Lifts', 'product_cat', ['slug' => 'car-lifts']);
        $catId = is_array($cat) ? (int) $cat['term_id'] : 0;

        $cheap = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Lift 2T']);
        update_post_meta($cheap, '_price', '1500');
        update_post_meta($cheap, '_stock_status', 'instock');
        wp_set_object_terms($cheap, [$catId], 'product_cat');

        $expensive = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Lift 7T']);
        update_post_meta($expensive, '_price', '5500');
        update_post_meta($expensive, '_stock_status', 'instock');
        wp_set_object_terms($expensive, [$catId], 'product_cat');

        $oos = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Lift 3T']);
        update_post_meta($oos, '_price', '2500');
        update_post_meta($oos, '_stock_status', 'outofstock');
        wp_set_object_terms($oos, [$catId], 'product_cat');

        self::factory()->post->create(['post_type' => 'post', 'post_title' => 'Lift article']);

        // Filter-only by product_cat + price range + in_stock + price_asc.
        $response = (new Search)->handle([
            'product_cat' => 'car-lifts',
            'min_price' => '1000',
            'max_price' => '6000',
            'in_stock' => 'true',
            'sort' => 'price_asc',
        ]);
        $this->assertSame(200, $response['status']);
        $this->assertSame([$cheap, $expensive], wp_list_pluck($response['posts'], 'ID'));

        $desc = (new Search)->handle([
            'product_cat' => 'car-lifts',
            'in_stock' => 'true',
            'sort' => 'price_desc',
        ]);
        $this->assertSame([$expensive, $cheap], wp_list_pluck($desc['posts'], 'ID'));

        $capped = (new Search)->handle(['q' => 'Lift', 'max_price' => '2000']);
        $this->assertSame([$cheap], wp_list_pluck($capped['posts'], 'ID'));
    }

    public function test_woocommerce_expanded_filters_sorts_and_attributes(): void
    {
        $this->registerProductSchema();
        register_taxonomy('pa_capacity', 'product', ['public' => true, 'label' => 'Capacity']);
        $brand = wp_insert_term('Silverstone', 'product_brand', ['slug' => 'silverstone']);
        $brandId = is_array($brand) ? (int) $brand['term_id'] : 0;
        $cap = wp_insert_term('4T', 'pa_capacity', ['slug' => '4t']);
        $capId = is_array($cap) ? (int) $cap['term_id'] : 0;

        $featuredSale = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Silverstone Pro']);
        update_post_meta($featuredSale, '_sku', 'SS-4000');
        update_post_meta($featuredSale, '_sale_price', '1990');
        update_post_meta($featuredSale, '_wc_average_rating', '4.80');
        update_post_meta($featuredSale, 'total_sales', '50');
        wp_set_object_terms($featuredSale, ['featured'], 'product_visibility');
        wp_set_object_terms($featuredSale, [$brandId], 'product_brand');
        wp_set_object_terms($featuredSale, [$capId], 'pa_capacity');

        $regular = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Basic Lift']);
        update_post_meta($regular, '_sku', 'BL-1000');
        update_post_meta($regular, '_wc_average_rating', '3.50');
        update_post_meta($regular, 'total_sales', '120');

        add_filter('gds/llms/search_woocommerce_attributes', fn () => ['pa_capacity' => 'Capacity']);

        $this->assertSame([$featuredSale], wp_list_pluck((new Search)->handle(['sku' => 'SS-4000'])['posts'], 'ID'));
        $this->assertSame([$featuredSale], wp_list_pluck((new Search)->handle(['on_sale' => 'true'])['posts'], 'ID'));
        $this->assertSame([$featuredSale], wp_list_pluck((new Search)->handle(['featured' => 'true'])['posts'], 'ID'));
        $this->assertSame([$featuredSale], wp_list_pluck((new Search)->handle(['min_rating' => '4.5'])['posts'], 'ID'));
        $this->assertSame([$featuredSale], wp_list_pluck((new Search)->handle(['product_brand' => 'silverstone', 'pa_capacity' => '4t'])['posts'], 'ID'));

        $byPopularity = (new Search)->handle(['type' => 'product', 'sort' => 'popularity']);
        $this->assertSame([$regular, $featuredSale], wp_list_pluck($byPopularity['posts'], 'ID'));

        $byRating = (new Search)->handle(['type' => 'product', 'sort' => 'rating']);
        $this->assertSame([$featuredSale, $regular], wp_list_pluck($byRating['posts'], 'ID'));
    }

    public function test_woocommerce_provider_is_product_only_and_matches_exact_skus_respecting_stock(): void
    {
        $this->registerProductSchema();
        self::factory()->post->create(['post_type' => 'post', 'post_title' => 'HM250 blog article']);
        $product = self::factory()->post->create(['post_type' => 'product', 'post_title' => 'Silverstone Hydraulic Lift']);
        update_post_meta($product, '_sku', 'HM250');

        $provider = new WooCommerceProvider(useRelevanssi: false);
        $filterNames = array_map(fn ($f) => $f->name(), $provider->filters());
        $this->assertNotContains('type', $filterNames);
        $this->assertNotContains('category', $filterNames);
        $this->assertContains('product_cat', $filterNames);
        $this->assertContains('sku', $filterNames);

        // Exact SKU query finds the product even though "HM250" is not in the title.
        $found = (new Search)->handle(['q' => 'HM250'], $provider);
        $this->assertSame([$product], wp_list_pluck($found['posts'], 'ID'));

        // Out-of-stock SKU is excluded when WooCommerce hides out-of-stock items.
        wp_set_object_terms($product, ['outofstock'], 'product_visibility');
        update_option('woocommerce_hide_out_of_stock_items', 'yes');
        $hidden = (new Search)->handle(['q' => 'HM250'], $provider);
        $this->assertSame([], $hidden['posts']);
    }

    public function test_natural_language_facets_and_query_filter_contract_are_hookable_on_any_provider(): void
    {
        $post = self::factory()->post->create(['post_title' => 'Nordic Pump']);
        update_post_meta($post, 'region', 'nordic');

        // Any site can enable natural-language instructions on WordPressProvider without subclassing.
        add_filter('gds/llms/search_supports_natural_language', '__return_true');
        $this->assertStringContainsString('natural-language queries', Search::advertisement()['instructions']);

        // Any site can inject refinement facets on WordPressProvider (not only FacetWP).
        add_filter('gds/llms/search_facets', fn (array $facets) => [
            ...$facets,
            new Facet('type', 'Content type', [['value' => 'post', 'label' => 'Posts', 'count' => 1]]),
        ]);

        // Custom QueryFilter implementation works identically to Filter::* factories.
        add_filter('gds/llms/search_filters', function (array $filters): array {
            $filters[] = new class implements QueryFilter
            {
                public function name(): string
                {
                    return 'region';
                }

                public function label(): string
                {
                    return 'Region';
                }

                public function parse(mixed $raw): mixed
                {
                    return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
                }

                public function formatValue(mixed $value): string
                {
                    return (string) $value;
                }

                public function describe(): string
                {
                    return '- `region`: Filter by region';
                }

                public function applyToQuery(array $args, mixed $value, Request $request): array
                {
                    $args['meta_query'] = [['key' => 'region', 'value' => $value]];

                    return $args;
                }
            };

            return $filters;
        });

        $response = (new Search)->handle(['q' => 'Pump', 'region' => 'nordic']);
        $this->assertSame([$post], wp_list_pluck($response['posts'], 'ID'));
        $this->assertStringContainsString('## Refine search', $response['body']);
        $this->assertStringContainsString('**Content type:** [Posts (1)]', $response['body']);
    }

    public function test_custom_search_provider_and_natural_language_advertisement(): void
    {
        $provider = new class implements Provider
        {
            public function search(Request $request): Response
            {
                return new Response(
                    results: [
                        new Result(
                            title: 'External Manual',
                            url: 'https://example.com/manual/',
                            markdownUrl: 'https://example.com/manual/md/',
                            snippet: 'Matched chunk from vector index.',
                            meta: [
                                'price' => '99,00 €',
                                'availability' => 'in stock',
                                'sku' => 'SKU: MAN-1',
                            ],
                        ),
                    ],
                    total: 1,
                    page: 1,
                    pages: 1,
                    facets: [
                        new Facet('topic', 'Topic', [
                            ['value' => 'hydraulics', 'label' => 'Hydraulics', 'count' => 4],
                        ]),
                    ],
                );
            }

            public function filters(): array
            {
                return [Filter::enum('topic', 'Topic', ['hydraulics', 'pneumatics'])];
            }

            public function sorts(): array
            {
                return ['relevance'];
            }

            public function supportsNaturalLanguage(): bool
            {
                return true;
            }
        };

        // Core WordPress provider honestly omits "natural-language queries".
        $defaultAd = Search::advertisement();
        $this->assertStringContainsString('keywords or filters', $defaultAd['instructions']);
        $this->assertStringNotContainsString('natural-language', $defaultAd['instructions']);

        add_filter('gds/llms/search_provider', fn () => $provider);

        $customAd = Search::advertisement();
        $this->assertStringContainsString('natural-language queries', $customAd['instructions']);
        $this->assertStringContainsString('Filters: topic.', $customAd['instructions']);

        $response = (new Search)->handle(['q' => 'how to service a hydraulic lift']);
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('[External Manual](https://example.com/manual/) ([markdown](https://example.com/manual/md/)) — 99,00 € · in stock · SKU: MAN-1: Matched chunk from vector index.', $response['body']);
        $this->assertStringContainsString('## Refine search', $response['body']);
        $this->assertStringContainsString('**Topic:** [Hydraulics (4)]', $response['body']);
        $this->assertStringContainsString('topic=hydraulics', $response['body']);
    }

    public function test_sites_can_filter_post_types_custom_filters_and_query_args(): void
    {
        $a = self::factory()->post->create(['post_title' => 'Pump A']);
        $b = self::factory()->post->create(['post_title' => 'Pump B']);
        update_post_meta($a, 'series', 'pro');
        update_post_meta($b, 'series', 'lite');

        add_filter('gds/llms/search_post_types', fn () => ['post']);
        add_filter('gds/llms/search_filters', function (array $filters): array {
            $filters[] = Filter::meta('series', 'series', 'Series');

            return $filters;
        });

        $response = (new Search)->handle(['q' => 'Pump', 'series' => 'pro']);
        $this->assertSame([$a], wp_list_pluck($response['posts'], 'ID'));

        add_filter('gds/llms/search_query_args', function (array $args) use ($a): array {
            $args['post__not_in'] = [$a];

            return $args;
        });

        $excluded = (new Search)->handle(['q' => 'Pump']);
        $this->assertSame([$b], wp_list_pluck($excluded['posts'], 'ID'));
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
        $body = (new Search)->response('[click](https://evil.example) <img> a < b > c `x` "q"')['body'];

        $this->assertStringStartsWith('# Search results for: "\[click\](https://evil.example) a \< b \> c \`x\` \"q\""', $body);
        $this->assertSame('\<img\>', Search::escape('<img>'));
    }

    /**
     * Without Polylang `lang` is not registered as a filter and is ignored.
     */
    public function test_lang_is_ignored_without_polylang(): void
    {
        $filterNames = array_map(fn ($f) => $f->name(), Search::provider()->filters());
        $this->assertNotContains('lang', $filterNames);

        $onlyLang = (new Search)->handle(['lang' => 'fi']);
        $this->assertSame(400, $onlyLang['status']);

        $post = self::factory()->post->create(['post_title' => 'Pumps']);
        $withQuery = (new Search)->handle(['q' => 'pumps', 'lang' => 'fi']);
        $this->assertSame(200, $withQuery['status']);
        $this->assertSame([$post], wp_list_pluck($withQuery['posts'], 'ID'));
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

    public function test_its_own_path_is_answered_last_on_template_redirect_without_running_main_query(): void
    {
        $wp = new WP;
        $wp->request = '.well-known/search';
        $wp->query_vars = ['pagename' => '.well-known/search'];
        $search = new Search;
        $search->maybeTakeOver($wp);

        $this->assertSame(PHP_INT_MAX, has_action('template_redirect', [$search, 'send']));
        $this->assertSame([], $wp->query_vars, 'Parsed as a missing page it would 404 with no-cache headers.');
        $this->assertNotFalse(has_filter('posts_pre_query', [$search, 'shortCircuitMainQuery']));
        $this->assertNotFalse(has_filter('pre_handle_404', '__return_true'));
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
     * The endpoint answers last on template_redirect, even with a static front
     * page configured, without becoming a 404 or triggering a redirect guess.
     */
    public function test_a_post_named_like_the_path_does_not_capture_the_endpoint(): void
    {
        $front = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Home']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $front);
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

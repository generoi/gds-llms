<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Integrations\FacetWP;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Markdown\Listings;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Search\FacetWPProvider;
use GeneroWP\Llms\Search\Filter;
use GeneroWP\Llms\Search\RouterProvider;
use GeneroWP\Llms\Search\WordPressProvider;
use WP_Query;
use WP_UnitTestCase;

/**
 * Against a fake FWP() (tests/stubs/facetwp.php) returning what FacetWP 4.5's
 * render() returns for generogrowth's references page.
 */
class FacetWPTest extends WP_UnitTestCase
{
    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        require_once dirname(__DIR__).'/stubs/facetwp.php';
    }

    public function set_up(): void
    {
        parent::set_up();

        FWP()->display->active_facets = ['industries' => 'industries', 'pagination' => 'pagination'];
        FWP()->request->url_vars = [];
        FWP()->helper->facets = ['industries' => ['type' => 'dropdown'], 'pagination' => ['type' => 'pager']];
        FWP()->facet->output = [
            'facets' => [
                'industries' => '<select class="facetwp-dropdown"><option value="">All industries</option><option value="food-beverage">Food &amp; Beverage (20)</option><option value="health">Health (6)</option></select>',
                'pagination' => '<div class="facetwp-pager"><a class="facetwp-page first active" data-page="1">1</a><a class="facetwp-page last" data-page="3">3</a></div>',
            ],
            'settings' => [
                'labels' => ['industries' => 'Industries', 'pagination' => 'pagination'],
                'pager' => ['page' => 1, 'total_rows' => 24, 'total_pages' => 3],
            ],
        ];
    }

    public function tear_down(): void
    {
        // Other tests render content with FWP() defined; an empty page has no facets to fill.
        FWP()->display->active_facets = [];
        FWP()->display->json = [];
        FWP()->facet->query = null;
        FWP()->facet->lastParams = null;
        FacetWP::reset();

        parent::tear_down();
    }

    protected function page(): string
    {
        return '<ul class="filters"><li><div class="facetwp-facet facetwp-facet-industries facetwp-type-dropdown" data-name="industries" data-type="dropdown"></div></li></ul>'
            .'<div class="grid facetwp-template"><h3>A case</h3></div>'
            .'<div class="facetwp-facet facetwp-facet-pagination facetwp-type-pager" data-name="pagination" data-type="pager"></div>';
    }

    public function test_a_facet_becomes_links_to_the_filtered_listing(): void
    {
        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertStringContainsString('<strong>Industries</strong>', $html);
        $this->assertStringContainsString('<a href="https://example.com/references/?_industries=food-beverage">Food &amp; Beverage (20)</a>', $html);
        $this->assertStringContainsString('<a href="https://example.com/references/?_industries=health">Health (6)</a>', $html);
        $this->assertStringNotContainsString('All industries', $html);
    }

    /**
     * FacetWP's pager shows a window of pages; the listing has all of them.
     */
    public function test_the_pager_links_every_page(): void
    {
        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertStringContainsString('<strong>Pages</strong>', $html);
        $this->assertStringContainsString('<a href="https://example.com/references/">1</a>', $html);
        $this->assertStringContainsString('<a href="https://example.com/references/?_paged=2">2</a>', $html);
        $this->assertStringContainsString('<a href="https://example.com/references/?_paged=3">3</a>', $html);
    }

    /**
     * One page of a listing cannot say how long the listing is; FacetWP knows.
     */
    public function test_the_result_count_heads_the_listing(): void
    {
        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertStringContainsString('<p>24 results, page 1 of 3.</p><div class="grid facetwp-template">', $html);
    }

    public function test_links_keep_the_filters_already_applied(): void
    {
        FWP()->request->url_vars = ['industries' => ['health'], 'paged' => 2];

        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertStringContainsString('href="https://example.com/references/?_paged=3&#038;_industries=health"', $html);
        // Choosing another value starts its listing from the first page.
        $this->assertStringContainsString('href="https://example.com/references/?_industries=food-beverage"', $html);
    }

    /**
     * A listing short enough for one markdown page has no pager to follow.
     */
    public function test_a_single_page_has_no_pager(): void
    {
        FWP()->facet->output['settings']['pager'] = ['page' => 1, 'total_rows' => 24, 'total_pages' => 1];

        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertStringContainsString('<p>24 results.</p>', $html);
        $this->assertStringNotContainsString('Pages', $html);
    }

    public function test_markdown_lists_up_to_a_hundred_results_per_page(): void
    {
        $listing = new WP_Query;
        $listing->set('facetwp', true);
        $listing->set('posts_per_page', 8);
        $long = new WP_Query;
        $long->set('facetwp', true);
        $long->set('posts_per_page', 200);
        $other = new WP_Query;
        $other->set('posts_per_page', 8);

        foreach ([$listing, $long, $other] as $query) {
            (new Listings)->expandQuery($query);
        }

        $this->assertSame(Listings::PER_PAGE, $listing->get('posts_per_page'));
        $this->assertSame(200, $long->get('posts_per_page'));
        $this->assertSame(8, $other->get('posts_per_page'), 'Only the listing FacetWP filters.');
    }

    /**
     * A hierarchical checkbox facet's children are nested under their parent,
     * without the `[+]` toggle that opens them.
     */
    public function test_a_hierarchical_facet_keeps_its_nesting(): void
    {
        FWP()->helper->facets['industries'] = ['type' => 'checkboxes'];
        FWP()->facet->output['facets']['industries'] = '<div class="facetwp-checkbox" data-value="food"><span class="facetwp-display-value">Food</span><span class="facetwp-counter">(20)</span><span class="facetwp-expand">[+]</span></div>'
            .'<div class="facetwp-depth"><div class="facetwp-checkbox" data-value="dairy"><span class="facetwp-display-value">Dairy</span><span class="facetwp-counter">(5)</span></div></div>'
            .'<div class="facetwp-checkbox" data-value="health"><span class="facetwp-display-value">Health</span><span class="facetwp-counter">(6)</span></div>';

        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertStringContainsString(
            '<ul><li><a href="https://example.com/references/?_industries=food">Food (20)</a>'
            .'<ul><li><a href="https://example.com/references/?_industries=dairy">Dairy (5)</a></li></ul></li>'
            .'<li><a href="https://example.com/references/?_industries=health">Health (6)</a></li></ul>',
            $html,
        );
    }

    public function test_a_page_without_facets_is_untouched(): void
    {
        FWP()->display->active_facets = [];

        $this->assertSame($this->page(), FacetWP::fill($this->page(), 'https://example.com/references/'));
    }

    public function test_preloaded_facets_are_reused_without_rendering_again(): void
    {
        FWP()->display->json['preload_data'] = FWP()->facet->output;

        FacetWP::capture();
        $this->assertNull(FWP()->facet->lastParams, 'capture() skips rendering when FacetWP already preloaded.');

        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertNull(FWP()->facet->lastParams, 'fill() reused FacetWP preload_data without calling render().');
        $this->assertStringContainsString('<strong>Industries</strong>', $html);
        $this->assertStringContainsString('<p>24 results, page 1 of 3.</p>', $html);
    }

    public function test_captured_facets_fill_without_rendering_again_in_the_buffer_handler(): void
    {
        FacetWP::capture();
        $capturedParams = FWP()->facet->lastParams;
        FWP()->facet->lastParams = null;

        $html = FacetWP::fill($this->page(), 'https://example.com/references/');

        $this->assertNotNull($capturedParams);
        $this->assertNull(FWP()->facet->lastParams, 'fill() reused the output captured on wp_footer.');
        $this->assertStringContainsString('<strong>Industries</strong>', $html);
        $this->assertStringContainsString('<p>24 results, page 1 of 3.</p>', $html);
    }

    /**
     * In page mode, FacetWP facets are rendered on wp_footer while nested
     * ob_start() is still allowed, so a site's facetwp_facet_html filter
     * (e.g. a Sage Blade view) does not hit PHP's display-handler fatal error.
     */
    public function test_page_mode_fills_facets_when_a_facet_filter_uses_output_buffering(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_name' => 'references', 'post_title' => 'References']);
        $this->go_to(get_permalink($page));

        $mode = fn () => Markdown::MODE_PAGE;
        $bufferingFilter = static function (string $output): string {
            ob_start();
            echo $output;

            return (string) ob_get_clean();
        };

        add_filter('gds/llms/markdown_mode', $mode);
        add_filter('facetwp_facet_html', $bufferingFilter);

        $endpoint = new class extends Markdown
        {
            protected function sendHeaders(string $markdown, string $canonical): void {}
        };

        // WordPress core still hooks deprecated the_block_template_skip_link on
        // wp_footer, which makes WP_UnitTestCase fail on the deprecation notice.
        $skipLinkPriority = has_action('wp_footer', 'the_block_template_skip_link');
        if (is_int($skipLinkPriority)) {
            remove_action('wp_footer', 'the_block_template_skip_link', $skipLinkPriority);
        }

        try {
            ob_start();
            $endpoint->start();
            echo '<html lang="en"><head><title>References</title></head><body><main>'.$this->page().'</main></body></html>';
            do_action('wp_footer');
            ob_end_flush();
            $markdown = (string) ob_get_clean();
        } finally {
            if (is_int($skipLinkPriority)) {
                add_action('wp_footer', 'the_block_template_skip_link', $skipLinkPriority);
            }
            remove_filter('gds/llms/markdown_mode', $mode);
            remove_filter('facetwp_facet_html', $bufferingFilter);
        }

        $this->assertStringContainsString('# References', $markdown);
        $this->assertStringContainsString('**Industries**', $markdown);
        $this->assertStringContainsString('[Food & Beverage (20)]('.home_url('/references/?_industries=food-beverage').')', $markdown);
        $this->assertStringContainsString('[Health (6)]('.home_url('/references/?_industries=health').')', $markdown);
        $this->assertStringContainsString('**Pages**', $markdown);
        $this->assertStringContainsString('24 results, page 1 of 3.', $markdown);
    }

    public function test_facetwp_search_provider_derives_filters_and_renders_refinement_facets(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $post = self::factory()->post->create_and_get(['post_title' => 'Health Case', 'post_excerpt' => 'Case summary.']);

        FWP()->helper->facets = [
            'search' => ['type' => 'search', 'label' => 'Search'],
            'industries' => ['type' => 'dropdown', 'label' => 'Industries'],
            'price' => ['type' => 'slider', 'label' => 'Price'],
        ];

        $query = new WP_Query;
        $query->posts = [$post];
        $query->found_posts = 6;
        FWP()->facet->query = $query;
        FWP()->facet->output = [
            'facets' => [
                'industries' => '<select class="facetwp-dropdown"><option value="">All</option><option value="health">Health (6)</option><option value="food">Food (2)</option></select>',
            ],
            'settings' => [
                'labels' => ['industries' => 'Industries'],
                'pager' => ['page' => 1, 'total_rows' => 6, 'total_pages' => 1],
            ],
        ];

        $provider = FacetWPProvider::make(
            facets: ['industries', 'price'],
            searchFacet: 'search',
            queryArgs: ['post_type' => 'post'],
            paramMap: ['industry' => 'industries'],
        );

        $filterNames = array_map(fn ($f) => $f->name, $provider->filters());
        $this->assertSame(['industry', 'price'], $filterNames);

        $response = (new Search)->handle(['q' => 'case', 'industry' => 'health', 'price' => '100,500'], $provider);

        $this->assertSame(200, $response['status']);
        $facetsByName = [];
        foreach (FWP()->facet->lastParams['facets'] as $entry) {
            $facetsByName[$entry['facet_name']] = $entry['selected_values'];
        }
        $this->assertSame('case', $facetsByName['search']);
        $this->assertSame(['health'], $facetsByName['industries']);
        $this->assertSame(['100', '500'], $facetsByName['price']);
        $this->assertStringContainsString('[Health Case]('.get_permalink($post).')', $response['body']);
        $this->assertStringContainsString('## Refine search', $response['body']);
        $this->assertStringContainsString('**Industries:**', $response['body']);
        $this->assertStringContainsString('[Health (6)](', $response['body']);
        $this->assertStringContainsString('industry=food', $response['body']);
    }

    public function test_facetwp_search_provider_derives_taxonomy_filters_and_post_type_scope_for_router(): void
    {
        $this->set_permalink_structure('/%postname%/');
        register_post_type('case', ['public' => true, 'label' => 'Cases']);
        register_taxonomy('industry', ['case'], ['public' => true, 'label' => 'Industries']);

        try {
            $term = wp_insert_term('Automotive', 'industry', ['slug' => 'automotive']);
            $termId = is_array($term) ? (int) $term['term_id'] : 0;
            $case = self::factory()->post->create_and_get(['post_type' => 'case', 'post_title' => 'Auto Case']);
            wp_set_object_terms($case->ID, [$termId], 'industry');

            FWP()->helper->facets = [
                'industries' => ['type' => 'dropdown', 'label' => 'Industries', 'source' => 'tax/industry'],
                'price' => ['type' => 'slider', 'label' => 'Price', 'source' => 'cf/_price'],
            ];

            $query = new WP_Query;
            $query->posts = [$case];
            $query->found_posts = 1;
            FWP()->facet->query = $query;
            FWP()->facet->output = [
                'facets' => [
                    'industries' => '<select class="facetwp-dropdown"><option value="automotive">Automotive (1)</option></select>',
                ],
                'settings' => [
                    'labels' => ['industries' => 'Industries'],
                    'pager' => ['page' => 1, 'total_rows' => 1, 'total_pages' => 1],
                ],
            ];

            $facetProvider = FacetWPProvider::make(
                facets: ['industries', 'price'],
                queryArgs: ['post_type' => 'case'],
                paramMap: ['industry' => 'industries'],
            );

            $filters = $facetProvider->filters();
            $this->assertCount(2, $filters);
            $this->assertInstanceOf(Filter::class, $filters[0]);
            $this->assertSame(Filter::TYPE_TAXONOMY, $filters[0]->type);
            $this->assertSame('industry', $filters[0]->taxonomy);
            $this->assertSame(['case'], $filters[0]->postTypes());
            $this->assertSame(['case'], $filters[1]->postTypes());

            $router = new RouterProvider(
                default: new WordPressProvider,
                byType: ['case' => $facetProvider],
            );

            // Empty query usage doc shows real taxonomy term hints and `case` scope without duplicating filters.
            $usage = (new Search)->handle([], $router);
            $this->assertSame(400, $usage['status']);
            $this->assertStringContainsString('`industry`:', $usage['body']);
            $this->assertStringContainsString('e.g. `automotive`', $usage['body']);
            $this->assertStringContainsString('— `case`', $usage['body']);

            // Querying by `industry` alone infers `case` and routes to FacetWPProvider.
            $response = (new Search)->handle(['industry' => 'automotive'], $router);
            $this->assertSame(200, $response['status']);
            $this->assertNotNull(FWP()->facet->lastParams);
            $this->assertStringContainsString('[Auto Case]('.get_permalink($case).')', $response['body']);
            $this->assertStringContainsString('## Refine search', $response['body']);
        } finally {
            unregister_taxonomy('industry');
            unregister_post_type('case');
        }
    }

    public function test_facetwp_search_provider_preserves_lang_over_facetwp_i18n_preloader(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Svenskt recept']);
        FWP()->helper->facets = [
            'industries' => ['type' => 'dropdown', 'label' => 'Industries'],
        ];
        $query = new WP_Query;
        $query->posts = [$post];
        $query->found_posts = 1;
        FWP()->facet->query = $query;
        FWP()->facet->output = [
            'facets' => [],
            'settings' => [
                'labels' => [],
                'pager' => ['page' => 1, 'total_rows' => 1, 'total_pages' => 1],
            ],
        ];

        // Simulate FWP_i18n_Polylang::support_preloader() forcing default language 'fi' on priority 10.
        $preloader = static function (array $params): array {
            if (! empty($params['is_preload'])) {
                $params['http_params']['lang'] = 'fi';
            }

            return $params;
        };
        $langFilter = static function (array $filters): array {
            $filters[] = Filter::enum(name: 'lang', label: 'Language', values: ['fi', 'sv', 'en']);

            return $filters;
        };

        add_filter('facetwp_render_params', $preloader, 10);
        add_filter('gds/llms/search_filters', $langFilter, 10);

        try {
            $provider = FacetWPProvider::make(facets: ['industries'], queryArgs: ['post_type' => 'post']);

            // Explicit &lang=sv overrides the preloader's default 'fi'.
            (new Search)->handle(['q' => 'recept', 'lang' => 'sv'], $provider);
            $this->assertSame('sv', FWP()->facet->lastParams['http_params']['lang'] ?? null);

            // Omitting lang removes http_params['lang'] so all-language search is not restricted to 'fi'.
            (new Search)->handle(['q' => 'recept'], $provider);
            $this->assertArrayNotHasKey('lang', FWP()->facet->lastParams['http_params']);
        } finally {
            remove_filter('facetwp_render_params', $preloader, 10);
            remove_filter('gds/llms/search_filters', $langFilter, 10);
        }
    }

    public function test_parse_facet_choices_keeps_zero_value_and_skips_disabled_and_zero_count(): void
    {
        $html = '<select class="facetwp-dropdown">'
            .'<option value="">All</option>'
            .'<option value="0">Zero (3)</option>'
            .'<option value="empty" disabled>Empty (0)</option>'
            .'<option value="ghost">Ghost (0)</option>'
            .'</select>';

        $choices = FacetWP::parseFacetChoices($html);

        $this->assertCount(1, $choices);
        $this->assertSame('0', $choices[0]['value']);
        $this->assertSame('Zero', $choices[0]['label']);
        $this->assertSame(3, $choices[0]['count']);
    }

    public function test_pager_is_windowed_on_large_catalogs_and_avoids_double_question_mark(): void
    {
        FWP()->facet->output['settings']['pager'] = ['page' => 50, 'total_rows' => 10000, 'total_pages' => 100];

        $html = FacetWP::fill($this->page(), 'https://example.com/references/?lang=fi');

        $this->assertStringContainsString('href="https://example.com/references/?lang=fi&#038;_paged=50"', $html);
        $this->assertStringNotContainsString('??', $html);
        $this->assertStringContainsString('href="https://example.com/references/?lang=fi&#038;_paged=100">100</a>', $html);
        $this->assertLessThanOrEqual(FacetWP::MAX_PAGER_LINKS, substr_count($html, '_paged='));
    }

    public function test_facetwp_provider_restores_facet_state_and_subtracts_hidden_posts_from_total(): void
    {
        $visible = self::factory()->post->create_and_get(['post_title' => 'Visible']);
        $hidden = self::factory()->post->create_and_get(['post_title' => 'Hidden']);

        $query = new WP_Query;
        $query->posts = [$visible, $hidden];
        $query->found_posts = 2;
        FWP()->facet->query = $query;
        FWP()->facet->facets = ['original'];
        FWP()->facet->output = [
            'facets' => [],
            'settings' => [
                'labels' => [],
                'pager' => ['page' => 1, 'total_rows' => 2, 'total_pages' => 1],
            ],
        ];

        $hideFilter = static fn (bool $v, \WP_Post $p): bool => $v && $p->ID !== $hidden->ID;
        add_filter('gds/llms/search_post_visible', $hideFilter, 10, 2);

        try {
            $provider = FacetWPProvider::make(facets: [], queryArgs: ['post_type' => 'post']);
            $response = (new Search)->handle(['q' => 'test'], $provider);

            $this->assertSame([$visible->ID], wp_list_pluck($response['posts'], 'ID'));
            $this->assertSame(1, $response['response']->total);
            $this->assertSame(['original'], FWP()->facet->facets);
        } finally {
            remove_filter('gds/llms/search_post_visible', $hideFilter, 10);
            FWP()->facet->facets = null;
        }
    }
}

<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Integrations\FacetWP;

class FacetWPPluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            function_exists('FWP') && class_exists('FacetWP_Indexer'),
            'FacetWP',
            commercial: true,
        );

        $this->set_permalink_structure('/%postname%/');
        FacetWP::reset();
    }

    public function tear_down(): void
    {
        FacetWP::reset();
        parent::tear_down();
    }

    public function test_real_facetwp_indexes_captures_and_fills_facets_with_buffering_filter(): void
    {
        $this->assertTrue(FacetWP::isActive());

        $catHealth = self::factory()->category->create(['name' => 'Health', 'slug' => 'health']);
        $catFood = self::factory()->category->create(['name' => 'Food', 'slug' => 'food']);

        $p1 = self::factory()->post->create(['post_title' => 'Clinic Study', 'post_category' => [$catHealth]]);
        $p2 = self::factory()->post->create(['post_title' => 'Bakery Study', 'post_category' => [$catFood]]);

        $facetsFilter = static fn (array $facets): array => array_merge($facets, [[
            'name' => 'topics',
            'label' => 'Topics',
            'type' => 'checkboxes',
            'source' => 'tax/category',
            'orderby' => 'display_value',
            'count' => 10,
        ]]);
        add_filter('facetwp_facets', $facetsFilter);

        // Reload FacetWP settings so the filtered facet is registered, then index our posts.
        FWP()->helper->settings = FWP()->helper->load_settings();
        FWP()->indexer->index($p1);
        FWP()->indexer->index($p2);

        $bufferingFilter = static function (string $output): string {
            ob_start();
            echo $output;

            return (string) ob_get_clean();
        };
        add_filter('facetwp_facet_html', $bufferingFilter);

        try {
            $page = self::factory()->post->create(['post_type' => 'page', 'post_name' => 'cases', 'post_title' => 'Cases']);
            $this->go_to(get_permalink($page));

            FWP()->display->active_facets = ['topics' => 'topics'];
            FWP()->display->active_extras = [];
            FWP()->display->json = [];
            FWP()->facet->query_args = [
                'post_type' => 'post',
                'post_status' => 'publish',
                'posts_per_page' => 10,
            ];

            FacetWP::capture();
            $html = '<div class="facetwp-facet facetwp-facet-topics facetwp-type-checkboxes" data-name="topics" data-type="checkboxes"></div>';
            $filled = FacetWP::fill($html, home_url('/cases/'));

            $this->assertStringContainsString('Topics', $filled);
            $this->assertStringContainsString('Health', $filled);
            $this->assertStringContainsString('Food', $filled);
            $this->assertStringContainsString('?_topics=health', $filled);
            $this->assertStringContainsString('?_topics=food', $filled);
        } finally {
            remove_filter('facetwp_facets', $facetsFilter);
            remove_filter('facetwp_facet_html', $bufferingFilter);
            FWP()->display->active_facets = [];
            FWP()->display->active_extras = [];
            FWP()->display->json = [];
        }
    }
}

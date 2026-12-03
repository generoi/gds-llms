<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\Endpoint;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Seo\YoastProvider;

class YoastPluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            function_exists('YoastSEO') && class_exists('Yoast\\WP\\SEO\\Helpers\\Robots_Helper'),
            'Yoast SEO',
        );

        $this->set_permalink_structure('/%postname%/');
    }

    public function test_real_yoast_blog_public_zero_does_not_noindex_all_objects(): void
    {
        update_option('blog_public', '0');

        // Yoast registers its blog_public=0 wpseo_robots_array filter at boot;
        // re-register Indexing_Controls now that the option is flipped to 0.
        $indexingControls = class_exists('Yoast\\WP\\SEO\\Integrations\\Front_End\\Indexing_Controls')
            ? YoastSEO()->classes->get('Yoast\\WP\\SEO\\Integrations\\Front_End\\Indexing_Controls')
            : null;
        if ($indexingControls && method_exists($indexingControls, 'register_hooks')) {
            $indexingControls->register_hooks();
        }

        try {
            $listed = self::factory()->post->create_and_get([
                'post_type' => 'page',
                'post_title' => 'About',
                'post_content' => '<p>Company overview.</p>',
                'meta_input' => [
                    '_yoast_wpseo_metadesc' => 'About %%title%% page.',
                ],
            ]);
            $hidden = self::factory()->post->create_and_get([
                'post_type' => 'page',
                'post_title' => 'Thank you',
                'post_content' => '<p>Thanks.</p>',
                'meta_input' => [
                    '_yoast_wpseo_meta-robots-noindex' => '1',
                ],
            ]);
            $private = self::factory()->post->create_and_get([
                'post_type' => 'post',
                'post_title' => 'Internal draft',
                'post_status' => 'private',
            ]);

            // Verify real Yoast's Meta::__isset() quirk + blog_public=0 robots forcing.
            $meta = YoastSEO()->meta->for_post($listed->ID);
            $this->assertIsObject($meta);
            $this->assertNotNull($meta->indexable);
            $this->assertSame('noindex', $meta->robots['index'] ?? '');

            $provider = new YoastProvider;
            $this->assertTrue($provider->isActive());
            $this->assertFalse($provider->isNoindex($listed));
            $hiddenMeta = YoastSEO()->meta->for_post($hidden->ID);
            $rebuilt = YoastSEO()->classes->get('Yoast\\WP\\SEO\\Builders\\Indexable_Builder')->build_for_id_and_type($hidden->ID, 'post');
            $this->assertTrue(
                $provider->isNoindex($hidden),
                sprintf(
                    'Expected hidden post to be noindex (post_meta=%s wpseo_meta=%s indexable=%s rebuilt=%s).',
                    var_export(get_post_meta($hidden->ID, '_yoast_wpseo_meta-robots-noindex', true), true),
                    var_export(\WPSEO_Meta::get_value('meta-robots-noindex', $hidden->ID), true),
                    json_encode($hiddenMeta ? $hiddenMeta->indexable->as_array() : null),
                    json_encode($rebuilt ? $rebuilt->as_array() : null),
                ),
            );
            $this->assertTrue($provider->isNoindex($private));

            // Verify front-page/page description and llms.txt listing ignore blog_public=0.
            $this->assertSame('About About page.', $provider->postDescription($listed));
            $this->assertNotNull($provider->description($listed->ID));
            $this->assertNull($provider->description($hidden->ID));

            register_nav_menus(['primary_navigation' => 'Primary']);
            $menu = wp_create_nav_menu('Primary');
            foreach ([$listed->ID, $hidden->ID] as $pageId) {
                wp_update_nav_menu_item($menu, 0, [
                    'menu-item-type' => 'post_type',
                    'menu-item-object' => 'page',
                    'menu-item-object-id' => $pageId,
                    'menu-item-status' => 'publish',
                ]);
            }
            set_theme_mod('nav_menu_locations', ['primary_navigation' => $menu]);

            $built = (new Document)->build('');
            $this->assertStringContainsString('[About]', $built);
            $this->assertStringNotContainsString('Thank you', $built);

            $this->go_to(get_permalink($listed));
            $this->assertNotSame('', (new Endpoint)->alternateUrl());

            $this->go_to(get_permalink($hidden));
            $this->assertSame('', (new Endpoint)->alternateUrl());
        } finally {
            if ($indexingControls) {
                remove_filter('wpseo_robots_array', [$indexingControls, 'noindex_robots']);
            }
        }
    }

    public function test_real_yoast_post_type_noindex_default_and_forced_index(): void
    {
        $titles = get_option('wpseo_titles', []);
        if (! is_array($titles)) {
            $titles = [];
        }
        $titles['noindex-page'] = true;
        update_option('wpseo_titles', $titles);

        $defaulted = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'Defaulted']);
        $forced = self::factory()->post->create_and_get([
            'post_type' => 'page',
            'post_title' => 'Forced',
            'meta_input' => [
                '_yoast_wpseo_meta-robots-noindex' => '2',
            ],
        ]);

        $provider = new YoastProvider;
        $this->assertTrue($provider->isNoindex($defaulted));
        $this->assertFalse($provider->isNoindex($forced));
    }

    public function test_real_yoast_search_excludes_noindexed_and_uses_meta_description(): void
    {
        $listed = self::factory()->post->create_and_get([
            'post_title' => 'Industrial Pumps',
            'post_excerpt' => '',
            'post_content' => '<p>Body text.</p>',
            'meta_input' => [
                '_yoast_wpseo_metadesc' => 'Yoast summary for %%title%%.',
            ],
        ]);

        $hidden = self::factory()->post->create_and_get([
            'post_title' => 'Industrial Pumps Hidden',
            'post_content' => '<p>Body text.</p>',
            'meta_input' => [
                '_yoast_wpseo_meta-robots-noindex' => '1',
            ],
        ]);

        $response = (new Search)->response('Industrial Pumps');
        $this->assertSame([$listed->ID], wp_list_pluck($response['posts'], 'ID'));
        $this->assertSame('Yoast summary for Industrial Pumps.', Search::description($listed));
    }
}

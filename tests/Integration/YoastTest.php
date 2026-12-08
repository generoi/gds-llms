<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\Endpoint;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Seo\YoastProvider;
use WP_UnitTestCase;

/**
 * Against a fake YoastSEO() (tests/stubs/yoast.php), in processes of its own:
 * a defined function would make Yoast look active to every later test.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class YoastTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        require_once dirname(__DIR__).'/stubs/yoast.php';
    }

    public function test_a_front_page_of_posts_is_summarised_from_yoasts_homepage_settings(): void
    {
        update_option('show_on_front', 'posts');

        $this->assertSame('Acme, from the homepage settings.', (new Document)->document('')['summary']);
    }

    public function test_a_noindexed_pages_markdown_answers_but_is_not_advertised(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Thank you']);

        $this->go_to(get_permalink($page));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        $GLOBALS['yoast_noindex'] = [$page];
        $this->assertTrue((new Endpoint)->isAvailable());
        $this->assertSame('', (new Endpoint)->alternateUrl());

        add_filter('gds/llms/markdown_noindex', '__return_false');
        $this->assertFalse((new Endpoint)->isAvailable());
    }

    public function test_noindexed_posts_are_left_out_of_search_results(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $listed = self::factory()->post->create(['post_title' => 'Pumps']);
        $hidden = self::factory()->post->create(['post_title' => 'Pumps, thank you']);
        $GLOBALS['yoast_noindex'] = [$hidden];

        $response = (new Search)->response('pumps');

        $this->assertSame([$listed], wp_list_pluck($response['posts'], 'ID'));
        $this->assertStringNotContainsString('thank you', $response['body']);
    }

    public function test_search_results_take_the_posts_own_meta_description_after_its_excerpt(): void
    {
        $described = self::factory()->post->create_and_get(['post_title' => 'Pumps', 'post_excerpt' => '', 'post_content' => '<p>Body.</p>']);
        update_post_meta($described->ID, '_yoast_wpseo_metadesc', 'Pumps, described in Yoast.');
        $excerpted = self::factory()->post->create_and_get(['post_title' => 'Pumps', 'post_excerpt' => 'The excerpt.']);
        update_post_meta($excerpted->ID, '_yoast_wpseo_metadesc', 'Not this one.');

        $this->assertSame('Pumps, described in Yoast.', Search::description($described));
        $this->assertSame('The excerpt.', Search::description($excerpted));
    }

    public function test_noindexed_pages_and_terms_are_left_out_of_llms_txt(): void
    {
        $this->set_permalink_structure('/%postname%/');
        register_nav_menus(['primary_navigation' => 'Primary']);
        $menu = wp_create_nav_menu('Primary');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Thank you']);
        $term = self::factory()->category->create(['name' => 'Offers']);
        self::factory()->post->create(['post_category' => [$term]]);

        foreach ([['post_type', 'page', $page], ['taxonomy', 'category', $term]] as [$type, $object, $id]) {
            wp_update_nav_menu_item($menu, 0, ['menu-item-type' => $type, 'menu-item-object' => $object, 'menu-item-object-id' => $id, 'menu-item-status' => 'publish']);
        }
        set_theme_mod('nav_menu_locations', ['primary_navigation' => $menu]);
        add_filter('gds/llms_txt/taxonomies', fn () => ['category']);

        $listed = (new Document)->build('');
        $this->assertStringContainsString('[Thank you]', $listed);
        $this->assertStringContainsString('[Offers]', $listed);

        $GLOBALS['yoast_noindex'] = [$page];
        $GLOBALS['yoast_noindex_terms'] = [$term];

        $left = (new Document)->build('');
        $this->assertStringNotContainsString('Thank you', $left);
        $this->assertStringNotContainsString('Offers', $left);
    }

    public function test_a_noindexed_term_archives_markdown_is_not_advertised(): void
    {
        $this->set_permalink_structure('/%postname%/');
        // Core's taxonomies take their pretty URLs from a fresh registration.
        create_initial_taxonomies();
        flush_rewrite_rules();
        $term = self::factory()->category->create(['name' => 'Offers']);
        self::factory()->post->create(['post_category' => [$term]]);

        $this->go_to(get_term_link($term, 'category'));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        $GLOBALS['yoast_noindex_terms'] = [$term];
        $this->assertTrue((new Endpoint)->isAvailable());
        $this->assertSame('', (new Endpoint)->alternateUrl());
    }

    public function test_discouraging_search_engines_site_wide_does_not_treat_every_object_as_noindex(): void
    {
        $this->set_permalink_structure('/%postname%/');
        update_option('blog_public', '0');

        $front = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Home']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $front);
        $GLOBALS['yoast_post_descriptions'] = [$front => 'Acme, from the front page meta.'];

        register_nav_menus(['primary_navigation' => 'Primary']);
        $menu = wp_create_nav_menu('Primary');
        $listed = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'About']);
        $hidden = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Thank you']);
        $term = self::factory()->category->create(['name' => 'Guides']);
        self::factory()->post->create(['post_category' => [$term]]);

        foreach ([['post_type', 'page', $listed], ['post_type', 'page', $hidden], ['taxonomy', 'category', $term]] as [$type, $object, $id]) {
            wp_update_nav_menu_item($menu, 0, ['menu-item-type' => $type, 'menu-item-object' => $object, 'menu-item-object-id' => $id, 'menu-item-status' => 'publish']);
        }
        set_theme_mod('nav_menu_locations', ['primary_navigation' => $menu]);
        add_filter('gds/llms_txt/taxonomies', fn () => ['category']);
        $GLOBALS['yoast_noindex'] = [$hidden];

        // Confirm the stub mirrors Yoast's Indexing_Controls forcing robots to noindex.
        $this->assertSame('noindex', YoastSEO()->meta->for_post($listed)->robots['index']);

        $document = (new Document)->document('');
        $this->assertSame('Acme, from the front page meta.', $document['summary']);

        $built = (new Document)->build('');
        $this->assertStringContainsString('[About]', $built);
        $this->assertStringContainsString('[Guides]', $built);
        $this->assertStringNotContainsString('Thank you', $built);

        $this->go_to(get_permalink($listed));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        $this->go_to(get_permalink($hidden));
        $this->assertSame('', (new Endpoint)->alternateUrl());
    }

    public function test_post_type_and_taxonomy_noindex_defaults_and_private_posts_are_respected(): void
    {
        $page = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'Defaulted']);
        $forced = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'Forced']);
        $private = self::factory()->post->create_and_get(['post_type' => 'post', 'post_title' => 'Private', 'post_status' => 'private']);
        $term = self::factory()->category->create_and_get(['name' => 'Internal']);

        $GLOBALS['yoast_noindex_post_types'] = ['page'];
        $GLOBALS['yoast_force_index'] = [$forced->ID];
        $GLOBALS['yoast_noindex_taxonomies'] = ['category'];

        $this->assertTrue(Endpoint::isNoindex($page));
        $this->assertFalse(Endpoint::isNoindex($forced));
        $this->assertTrue(Endpoint::isNoindex($private));
        $this->assertTrue(Endpoint::isNoindex($term));
    }

    public function test_sitemap_url_is_empty_when_yoast_xml_sitemaps_are_disabled(): void
    {
        $GLOBALS['yoast_options'] = ['enable_xml_sitemap' => false];

        $this->assertSame('', (new YoastProvider)->sitemapUrl());
    }
}

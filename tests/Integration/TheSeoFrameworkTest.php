<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\Endpoint;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Seo\TheSeoFrameworkProvider;
use WP_UnitTestCase;

/**
 * Against a fake The SEO Framework constant, in processes of its own: defining
 * THE_SEO_FRAMEWORK_VERSION would make it look active to every later test.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class TheSeoFrameworkTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        if (! defined('THE_SEO_FRAMEWORK_VERSION')) {
            define('THE_SEO_FRAMEWORK_VERSION', '5.2.3');
        }
        if (! defined('THE_SEO_FRAMEWORK_TERM_OPTIONS')) {
            define('THE_SEO_FRAMEWORK_TERM_OPTIONS', 'autodescription-term-settings');
        }
    }

    public function test_llms_txt_uses_tsf_sitemap_and_homepage_description(): void
    {
        $front = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Home']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $front);
        update_post_meta($front, TheSeoFrameworkProvider::POST_DESCRIPTION_KEY, 'Italian tomatoes since 1899.');

        $body = (new Document)->build('');

        $this->assertStringContainsString('> Italian tomatoes since 1899.', $body);
        $this->assertStringContainsString(home_url('/sitemap.xml'), $body);
        $this->assertStringNotContainsString('/wp-sitemap.xml', $body);
    }

    public function test_llms_txt_falls_back_when_tsf_sitemaps_are_disabled(): void
    {
        update_option(TheSeoFrameworkProvider::SETTINGS_OPTION, ['sitemaps_output' => 0]);

        $this->assertSame('', (new TheSeoFrameworkProvider)->sitemapUrl());
    }

    public function test_search_results_take_the_posts_tsf_meta_description(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Polpa', 'post_excerpt' => '', 'post_content' => '<p>Body.</p>']);
        update_post_meta($post->ID, TheSeoFrameworkProvider::POST_DESCRIPTION_KEY, 'Finely chopped Italian tomatoes.');

        $this->assertSame('Finely chopped Italian tomatoes.', Search::description($post));
    }

    public function test_a_noindexed_pages_markdown_is_not_advertised(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Thank you']);

        $this->go_to(get_permalink($page));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        update_post_meta($page, TheSeoFrameworkProvider::POST_NOINDEX_KEY, 1);
        $this->assertTrue((new Endpoint)->isAvailable());
        $this->assertSame('', (new Endpoint)->alternateUrl());

        // -1 forces index even when the post type defaults to noindex.
        update_option(TheSeoFrameworkProvider::SETTINGS_OPTION, ['noindex_post_types' => ['page' => 1]]);
        update_post_meta($page, TheSeoFrameworkProvider::POST_NOINDEX_KEY, -1);
        $this->assertNotSame('', (new Endpoint)->alternateUrl());
    }

    public function test_a_noindexed_term_archives_markdown_is_not_advertised(): void
    {
        $this->set_permalink_structure('/%postname%/');
        create_initial_taxonomies();
        flush_rewrite_rules();
        $term = self::factory()->category->create(['name' => 'Offers']);
        self::factory()->post->create(['post_category' => [$term]]);

        $this->go_to(get_term_link($term, 'category'));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        update_term_meta($term, TheSeoFrameworkProvider::TERM_META_KEY, ['noindex' => 1]);
        $this->assertTrue((new Endpoint)->isAvailable());
        $this->assertSame('', (new Endpoint)->alternateUrl());
    }
}

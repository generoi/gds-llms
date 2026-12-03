<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Markdown\Endpoint;
use GeneroWP\Llms\Seo\TheSeoFrameworkProvider;

class TheSeoFrameworkPluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            defined('THE_SEO_FRAMEWORK_VERSION') && function_exists('the_seo_framework'),
            'The SEO Framework',
        );

        $this->set_permalink_structure('/%postname%/');
    }

    public function test_real_tsf_descriptions_noindex_and_blog_public_zero(): void
    {
        update_option('blog_public', '0');
        update_option(TheSeoFrameworkProvider::SETTINGS_OPTION, [
            'homepage_description' => 'TSF homepage description.',
            'sitemaps_output' => 1,
            'noindex_post_types' => ['page' => 1],
            'noindex_taxonomies' => ['category' => 1],
        ]);

        $post = self::factory()->post->create_and_get(['post_type' => 'post', 'post_title' => 'Article']);
        update_post_meta($post->ID, '_genesis_description', 'Explicit TSF description.');

        $defaultNoindexPage = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'Default Noindex']);
        $forcedIndexPage = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'Forced Index']);
        update_post_meta($forcedIndexPage->ID, '_genesis_noindex', -1);

        $term = self::factory()->category->create_and_get(['name' => 'News']);

        $provider = new TheSeoFrameworkProvider;
        $this->assertTrue($provider->isActive());
        $this->assertSame('Explicit TSF description.', $provider->description($post->ID));
        $this->assertSame('TSF homepage description.', $provider->homeDescription());
        $this->assertFalse($provider->isNoindex($post));
        $this->assertTrue($provider->isNoindex($defaultNoindexPage));
        $this->assertFalse($provider->isNoindex($forcedIndexPage));
        $this->assertTrue($provider->isNoindex($term));
        $this->assertSame(home_url('/sitemap.xml'), $provider->sitemapUrl());

        $this->go_to(get_permalink($post));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        $this->go_to(get_permalink($defaultNoindexPage));
        $this->assertSame('', (new Endpoint)->alternateUrl());
    }
}

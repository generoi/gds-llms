<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Markdown\Endpoint;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Seo\RankMathProvider;

class RankMathPluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            class_exists('RankMath', false) && class_exists('RankMath\\Helper'),
            'Rank Math',
        );

        $this->set_permalink_structure('/%postname%/');
    }

    public function test_real_rank_math_description_and_noindex(): void
    {
        $listed = self::factory()->post->create_and_get([
            'post_type' => 'page',
            'post_title' => 'Pumps',
            'post_excerpt' => '',
            'post_content' => '<p>Body.</p>',
        ]);
        update_post_meta($listed->ID, 'rank_math_description', 'Rank Math description for %title%.');

        $hidden = self::factory()->post->create_and_get([
            'post_type' => 'page',
            'post_title' => 'Thank you',
            'post_content' => '<p>Thanks.</p>',
        ]);
        update_post_meta($hidden->ID, 'rank_math_robots', ['noindex']);

        $provider = new RankMathProvider;
        $this->assertTrue($provider->isActive());
        $this->assertSame('Rank Math description for Pumps.', $provider->postDescription($listed));
        $this->assertSame('Rank Math description for Pumps.', Search::description($listed));
        $this->assertFalse($provider->isNoindex($listed));
        $this->assertTrue($provider->isNoindex($hidden));
        $this->assertNull($provider->description($hidden->ID));
        $this->assertSame(home_url('/sitemap_index.xml'), $provider->sitemapUrl());

        $this->go_to(get_permalink($listed));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        $this->go_to(get_permalink($hidden));
        $this->assertSame('', (new Endpoint)->alternateUrl());
    }

    public function test_real_rank_math_term_noindex(): void
    {
        create_initial_taxonomies();
        flush_rewrite_rules();

        $term = self::factory()->category->create_and_get(['name' => 'Internal']);
        update_term_meta($term->term_id, 'rank_math_robots', ['noindex']);

        $provider = new RankMathProvider;
        $this->assertTrue($provider->isNoindex($term));
    }
}

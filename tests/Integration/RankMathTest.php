<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Endpoint;
use GeneroWP\Llms\Search\Endpoint as Search;
use WP_UnitTestCase;

/**
 * Against a fake Rank Math (tests/stubs/rank-math.php), in processes of its
 * own: a defined class would make Rank Math look active to every later test.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class RankMathTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        require_once dirname(__DIR__).'/stubs/rank-math.php';
    }

    public function test_search_results_take_the_posts_own_meta_description(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Pumps', 'post_excerpt' => '', 'post_content' => '<p>Body.</p>']);
        update_post_meta($post->ID, 'rank_math_description', 'Pumps, described in Rank Math.');

        $this->assertSame('Pumps, described in Rank Math.', Search::description($post));
    }

    public function test_a_noindexed_pages_markdown_is_not_advertised(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Thank you']);

        $this->go_to(get_permalink($page));
        $this->assertNotSame('', (new Endpoint)->alternateUrl());

        $GLOBALS['rank_math_noindex'] = [$page];
        $this->assertTrue((new Endpoint)->isAvailable());
        $this->assertSame('', (new Endpoint)->alternateUrl());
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

        $GLOBALS['rank_math_noindex'] = [$term];
        $this->assertTrue((new Endpoint)->isAvailable());
        $this->assertSame('', (new Endpoint)->alternateUrl());
    }

    public function test_content_source_falls_back_to_rank_math_description(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Valve', 'post_excerpt' => '', 'post_content' => '<p>Body.</p>']);
        update_post_meta($post->ID, 'rank_math_description', 'Rank Math valve description.');
        $html = (new ContentSource($post))->html();
        $this->assertStringContainsString('content="Rank Math valve description."', $html);
    }
}

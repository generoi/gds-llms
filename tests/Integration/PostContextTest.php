<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_UnitTestCase;

class PostContextTest extends WP_UnitTestCase
{
    /**
     * A paywall asks get_the_ID() what it is filtering.
     */
    public function test_the_content_runs_with_its_own_post_as_the_global_one(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Blog', 'post_content' => 'Intro.', 'post_excerpt' => '']);
        $first = self::factory()->post->create(['post_content' => 'First body.', 'post_excerpt' => '', 'post_date' => '2026-10-02 10:00:00']);
        $second = self::factory()->post->create(['post_content' => 'Second body.', 'post_excerpt' => '', 'post_date' => '2026-10-01 10:00:00']);
        update_option('show_on_front', 'page');
        update_option('page_for_posts', $page);
        add_filter('the_content', fn (string $content) => $content.' <p>id-'.get_the_ID().'</p>');

        $this->go_to(get_permalink($page));
        $endpoint = new Markdown;
        $before = $GLOBALS['post'];
        $markdown = $endpoint->markdown($endpoint->source());

        $this->assertStringContainsString("id-$page", $markdown);
        $this->assertStringContainsString("First body. id-$first", $markdown);
        $this->assertStringContainsString("Second body. id-$second", $markdown);
        $this->assertSame("Second body. id-$second", Document::description($second));
        $this->assertSame($before, $GLOBALS['post']);
    }
}

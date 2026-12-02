<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_UnitTestCase;

class PostsPageTest extends WP_UnitTestCase
{
    public function test_a_posts_page_whose_content_lists_the_posts_does_not_list_them_again(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $loop = '<!-- wp:query {"query":{"perPage":1,"postType":"post","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title {"isLink":true} /--><!-- /wp:post-template --></div><!-- /wp:query -->';
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Blog', 'post_content' => $loop]);
        self::factory()->post->create(['post_title' => 'Older news', 'post_date' => '2026-10-01 10:00:00']);
        $newest = self::factory()->post->create(['post_title' => 'Acme news', 'post_date' => '2026-10-02 10:00:00']);
        update_option('show_on_front', 'page');
        update_option('page_for_posts', $page);
        update_option('posts_per_page', 1);
        add_filter('gds/llms/markdown_per_page', fn () => 1);

        $this->go_to(get_permalink($page));
        $endpoint = new Markdown;
        $markdown = $endpoint->markdown($endpoint->source());

        $this->assertSame(1, substr_count($markdown, '('.get_permalink($newest).')'));
        $this->assertStringNotContainsString('/page/2/', $markdown);
    }
}

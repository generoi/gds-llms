<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_UnitTestCase;

class ArchivePagerTest extends WP_UnitTestCase
{
    public function test_an_archive_links_only_the_neighbouring_pages_and_dates_its_posts(): void
    {
        $this->set_permalink_structure('/%postname%/');
        create_initial_taxonomies();
        flush_rewrite_rules();
        update_option('posts_per_page', 1);
        $category = self::factory()->category->create(['name' => 'News']);
        self::factory()->post->create_many(5, ['post_category' => [$category], 'post_date' => '2026-10-02 10:00:00']);
        $url = get_category_link($category);

        $this->go_to($url.'page/3/');
        $endpoint = new Markdown;
        $markdown = $endpoint->markdown($endpoint->source());

        $this->assertStringContainsString('5 results, page 3 of 5.', $markdown);
        $this->assertStringContainsString(' (2026-10-02)', $markdown);
        $this->assertStringContainsString('/page/2/md/)', $markdown);
        $this->assertStringContainsString('/page/4/md/)', $markdown);
        $this->assertStringNotContainsString('/page/5/', $markdown);
    }
}

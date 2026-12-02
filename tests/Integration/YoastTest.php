<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\Endpoint;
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

    public function test_a_noindexed_page_has_no_markdown(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Thank you']);

        $this->go_to(get_permalink($page));
        $this->assertTrue((new Endpoint)->isAvailable());

        $GLOBALS['yoast_noindex'] = [$page];
        $this->assertFalse((new Endpoint)->isAvailable());
    }

    public function test_a_noindexed_term_archive_has_no_markdown(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $term = self::factory()->category->create(['name' => 'Offers']);
        self::factory()->post->create(['post_category' => [$term]]);

        $this->go_to(get_term_link($term, 'category'));
        $this->assertTrue((new Endpoint)->isAvailable());

        $GLOBALS['yoast_noindex_terms'] = [$term];
        $this->assertFalse((new Endpoint)->isAvailable());
    }
}

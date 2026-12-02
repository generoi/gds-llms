<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\LlmsTxt\Document;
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
}

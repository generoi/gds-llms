<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Converter;
use WP_UnitTestCase;

class LeadingHeadingTest extends WP_UnitTestCase
{
    public function test_a_page_not_opening_with_an_h1_gets_its_title_as_one(): void
    {
        $markdown = (new Converter('https://example.com/'))->page('<head><title>Acme</title></head><body><main><p>Teaser</p><h1>Sale</h1></main></body>');

        $this->assertStringEndsWith("# Acme\n\nTeaser\n\n# Sale\n", $markdown);
    }

    public function test_a_kicker_before_the_pages_own_h1_adds_no_second_title(): void
    {
        foreach (['Story', 'Story - Acme', 'Story: a longer subtitle | Acme'] as $title) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>'.$title.'</title></head><body><main><p>News</p><h1>Story</h1></main></body>');

            $this->assertStringEndsWith("News\n\n# Story\n", $markdown);
            $this->assertSame(1, preg_match_all('/^# /m', $markdown));
        }
    }
}

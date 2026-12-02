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
}

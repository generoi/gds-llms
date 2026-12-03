<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Converter;
use WP_UnitTestCase;

class LeadingHeadingTest extends WP_UnitTestCase
{
    public function test_a_promotional_h1_after_another_heading_gets_the_page_title(): void
    {
        $markdown = (new Converter('https://example.com/'))->page('<head><title>Acme</title></head><body><main><h2>Latest</h2><p>Teaser</p><h1>Sale</h1></main></body>');

        $this->assertStringEndsWith("# Acme\n\n## Latest\n\nTeaser\n\n# Sale\n", $markdown);
    }

    public function test_a_promotional_h1_after_body_copy_gets_the_page_title(): void
    {
        $intro = 'We build precision instruments for laboratories and factories around the world, backed by decades of calibration expertise and local support.';
        $markdown = (new Converter('https://example.com/'))->page('<head><title>Acme</title></head><body><main><p>'.$intro.'</p><h1>Sale</h1></main></body>');

        $this->assertStringEndsWith("# Acme\n\n{$intro}\n\n# Sale\n", $markdown);
    }

    public function test_a_kicker_before_the_pages_own_h1_adds_no_second_title(): void
    {
        foreach (['Story', 'Story - Acme'] as $title) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>'.$title.'</title></head><body><main><p>News</p><h1>Story</h1></main></body>');

            $this->assertStringEndsWith("News\n\n# Story\n", $markdown);
            $this->assertSame(1, preg_match_all('/^# /m', $markdown));
        }
    }

    public function test_a_kicker_before_an_h1_that_differs_from_the_seo_title_adds_no_second_title(): void
    {
        $cases = [
            '<div><time>28 October, 2024</time></div><h1>A different, longer post heading</h1><p>Body</p>' => "28 October, 2024\n\n# A different, longer post heading\n\nBody\n",
            '<p>Podcast</p><h1>A different, longer post heading</h1><p>Body</p>' => "Podcast\n\n# A different, longer post heading\n\nBody\n",
            '<figure><img src="/hero.jpg" alt="Hero"></figure><div><time>28 October, 2024</time></div><h1>A different, longer post heading</h1><p>Body</p>' => "![Hero](https://example.com/hero.jpg)\n\n28 October, 2024\n\n# A different, longer post heading\n\nBody\n",
        ];

        foreach ($cases as $main => $expected) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>Short SEO title - Site</title></head><body><main>'.$main.'</main></body>');

            $this->assertStringEndsWith($expected, $markdown);
            $this->assertSame(1, preg_match_all('/^# /m', $markdown));
        }
    }

    public function test_a_matching_h1_after_another_heading_adds_no_second_title(): void
    {
        $markdown = (new Converter('https://example.com/'))->page('<head><title>Story - Acme</title></head><body><main><h2>Overview</h2><h1>Story</h1></main></body>');

        $this->assertStringEndsWith("## Overview\n\n# Story\n", $markdown);
        $this->assertSame(1, preg_match_all('/^# /m', $markdown));
    }

    public function test_an_h1_inside_a_blockquote_still_gets_the_page_title(): void
    {
        $markdown = (new Converter('https://example.com/'))->page('<head><title>Acme</title></head><body><main><blockquote><h1>Quote</h1></blockquote></main></body>');

        $this->assertStringEndsWith("# Acme\n\n> # Quote\n", $markdown);
    }
}

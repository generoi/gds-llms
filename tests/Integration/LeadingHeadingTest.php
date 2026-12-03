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
        foreach (['Story', 'Story - Acme'] as $title) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>'.$title.'</title></head><body><main><p>News</p><h1>Story</h1></main></body>');

            $this->assertStringEndsWith("News\n\n# Story\n", $markdown);
            $this->assertSame(1, preg_match_all('/^# /m', $markdown));
        }
    }

    public function test_an_h1_preceded_only_by_images_adds_no_second_title(): void
    {
        $cases = [
            '<img src="/banner.jpg" alt="Tomatoes"><h1>Contact us</h1><p>Text</p>' => "![Tomatoes](https://example.com/banner.jpg)\n\n# Contact us\n\nText\n",
            '<figure><picture><source srcset="/banner.webp"><img src="/banner.jpg" alt="Tomatoes"></picture></figure><img src="/badge.png" alt="Organic"><h1>Tomato Soup</h1><p>Text</p>' => "![Tomatoes](https://example.com/banner.jpg)\n\n![Organic](https://example.com/badge.png)\n\n# Tomato Soup\n\nText\n",
        ];

        foreach ($cases as $main => $expected) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>Contact us: our customer service | Site</title></head><body><main>'.$main.'</main></body>');

            $this->assertStringEndsWith($expected, $markdown);
            $this->assertSame(1, preg_match_all('/^# /m', $markdown));
        }
    }

    public function test_a_promotional_h1_after_an_image_and_other_content_still_gets_the_page_title(): void
    {
        $cases = [
            '<img src="/banner.jpg" alt="Banner"><p>Teaser</p><h1>Sale</h1>' => "# Acme\n\n![Banner](https://example.com/banner.jpg)\n\nTeaser\n\n# Sale\n",
            '<img src="/banner.jpg" alt="Banner"><h2>Latest</h2><h1>Sale</h1>' => "# Acme\n\n![Banner](https://example.com/banner.jpg)\n\n## Latest\n\n# Sale\n",
            '<img src="/banner.jpg" alt="Banner"><blockquote><h1>Quote</h1></blockquote>' => "# Acme\n\n![Banner](https://example.com/banner.jpg)\n\n> # Quote\n",
        ];

        foreach ($cases as $main => $expected) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>Acme</title></head><body><main>'.$main.'</main></body>');

            $this->assertStringEndsWith($expected, $markdown);
        }
    }

    public function test_an_image_before_body_copy_without_an_h1_gets_the_page_title(): void
    {
        $markdown = (new Converter('https://example.com/'))->page('<head><title>Acme</title></head><body><main><img src="/banner.jpg" alt="Banner"><p>Text</p></main></body>');

        $this->assertStringEndsWith("# Acme\n\n![Banner](https://example.com/banner.jpg)\n\nText\n", $markdown);
    }
}

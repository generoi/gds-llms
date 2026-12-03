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

    public function test_leading_images_before_the_pages_own_h1_add_no_second_title(): void
    {
        $cases = [
            '<img src="/hero.png" alt="products"><h1>Autumn harvest</h1><p>Text.</p>' => "![products](https://example.com/hero.png)\n\n# Autumn harvest\n\nText.\n",
            '<figure><img src="/hero.png" alt="products"></figure><h1>Autumn harvest</h1><p>Text.</p>' => "![products](https://example.com/hero.png)\n\n# Autumn harvest\n\nText.\n",
            '<a href="/promo"><img src="/hero.png" alt="products"></a><h1>Autumn harvest</h1><p>Text.</p>' => "[![products](https://example.com/hero.png)](https://example.com/promo)\n\n# Autumn harvest\n\nText.\n",
            '<div class="hero"><img src="/a.png" alt="first"><a href="/b"><img src="/b.png" alt="second"></a><h1>Autumn harvest</h1></div>' => "![first](https://example.com/a.png)[![second](https://example.com/b.png)](https://example.com/b)\n\n# Autumn harvest\n",
        ];

        foreach ($cases as $main => $expected) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>Different SEO title | Site</title></head><body><main>'.$main.'</main></body>');

            $this->assertStringEndsWith($expected, $markdown);
            $this->assertSame(1, preg_match_all('/^# /m', $markdown));
        }
    }

    public function test_text_or_non_image_content_before_an_h1_still_gets_the_page_title(): void
    {
        $cases = [
            '<img src="/hero.png" alt="products"><p>Teaser</p><h1>Sale</h1>' => "# Acme\n\n![products](https://example.com/hero.png)\n\nTeaser\n\n# Sale\n",
            '<a href="/promo"><img src="/hero.png" alt="products">Read more</a><h1>Sale</h1>' => "# Acme\n\n[![products](https://example.com/hero.png)Read more](https://example.com/promo)\n\n# Sale\n",
            '<figure><img src="/hero.png" alt="products"><figcaption>Caption</figcaption></figure><h1>Sale</h1>' => "# Acme\n\n![products](https://example.com/hero.png)\n\n*Caption*\n\n# Sale\n",
            '<blockquote><h1>Quote</h1></blockquote>' => "# Acme\n\n> # Quote\n",
        ];

        foreach ($cases as $main => $expected) {
            $markdown = (new Converter('https://example.com/'))->page('<head><title>Acme</title></head><body><main>'.$main.'</main></body>');

            $this->assertStringEndsWith($expected, $markdown);
        }
    }
}

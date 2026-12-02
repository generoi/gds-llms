<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Converter;
use WP_UnitTestCase;

class FigureTest extends WP_UnitTestCase
{
    public function test_a_figure_is_a_block_with_its_caption_on_a_line_of_its_own(): void
    {
        $markdown = (new Converter('https://example.com/'))->page('<body><main><h1>T</h1><figure class="wp-block-gallery">'
            .'<figure><img src="/a.jpg" alt="Pump"><figcaption>The Acme pump</figcaption></figure>'
            .'<figure><img src="/b.jpg" alt="Valve"><figcaption>Valve</figcaption></figure>'
            .'<figure><img src="/c.jpg" alt=""><figcaption>Our workshop</figcaption></figure>'
            .'<figcaption>Gallery</figcaption></figure></main></body>');

        $this->assertStringEndsWith(implode("\n\n", [
            '![Pump](https://example.com/a.jpg)',
            '*The Acme pump*',
            '![Valve](https://example.com/b.jpg)',
            '![Our workshop](https://example.com/c.jpg)',
            '*Gallery*',
        ])."\n", $markdown);
    }
}

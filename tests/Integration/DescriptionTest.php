<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\LlmsTxt\Document;
use WP_UnitTestCase;

class DescriptionTest extends WP_UnitTestCase
{
    public function test_a_generated_description_does_not_start_with_the_pages_own_heading(): void
    {
        $page = self::factory()->post->create([
            'post_type' => 'page',
            'post_title' => 'About Acme',
            'post_excerpt' => '',
            'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Who we are</h1><!-- /wp:heading --><!-- wp:paragraph --><p>Acme makes anvils.</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
        ]);

        $this->assertSame('Acme makes anvils.', Document::description($page));
    }

    public function test_a_truncated_description_does_not_end_on_an_abbreviation(): void
    {
        $lead = str_repeat('anvils ', 16).'Puh. ';

        $this->assertSame(str_repeat('anvils ', 15).'anvils…', Format::truncate($lead.str_repeat('0', 60)));
    }
}

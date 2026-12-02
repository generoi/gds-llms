<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Converter;
use WP_UnitTestCase;

class RequiredMarkerTest extends WP_UnitTestCase
{
    public function test_a_gravity_forms_required_marker_is_set_off_from_its_label(): void
    {
        $markdown = (new Converter('https://example.com/'))->page('<body><main><form><label>Name<span class="gfield_required">(Required)</span></label></form></main></body>');

        $this->assertStringContainsString('- Name (Required)', $markdown);
    }
}

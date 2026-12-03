<?php

namespace GeneroWP\Llms\Tests\Plugins;

use WP_UnitTestCase;

abstract class PluginTestCase extends WP_UnitTestCase
{
    protected function requireRealPlugin(bool $loaded, string $name, bool $commercial = false): void
    {
        if ($loaded) {
            return;
        }

        $required = $commercial
            ? (bool) getenv('GDS_LLMS_REQUIRE_COMMERCIAL_PLUGINS')
            : (bool) getenv('GDS_LLMS_REQUIRE_FREE_PLUGINS');

        $message = sprintf('Real %s plugin is not loaded in this test environment.', $name);

        if ($required) {
            $this->fail($message);
        }

        $this->markTestSkipped($message);
    }
}

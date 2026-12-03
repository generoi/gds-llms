<?php

namespace GeneroWP\Llms\Tests\Integration;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use GeneroWP\Llms\Integrations\WooCommerce;
use WP_UnitTestCase;

require_once dirname(__DIR__).'/stubs/woocommerce-features-util.php';

class WooCommerceTest extends WP_UnitTestCase
{
    public function tear_down(): void
    {
        FeaturesUtil::$ucpEnabled = false;

        parent::tear_down();
    }

    public function test_ucp_is_not_advertised_when_the_feature_is_disabled(): void
    {
        $this->assertSame('', WooCommerce::ucpSentence());
    }

    public function test_ucp_profile_is_advertised_when_the_feature_is_enabled(): void
    {
        FeaturesUtil::$ucpEnabled = true;

        $sentence = WooCommerce::ucpSentence();

        $this->assertStringContainsString('[Universal Commerce Protocol profile]('.home_url('/.well-known/ucp').')', $sentence);
        $this->assertStringContainsString('completes checkout on this store', $sentence);
    }
}

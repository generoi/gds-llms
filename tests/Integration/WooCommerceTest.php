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
        delete_option('woocommerce_enable_guest_checkout');

        parent::tear_down();
    }

    public function test_ucp_is_not_advertised_when_the_feature_is_disabled(): void
    {
        $this->assertFalse(WooCommerce::isUcpEnabled());
        $this->assertSame('', WooCommerce::ucpSentence());
    }

    public function test_ucp_profile_advertises_carts_and_checkout_sessions_when_guest_checkout_is_enabled(): void
    {
        FeaturesUtil::$ucpEnabled = true;
        update_option('woocommerce_enable_guest_checkout', 'yes');

        $sentence = WooCommerce::ucpSentence();

        $this->assertTrue(WooCommerce::isUcpEnabled());
        $this->assertStringContainsString('[Universal Commerce Protocol profile]('.home_url('/.well-known/ucp').')', $sentence);
        $this->assertStringContainsString('checkout sessions', $sentence);
        $this->assertStringContainsString('completes checkout on this store', $sentence);
    }

    public function test_ucp_profile_omits_checkout_sessions_when_guest_checkout_is_disabled(): void
    {
        FeaturesUtil::$ucpEnabled = true;
        update_option('woocommerce_enable_guest_checkout', 'no');

        $sentence = WooCommerce::ucpSentence();

        $this->assertStringContainsString('[Universal Commerce Protocol profile]('.home_url('/.well-known/ucp').')', $sentence);
        $this->assertStringNotContainsString('checkout sessions', $sentence);
        $this->assertStringContainsString('completes checkout on this store', $sentence);
    }
}

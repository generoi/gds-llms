<?php

namespace GeneroWP\Llms\Tests\Integration;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Search\WordPressProvider;
use WP_UnitTestCase;

require_once dirname(__DIR__).'/stubs/woocommerce-features-util.php';

class WooCommerceTest extends WP_UnitTestCase
{
    public function tear_down(): void
    {
        FeaturesUtil::$ucpEnabled = false;
        delete_option('woocommerce_enable_guest_checkout');
        delete_option('woocommerce_enable_reviews');
        delete_option('woocommerce_enable_review_rating');
        remove_all_filters('gds/llms/woocommerce_sells');

        parent::tear_down();
    }

    protected function registerProductSchema(): void
    {
        if (! post_type_exists('product')) {
            register_post_type('product', ['public' => true, 'exclude_from_search' => false, 'label' => 'Products']);
        }
        if (! taxonomy_exists('product_cat')) {
            register_taxonomy('product_cat', 'product', ['public' => true, 'label' => 'Product categories']);
        }
        if (! taxonomy_exists('product_tag')) {
            register_taxonomy('product_tag', 'product', ['public' => true, 'label' => 'Product tags']);
        }
        if (! taxonomy_exists('product_visibility')) {
            register_taxonomy('product_visibility', 'product', ['public' => false]);
        }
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

    public function test_woocommerce_sells_filter_can_opt_out_catalog_only_stores(): void
    {
        $this->registerProductSchema();
        $provider = new WordPressProvider;

        add_filter('gds/llms/woocommerce_sells', '__return_false');

        $this->assertFalse(WooCommerce::sells());

        $filterNames = array_map(static fn ($f) => $f->name(), WooCommerce::searchFilters([], $provider));
        $this->assertContains('product_cat', $filterNames);
        $this->assertContains('product_tag', $filterNames);
        $this->assertContains('sku', $filterNames);
        $this->assertContains('featured', $filterNames);
        $this->assertNotContains('min_price', $filterNames);
        $this->assertNotContains('max_price', $filterNames);
        $this->assertNotContains('in_stock', $filterNames);
        $this->assertNotContains('on_sale', $filterNames);
        $this->assertNotContains('min_rating', $filterNames);

        $sorts = WooCommerce::searchSorts(['relevance', 'date'], $provider);
        $this->assertSame(['relevance', 'date'], $sorts);
    }

    public function test_disabled_review_ratings_omit_rating_filter_and_sort(): void
    {
        $this->registerProductSchema();
        $provider = new WordPressProvider;

        update_option('woocommerce_enable_reviews', 'no');

        $filterNames = array_map(static fn ($f) => $f->name(), WooCommerce::searchFilters([], $provider));
        $this->assertContains('min_price', $filterNames);
        $this->assertContains('in_stock', $filterNames);
        $this->assertNotContains('min_rating', $filterNames);

        $sorts = WooCommerce::searchSorts(['relevance', 'date'], $provider);
        $this->assertSame(['relevance', 'date', 'price_asc', 'price_desc', 'popularity'], $sorts);
    }
}

<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Search\Endpoint as Search;

class WooCommercePluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            function_exists('WC') && class_exists('WC_Product_Simple'),
            'WooCommerce',
        );

        $this->set_permalink_structure('/%postname%/');
    }

    public function test_real_woocommerce_product_markdown_meta_details_and_search(): void
    {
        $this->assertTrue(WooCommerce::isActive());
        $this->assertTrue(WooCommerce::hasLookupTable());

        $cart = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Cart', 'post_status' => 'publish']);
        $checkout = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Checkout', 'post_status' => 'publish']);
        update_option('woocommerce_cart_page_id', $cart);
        update_option('woocommerce_checkout_page_id', $checkout);
        update_option('woocommerce_currency', 'EUR');

        $this->assertTrue(WooCommerce::sells());
        $this->assertStringContainsString('EUR', WooCommerce::commerceSentence());

        $cheap = new \WC_Product_Simple;
        $cheap->set_name('Bronze Valve');
        $cheap->set_status('publish');
        $cheap->set_sku('VLV-001');
        $cheap->set_regular_price('49.50');
        $cheap->set_stock_status('instock');
        $cheap->set_short_description('Compact forged valve.');
        $cheap->set_description('<p>Full technical datasheet.</p>');

        $attr = new \WC_Product_Attribute;
        $attr->set_name('Material');
        $attr->set_options(['Bronze']);
        $attr->set_visible(true);
        $cheap->set_attributes([$attr]);
        $cheapId = $cheap->save();

        $expensive = new \WC_Product_Simple;
        $expensive->set_name('Steel Pump');
        $expensive->set_status('publish');
        $expensive->set_sku('PMP-900');
        $expensive->set_regular_price('299.00');
        $expensive->set_stock_status('outofstock');
        $expensiveId = $expensive->save();

        $cheapPost = get_post($cheapId);
        $this->assertInstanceOf(\WP_Post::class, $cheapPost);

        $markdown = (new Markdown)->markdown(new ContentSource($cheapPost));
        $this->assertStringContainsString('sku: "VLV-001"', $markdown);
        $this->assertStringContainsString('price: "49.50"', $markdown);
        $this->assertStringContainsString('currency: "EUR"', $markdown);
        $this->assertStringContainsString('availability: "in stock"', $markdown);
        $this->assertStringContainsString('add_to_cart:', $markdown);
        $this->assertStringContainsString('Compact forged valve.', $markdown);
        $this->assertStringContainsString('**Material:** Bronze', $markdown);

        // Search filters through real wc_product_meta_lookup table.
        $inStock = (new Search)->response('', '', ['type' => 'product', 'in_stock' => 'true', 'max_price' => '100']);
        $this->assertSame([$cheapId], wp_list_pluck($inStock['posts'], 'ID'));
        $this->assertStringContainsString('SKU: VLV-001', $inStock['body']);

        $bySku = (new Search)->response('', '', ['type' => 'product', 'sku' => 'PMP-900']);
        $this->assertSame([$expensiveId], wp_list_pluck($bySku['posts'], 'ID'));
    }
}

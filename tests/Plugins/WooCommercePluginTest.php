<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Markdown\Listings;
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

    public function test_real_woocommerce_product_category_archive_comes_whole_with_associative_orderby(): void
    {
        $term = self::factory()->term->create(['taxonomy' => 'product_cat', 'name' => 'Roof Fans']);
        $this->assertIsInt($term);

        foreach (['Charlie Fan', 'Alpha Fan', 'Delta Fan', 'Bravo Fan'] as $name) {
            $product = new \WC_Product_Simple;
            $product->set_name($name);
            $product->set_status('publish');
            $product->set_regular_price('100');
            $product->set_category_ids([$term]);
            $product->save();
        }

        $listings = new Listings;
        $listings->register();
        $perPage = static fn (): int => 2;
        $theme = static function (\WP_Query $query): void {
            if ($query->is_main_query() && $query->is_tax('product_cat')) {
                $query->set('orderby', ['title' => 'asc', 'date' => 'desc']);
            }
        };

        add_filter('loop_shop_per_page', $perPage);
        add_action('pre_get_posts', $theme, 20);
        try {
            $url = get_term_link($term, 'product_cat');
            $this->assertIsString($url);
            $this->go_to($url);
        } finally {
            remove_filter('loop_shop_per_page', $perPage);
            remove_action('pre_get_posts', $theme, 20);
            remove_action('pre_get_posts', [$listings, 'expandQuery']);
            remove_filter('render_block_data', [$listings, 'expandQueryBlock']);
        }

        $this->assertSame(
            ['Alpha Fan', 'Bravo Fan', 'Charlie Fan', 'Delta Fan'],
            wp_list_pluck($GLOBALS['wp_query']->posts, 'post_title'),
        );
        $this->assertSame(1, (int) $GLOBALS['wp_query']->max_num_pages);
    }
}

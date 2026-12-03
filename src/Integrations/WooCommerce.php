<?php

namespace GeneroWP\Llms\Integrations;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Dom\Element;
use GeneroWP\Llms\Format;
use GeneroWP\Llms\Markdown\Html;
use WP_Post;

class WooCommerce
{
    public static function register(): void
    {
        add_action('gds/llms/markdown_dom', [self::class, 'clean']);
        add_filter('gds/llms/markdown_content', [self::class, 'productDetails'], 10, 2);
    }

    /**
     * What can be put in the cart from the product's page, keyed by what tells
     * it apart: '' for a simple product, a variation's attributes, a grouped
     * product's child. Only what can go in as it is: in stock, and for a
     * variation, with no "any" attribute left to choose.
     *
     * @return array<string, \WC_Product>
     */
    protected static function cartItems(\WC_Product $product): array
    {
        if (! self::sells()) {
            return [];
        }

        $buyable = fn ($item) => $item instanceof \WC_Product && $item->is_purchasable() && $item->is_in_stock();
        $items = [];

        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $id) {
                $variation = wc_get_product($id);
                if ($variation instanceof \WC_Product_Variation && $buyable($variation) && ! in_array('', $variation->get_variation_attributes(), true)) {
                    $items[Format::text(wc_get_formatted_variation($variation, true))] = $variation;
                }
            }
        } elseif ($product->is_type('grouped')) {
            foreach ($product->get_children() as $id) {
                $child = wc_get_product($id);
                if ($buyable($child) && $child->supports('ajax_add_to_cart')) {
                    $items[Format::text($child->get_name())] = $child;
                }
            }
        } elseif ($buyable($product) && $product->supports('ajax_add_to_cart')) {
            $items[''] = $product;
        }

        return $items;
    }

    /**
     * The price the shop displays (with or without tax, as it is set up), ''
     * for a product sold on quote.
     */
    protected static function displayPrice(\WC_Product $product): string
    {
        return $product->get_price() === '' ? '' : (string) wc_format_decimal(wc_get_price_to_display($product), wc_get_price_decimals());
    }

    public static function isActive(): bool
    {
        return function_exists('WC') || class_exists('WooCommerce', false);
    }

    /**
     * Stock status in Open Graph's words.
     */
    public static function availabilityText(\WC_Product $product): string
    {
        return self::availability($product);
    }

    /**
     * Stock status in Open Graph's words.
     */
    protected static function availability(\WC_Product $product): string
    {
        return match ($product->get_stock_status()) {
            'instock' => 'in stock',
            'outofstock' => 'out of stock',
            'onbackorder' => 'available for order',
            default => '',
        };
    }

    /**
     * A listing's add-to-cart buttons, one per product; the product's own
     * markdown has its links in the frontmatter.
     */
    public static function clean(Element $main): void
    {
        Html::remove($main, 'a.add_to_cart_button');
    }

    /**
     * What a visitor can do with a product, and on what terms -- the part an
     * assistant needs and cannot infer from a list of links.
     */
    public static function commerceSentence(): string
    {
        if (! self::sells()) {
            return '';
        }

        $sentence = sprintf(
            wc_prices_include_tax()
                /* translators: %s: currency code, e.g. EUR */
                ? __('Products can be bought online. Prices are in %s and include VAT.', 'gds-llms')
                /* translators: %s: currency code, e.g. EUR */
                : __('Products can be bought online. Prices are in %s and exclude VAT.', 'gds-llms'),
            get_woocommerce_currency(),
        ).' '.__('A product\'s markdown has the links that put it in the cart in the `add_to_cart` field of its frontmatter; add `&quantity=2` to a link to buy more than one, up to its `max_quantity` where it has one.', 'gds-llms');

        $ucp = self::ucpSentence();

        return $sentence.($ucp !== '' ? ' '.$ucp : '');
    }

    /**
     * WooCommerce's public, agent-facing shopping protocol, when the merchant
     * has enabled it. Payment still belongs to the shop's normal checkout.
     */
    public static function ucpSentence(): string
    {
        if (! class_exists(FeaturesUtil::class) || ! FeaturesUtil::feature_is_enabled('ucp')) {
            return '';
        }

        return sprintf(
            /* translators: %s: the store's Universal Commerce Protocol profile URL */
            __('AI assistants can search products and build a guest cart through the [Universal Commerce Protocol profile](%s); the shopper completes checkout on this store.', 'gds-llms'),
            Format::linkUrl(home_url('/.well-known/ucp')),
        );
    }

    /**
     * The cart, the checkout and the account pages: what they show belongs to
     * the visitor's session, and a reader has nothing to take from them.
     */
    public static function isShopperPage(): bool
    {
        return function_exists('is_cart') && (is_cart() || is_checkout() || is_account_page());
    }

    /**
     * Whether the shop takes orders. WooCommerce also runs product catalogues,
     * often with prices imported from an ERP, that have no cart or checkout
     * to buy them through.
     */
    public static function sells(): bool
    {
        if (! function_exists('WC')) {
            return false;
        }

        foreach (['cart', 'checkout'] as $page) {
            $id = wc_get_page_id($page);

            if ($id <= 0 || get_post_status($id) !== 'publish') {
                return false;
            }
        }

        return true;
    }

    /**
     * A product's price as the shop displays it (with or without tax, as it
     * is set up) for a listing line: "129,00 €", or WooCommerce's own range
     * for a variable product. '' for anything else, and for a product sold on
     * quote.
     *
     * Built from WooCommerce's formatters rather than get_price_html(), whose
     * sale markup adds "Original price was: … Current price is: …" for screen
     * readers.
     */
    public static function priceText(WP_Post $post): string
    {
        if ($post->post_type !== 'product' || ! function_exists('wc_get_product') || ! ($product = wc_get_product($post)) || $product->get_price() === '') {
            return '';
        }

        if ($product instanceof \WC_Product_Variable) {
            $min = (string) $product->get_variation_price('min', true);
            $max = (string) $product->get_variation_price('max', true);

            return Format::text($min === $max ? wc_price((float) $min) : wc_format_price_range($min, $max));
        }

        return Format::text(wc_price(wc_get_price_to_display($product)));
    }

    /**
     * What WooCommerce shows on a product page outside the post content: the
     * short description above it, and below it the product's categories and
     * the visible attributes ("Material: Bronze") of the Additional
     * information tab. Unhook it to drop or replace them.
     */
    public static function productDetails(string $content, WP_Post $post): string
    {
        if ($post->post_type !== 'product' || ! function_exists('wc_get_product') || ! ($product = wc_get_product($post))) {
            return $content;
        }

        if ($post->post_excerpt !== '') {
            $content = apply_filters('woocommerce_short_description', $post->post_excerpt).$content;
        }

        $items = '';
        $categories = wc_get_product_category_list($product->get_id(), ', ');
        if ($categories !== '') {
            $label = _n('Category:', 'Categories:', count($product->get_category_ids()), 'woocommerce');
            $items .= sprintf('<li><strong>%s:</strong> %s</li>', esc_html(rtrim($label, ' :')), $categories);
        }

        foreach ($product->get_attributes() as $attribute) {
            $value = $attribute->get_visible() ? $product->get_attribute($attribute->get_name()) : '';

            if ($value !== '') {
                $items .= sprintf('<li><strong>%s:</strong> %s</li>', esc_html(wc_attribute_label($attribute->get_name(), $product)), esc_html($value));
            }
        }

        return $items ? $content.sprintf('<h2>%s</h2><ul>%s</ul>', esc_html__('Additional information', 'woocommerce'), $items) : $content;
    }

    /**
     * Open Graph's product tags for a product: the price the shop displays
     * (with or without tax, as it is set up), its currency, stock status and
     * SKU. A product with no price -- sold on quote -- has none, and anything
     * that is not a product has no tags at all. Then the gallery's images,
     * and what puts the product in the cart: each link, with how many of it
     * can be bought where the shop limits it (the quantity field's own max).
     */
    public static function productMeta(WP_Post $post): string
    {
        if ($post->post_type !== 'product' || ! function_exists('wc_get_product') || ! ($product = wc_get_product($post))) {
            return '';
        }

        $tags = [
            'product:price:amount' => self::displayPrice($product),
            'product:price:currency' => $product->get_price() === '' ? '' : get_woocommerce_currency(),
            'product:availability' => self::availability($product),
            'product:retailer_item_id' => $product->get_sku(),
        ];

        $head = '';
        foreach (array_filter($tags, fn ($value) => $value !== '') as $property => $value) {
            $head .= sprintf('<meta property="%s" content="%s">', esc_attr($property), esc_attr((string) $value));
        }

        foreach ($product->get_gallery_image_ids() as $id) {
            if ($url = wp_get_attachment_image_url((int) $id, 'full')) {
                $head .= sprintf('<meta name="gds-llms:image" content="%s">', esc_url($url));
            }
        }

        // On the permalink, as add_to_cart_url() would build them on the
        // markdown URL being served.
        foreach (self::cartItems($product) as $label => $item) {
            $max = $item->get_max_purchase_quantity();
            $head .= sprintf(
                '<meta name="gds-llms:add-to-cart" content="%s" data-label="%s" data-price="%s" data-availability="%s" data-max-quantity="%s">',
                esc_url(add_query_arg('add-to-cart', $item->get_id(), $product->get_permalink())),
                esc_attr((string) $label),
                esc_attr(self::displayPrice($item)),
                esc_attr(self::availability($item)),
                $max > 0 ? $max : '',
            );
        }

        return $head;
    }
}

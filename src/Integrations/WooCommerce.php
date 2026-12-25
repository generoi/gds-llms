<?php

namespace GeneroWP\Llms\Integrations;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Dom\Element;
use GeneroWP\Llms\Format;
use GeneroWP\Llms\Markdown\Html;
use GeneroWP\Llms\Search\Filter;
use GeneroWP\Llms\Search\FilterContract;
use GeneroWP\Llms\Search\Provider;
use GeneroWP\Llms\Search\Request;
use GeneroWP\Llms\Search\Result;
use GeneroWP\Llms\Search\WordPressProvider;
use WP_Post;

class WooCommerce
{
    public static function register(): void
    {
        add_action('gds/llms/markdown_dom', [self::class, 'clean']);
        add_filter('gds/llms/markdown_content', [self::class, 'productDetails'], 10, 2);
        add_filter('gds/llms/search_filters', [self::class, 'searchFilters'], 10, 2);
        add_filter('gds/llms/search_sorts', [self::class, 'searchSorts'], 10, 2);
        add_filter('gds/llms/search_query_args', [self::class, 'searchQueryArgs'], 10, 3);
        add_filter('gds/llms/search_post_visible', [self::class, 'searchPostVisible'], 10, 3);
        add_filter('gds/llms/search_result', [self::class, 'searchResult'], 10, 2);
        add_filter('posts_clauses', [self::class, 'applyLookupTableClauses'], 10, 2);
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
            $childIds = array_map('intval', $product->get_children());
            if ($childIds !== []) {
                _prime_post_caches($childIds, false, true);
            }
            foreach ($childIds as $id) {
                $variation = wc_get_product($id);
                if ($variation instanceof \WC_Product_Variation && $buyable($variation) && ! in_array('', $variation->get_variation_attributes(), true)) {
                    $items[Format::text(wc_get_formatted_variation($variation, true))] = $variation;
                }
            }
        } elseif ($product->is_type('grouped')) {
            $childIds = array_map('intval', $product->get_children());
            if ($childIds !== []) {
                _prime_post_caches($childIds, false, true);
            }
            foreach ($childIds as $id) {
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
     * Whether WooCommerce's Universal Commerce Protocol feature is enabled.
     */
    public static function isUcpEnabled(): bool
    {
        return class_exists(FeaturesUtil::class) && FeaturesUtil::feature_is_enabled('ucp');
    }

    /**
     * Whether WooCommerce UCP checkout sessions are served (guest checkout
     * enabled, matching WooCommerce's `Ucp\Utils::is_checkout_enabled()`).
     */
    protected static function isUcpCheckoutEnabled(): bool
    {
        if (! self::isUcpEnabled()) {
            return false;
        }

        if (function_exists('WC')) {
            return ! WC()->checkout()->is_registration_required();
        }

        return get_option('woocommerce_enable_guest_checkout', 'yes') === 'yes';
    }

    /**
     * WooCommerce's public, agent-facing shopping protocol, when the merchant
     * has enabled it. Payment still belongs to the shop's normal checkout.
     */
    public static function ucpSentence(): string
    {
        if (! self::isUcpEnabled()) {
            return '';
        }

        $profileUrl = Format::linkUrl(home_url('/.well-known/ucp'));

        if (self::isUcpCheckoutEnabled()) {
            return sprintf(
                /* translators: %s: the store's Universal Commerce Protocol profile URL */
                __('AI assistants can search products, build a guest cart, and create checkout sessions through the [Universal Commerce Protocol profile](%s); the shopper completes checkout on this store.', 'gds-llms'),
                $profileUrl,
            );
        }

        return sprintf(
            /* translators: %s: the store's Universal Commerce Protocol profile URL */
            __('AI assistants can search products and build a guest cart through the [Universal Commerce Protocol profile](%s); the shopper completes checkout on this store.', 'gds-llms'),
            $profileUrl,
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
     * Whether the shop takes orders. WooCommerce also runs product catalogues
     * that have no cart or checkout to buy them through, or still have
     * published default cart/checkout pages even when purchasing is disabled.
     */
    public static function sells(): bool
    {
        $sells = false;

        if (function_exists('WC')) {
            $sells = true;
            foreach (['cart', 'checkout'] as $page) {
                $id = wc_get_page_id($page);

                if ($id <= 0 || get_post_status($id) !== 'publish') {
                    $sells = false;
                    break;
                }
            }
        }

        /**
         * Whether the WooCommerce store sells online (has cart/checkout).
         * Return false on WooCommerce product catalogues that still have
         * published default cart/checkout pages.
         *
         * @param  bool  $sells
         */
        return (bool) apply_filters('gds/llms/woocommerce_sells', $sells);
    }

    /**
     * Whether commerce-only search filters and sorts (price, stock, sale,
     * popularity, rating) should be registered for products.
     */
    protected static function showsCommerceSearch(): bool
    {
        if (self::isActive()) {
            return self::sells();
        }

        return (bool) apply_filters('gds/llms/woocommerce_sells', true);
    }

    /**
     * Whether WooCommerce product review ratings are enabled.
     */
    protected static function ratingsEnabled(): bool
    {
        if (function_exists('wc_review_ratings_enabled')) {
            return (bool) wc_review_ratings_enabled();
        }

        return get_option('woocommerce_enable_reviews', 'yes') === 'yes'
            && get_option('woocommerce_enable_review_rating', 'yes') === 'yes';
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
        if ($post->post_type !== 'product' || ! self::isActive() || ! self::sells() || ! ($product = wc_get_product($post))) {
            return '';
        }

        return self::priceTextForProduct($product);
    }

    /**
     * Format a loaded product's display price without re-fetching the product.
     */
    protected static function priceTextForProduct(\WC_Product $product): string
    {
        if ($product->get_price() === '') {
            return '';
        }

        if ($product instanceof \WC_Product_Variable) {
            $min = (string) $product->get_variation_price('min', true);
            $max = (string) $product->get_variation_price('max', true);

            // Not wc_format_price_range(), which adds "Price range: … through
            // …" for screen readers, and the text would say it twice.
            return Format::text($min === $max
                ? wc_price((float) $min)
                : wc_price((float) $min).' – '.wc_price((float) $max));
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
        if ($post->post_type !== 'product' || ! self::isActive() || ! ($product = wc_get_product($post))) {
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
        if ($post->post_type !== 'product' || ! self::isActive() || ! ($product = wc_get_product($post))) {
            return '';
        }

        $sells = self::sells();

        $tags = [
            'product:price:amount' => $sells ? self::displayPrice($product) : '',
            'product:price:currency' => $sells && $product->get_price() !== '' ? get_woocommerce_currency() : '',
            'product:availability' => $sells ? self::availability($product) : '',
            'product:retailer_item_id' => $product->get_sku(),
        ];

        $head = '';
        foreach (array_filter($tags, fn ($value) => $value !== '') as $property => $value) {
            $head .= sprintf('<meta property="%s" content="%s">', esc_attr($property), esc_attr((string) $value));
        }

        $galleryIds = array_map('intval', $product->get_gallery_image_ids());
        if ($galleryIds !== []) {
            _prime_post_caches($galleryIds, false, true);
        }
        foreach ($galleryIds as $id) {
            if ($url = wp_get_attachment_image_url($id, 'full')) {
                $head .= sprintf('<meta name="gds-llms:image" content="%s">', esc_url($url));
            }
        }

        $ucpEnabled = $sells && self::isUcpEnabled();
        if ($ucpEnabled) {
            $head .= sprintf('<meta name="gds-llms:ucp" content="%s">', esc_url(home_url('/.well-known/ucp')));
        }

        // On the permalink, as add_to_cart_url() would build them on the
        // markdown URL being served.
        foreach (self::cartItems($product) as $label => $item) {
            $max = $item->get_max_purchase_quantity();
            $head .= sprintf(
                '<meta name="gds-llms:add-to-cart" content="%s" data-label="%s" data-price="%s" data-availability="%s" data-max-quantity="%s"%s>',
                esc_url(add_query_arg('add-to-cart', $item->get_id(), $product->get_permalink())),
                esc_attr((string) $label),
                esc_attr(self::displayPrice($item)),
                esc_attr(self::availability($item)),
                $max > 0 ? $max : '',
                $ucpEnabled ? sprintf(' data-item-id="%d"', $item->get_id()) : '',
            );
        }

        return $head;
    }

    /**
     * Register WooCommerce product filters on WP_Query-backed search providers
     * (WordPressProvider, RelevanssiProvider, WooCommerceProvider) when products
     * are searchable.
     *
     * @param  FilterContract[]  $filters
     * @return FilterContract[]
     */
    public static function searchFilters(array $filters, Provider $provider): array
    {
        if (! self::hasSearchableProducts($provider)) {
            return $filters;
        }

        if (taxonomy_exists('product_cat')) {
            $filters[] = Filter::taxonomy(
                taxonomy: 'product_cat',
                label: 'Product category',
                description: 'Filter products by category slug',
                postTypes: ['product'],
            );
        }

        if (taxonomy_exists('product_tag')) {
            $filters[] = Filter::taxonomy(
                taxonomy: 'product_tag',
                label: 'Product tag',
                description: 'Filter products by tag slug',
                postTypes: ['product'],
            );
        }

        if (taxonomy_exists('product_brand')) {
            $filters[] = Filter::taxonomy(
                taxonomy: 'product_brand',
                label: 'Product brand',
                description: 'Filter products by brand slug',
                postTypes: ['product'],
            );
        }

        $filters[] = Filter::string(
            name: 'sku',
            label: 'SKU',
            multiple: false,
            description: 'Filter products by SKU',
            apply: static function (array $args, mixed $value): array {
                $sku = trim((string) $value);

                if (self::isActive()) {
                    $exactId = self::resolveProductId((int) wc_get_product_id_by_sku($sku));
                    if ($exactId > 0) {
                        return self::intersectPostIn($args, [$exactId]);
                    }
                }

                if (self::canUseLookupTable($args)) {
                    return self::addLookupConstraint($args, 'sku', $sku);
                }

                // Resolve variation SKUs to their parent product when lookup table is unavailable.
                $variationIds = get_posts([
                    'post_type' => 'product_variation',
                    'post_status' => 'publish',
                    'fields' => 'ids',
                    'posts_per_page' => 20,
                    'no_found_rows' => true,
                    'meta_query' => [
                        ['key' => '_sku', 'value' => $sku, 'compare' => '='],
                    ],
                ]);
                $parentIds = array_values(array_unique(array_filter(array_map(
                    static fn (int $id): int => self::resolveProductId($id),
                    array_map('intval', $variationIds),
                ))));
                if ($parentIds !== []) {
                    return self::intersectPostIn($args, $parentIds);
                }

                // Exact match on wp_postmeta avoids unindexed leading-wildcard LIKE '%...%' scans.
                $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                $metaQuery[] = [
                    'key' => '_sku',
                    'value' => $sku,
                    'compare' => '=',
                ];
                $args['meta_query'] = $metaQuery;

                return $args;
            },
            postTypes: ['product'],
        );

        if (self::showsCommerceSearch()) {
            $filters[] = Filter::number(
                name: 'min_price',
                label: 'Minimum price',
                description: 'Minimum product price',
                apply: static function (array $args, float $value): array {
                    if (self::canUseLookupTable($args)) {
                        return self::addLookupConstraint($args, 'min_price', $value);
                    }

                    $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                    $metaQuery[] = [
                        'key' => '_price',
                        'value' => $value,
                        'compare' => '>=',
                        'type' => 'DECIMAL(10,2)',
                    ];
                    $args['meta_query'] = $metaQuery;

                    return $args;
                },
                postTypes: ['product'],
            );

            $filters[] = Filter::number(
                name: 'max_price',
                label: 'Maximum price',
                description: 'Maximum product price',
                apply: static function (array $args, float $value): array {
                    if (self::canUseLookupTable($args)) {
                        return self::addLookupConstraint($args, 'max_price', $value);
                    }

                    $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                    $metaQuery[] = [
                        'key' => '_price',
                        'value' => $value,
                        'compare' => '<=',
                        'type' => 'DECIMAL(10,2)',
                    ];
                    $args['meta_query'] = $metaQuery;

                    return $args;
                },
                postTypes: ['product'],
            );

            $filters[] = Filter::boolean(
                name: 'in_stock',
                label: 'In stock',
                description: 'Only products in stock',
                apply: static function (array $args, bool $value): array {
                    if (self::canUseLookupTable($args)) {
                        return self::addLookupConstraint($args, 'in_stock', $value);
                    }

                    $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                    $metaQuery[] = $value
                        ? [
                            'key' => '_stock_status',
                            'value' => ['instock', 'onbackorder'],
                            'compare' => 'IN',
                        ]
                        : [
                            'key' => '_stock_status',
                            'value' => 'outofstock',
                            'compare' => '=',
                        ];
                    $args['meta_query'] = $metaQuery;

                    return $args;
                },
                postTypes: ['product'],
            );

            $filters[] = Filter::boolean(
                name: 'on_sale',
                label: 'On sale',
                description: 'Only products currently on sale',
                apply: static function (array $args, bool $value): array {
                    if (self::canUseLookupTable($args)) {
                        return self::addLookupConstraint($args, 'on_sale', $value);
                    }

                    if (self::isActive() && function_exists('wc_get_product_ids_on_sale')) {
                        $saleIds = array_values(array_unique(array_filter(array_map(
                            static fn (int $id): int => self::resolveProductId($id),
                            array_map('intval', wc_get_product_ids_on_sale()),
                        ))));

                        if ($value) {
                            return self::intersectPostIn($args, $saleIds);
                        }

                        if ($saleIds !== []) {
                            $existing = isset($args['post__not_in']) && is_array($args['post__not_in']) ? array_map('intval', $args['post__not_in']) : [];
                            $args['post__not_in'] = array_values(array_unique([...$existing, ...$saleIds]));
                        }

                        return $args;
                    }

                    $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                    $metaQuery[] = $value
                        ? ['key' => '_sale_price', 'value' => 0, 'compare' => '>', 'type' => 'DECIMAL(10,2)']
                        : [
                            'relation' => 'OR',
                            ['key' => '_sale_price', 'compare' => 'NOT EXISTS'],
                            ['key' => '_sale_price', 'value' => '', 'compare' => '='],
                        ];
                    $args['meta_query'] = $metaQuery;

                    return $args;
                },
                postTypes: ['product'],
            );
        }

        if (taxonomy_exists('product_visibility')) {
            $filters[] = Filter::boolean(
                name: 'featured',
                label: 'Featured',
                description: 'Only featured products',
                apply: static function (array $args, bool $value): array {
                    $taxQuery = isset($args['tax_query']) && is_array($args['tax_query']) ? $args['tax_query'] : [];
                    $termIds = self::isActive() ? wc_get_product_visibility_term_ids() : [];

                    $taxQuery[] = isset($termIds['featured'])
                        ? [
                            'taxonomy' => 'product_visibility',
                            'field' => 'term_taxonomy_id',
                            'terms' => [(int) $termIds['featured']],
                            'operator' => $value ? 'IN' : 'NOT IN',
                        ]
                        : [
                            'taxonomy' => 'product_visibility',
                            'field' => 'name',
                            'terms' => ['featured'],
                            'operator' => $value ? 'IN' : 'NOT IN',
                        ];
                    $args['tax_query'] = $taxQuery;

                    return $args;
                },
                postTypes: ['product'],
            );
        }

        if (self::showsCommerceSearch() && self::ratingsEnabled()) {
            $filters[] = Filter::number(
                name: 'min_rating',
                label: 'Minimum rating',
                description: 'Minimum average product rating (1–5)',
                apply: static function (array $args, float $value): array {
                    if (self::canUseLookupTable($args)) {
                        return self::addLookupConstraint($args, 'min_rating', $value);
                    }

                    $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                    $metaQuery[] = [
                        'key' => '_wc_average_rating',
                        'value' => $value,
                        'compare' => '>=',
                        'type' => 'DECIMAL(3,2)',
                    ];
                    $args['meta_query'] = $metaQuery;

                    return $args;
                },
                postTypes: ['product'],
            );
        }

        foreach (self::attributeTaxonomies() as $taxonomy => $label) {
            if (taxonomy_exists($taxonomy)) {
                $filters[] = Filter::taxonomy(
                    taxonomy: $taxonomy,
                    param: $taxonomy,
                    label: $label,
                    description: sprintf('Filter products by %s attribute slug', strtolower($label)),
                    postTypes: ['product'],
                );
            }
        }

        return $filters;
    }

    /**
     * Add WooCommerce catalog sort keys when products are searchable.
     *
     * @param  string[]  $sorts
     * @return string[]
     */
    public static function searchSorts(array $sorts, Provider $provider): array
    {
        if (! self::hasSearchableProducts($provider) || ! self::showsCommerceSearch()) {
            return $sorts;
        }

        $commerceSorts = ['price_asc', 'price_desc', 'popularity'];
        if (self::ratingsEnabled()) {
            $commerceSorts[] = 'rating';
        }

        return [...$sorts, ...$commerceSorts];
    }

    /**
     * Apply WooCommerce catalog visibility, hide-out-of-stock setting and
     * product sort ordering to WP_Query args.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public static function searchQueryArgs(array $args, Request $request, Provider $provider): array
    {
        if ($provider instanceof WordPressProvider) {
            $args = self::applyProductSort($args, $request);
        }

        return self::applyCatalogVisibility($args, $request);
    }

    /**
     * Defense-in-depth visibility check for products returned by any provider
     * (including FacetWP named templates or custom providers).
     */
    public static function searchPostVisible(bool $visible, WP_Post $post, ?Request $request = null): bool
    {
        if (! $visible || $post->post_type !== 'product' || ! taxonomy_exists('product_visibility')) {
            return $visible;
        }

        $terms = get_the_terms($post, 'product_visibility');
        if (! is_array($terms) || $terms === []) {
            return true;
        }

        $names = array_map(static fn (\WP_Term $term): string => $term->name, $terms);

        if ($request !== null) {
            $hiddenTerm = $request->query !== '' ? 'exclude-from-search' : 'exclude-from-catalog';
            if (in_array($hiddenTerm, $names, true)) {
                return false;
            }

            if (
                get_option('woocommerce_hide_out_of_stock_items') === 'yes'
                && $request->filter('in_stock') !== false
                && in_array('outofstock', $names, true)
            ) {
                return false;
            }

            return true;
        }

        if (in_array('exclude-from-search', $names, true) && in_array('exclude-from-catalog', $names, true)) {
            return false;
        }

        if (get_option('woocommerce_hide_out_of_stock_items') === 'yes' && in_array('outofstock', $names, true)) {
            return false;
        }

        return true;
    }

    /**
     * Resolve a `product_variation` ID to its parent `product` ID, or pass
     * non-variation product IDs through unchanged.
     */
    public static function resolveProductId(int $id): int
    {
        if ($id <= 0) {
            return 0;
        }

        if (get_post_type($id) === 'product_variation') {
            $parentId = (int) wp_get_post_parent_id($id);

            return $parentId > 0 ? $parentId : 0;
        }

        return $id;
    }

    /**
     * Attach product price, availability and SKU badges to search results
     * (loading the WC_Product once per result).
     */
    public static function searchResult(Result $result, WP_Post $post): Result
    {
        if ($post->post_type !== 'product' || ! self::isActive() || ! ($product = wc_get_product($post))) {
            return $result;
        }

        $meta = $result->meta;
        if (self::sells()) {
            if (($price = self::priceTextForProduct($product)) !== '') {
                $meta['price'] = $price;
            }
            if (($availability = self::availabilityText($product)) !== '') {
                $meta['availability'] = $availability;
            }
        }
        if (($sku = (string) $product->get_sku()) !== '') {
            $meta['sku'] = 'SKU: '.$sku;
        }

        return $meta !== $result->meta ? $result->with(meta: $meta) : $result;
    }

    /**
     * Global WooCommerce product attribute taxonomies (`pa_*` => label) opted
     * into by the site via `gds/llms/search_woocommerce_attributes`.
     *
     * Opt-in by default: ERP-backed stores routinely register hundreds of
     * technical spec attributes (`pa_*`) that would bloat discovery metadata
     * and usage docs if all were exposed automatically.
     *
     * @return array<string, string>
     */
    protected static function attributeTaxonomies(): array
    {
        /**
         * Global WooCommerce product attribute taxonomies (`pa_*` => label)
         * exposed as filters on /.well-known/search.
         *
         * @param  array<string, string>  $attributes
         */
        return apply_filters('gds/llms/search_woocommerce_attributes', []);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected static function applyProductSort(array $args, Request $request): array
    {
        $sort = $request->sort;

        if (! in_array($sort, ['price_asc', 'price_desc', 'popularity', 'rating'], true)) {
            return $args;
        }

        $args = self::restrictToProducts($args);
        if (! in_array('product', (array) ($args['post_type'] ?? []), true)) {
            return $args;
        }

        if (self::canUseLookupTable($args)) {
            return self::addLookupConstraint($args, 'sort', $sort);
        }

        return match ($sort) {
            'price_asc' => array_merge($args, ['meta_key' => '_price', 'orderby' => 'meta_value_num', 'order' => 'ASC']),
            'price_desc' => array_merge($args, ['meta_key' => '_price', 'orderby' => 'meta_value_num', 'order' => 'DESC']),
            'popularity' => array_merge($args, ['meta_key' => 'total_sales', 'orderby' => 'meta_value_num', 'order' => 'DESC']),
            'rating' => array_merge($args, ['meta_key' => '_wc_average_rating', 'orderby' => 'meta_value_num', 'order' => 'DESC']),
        };
    }

    /**
     * Apply a single scoped INNER JOIN on `wc_product_meta_lookup` for product
     * filters and sorts, replacing multiple unindexed `wp_postmeta` joins and
     * avoiding global `WC()->query->get_catalog_ordering_args()` hook leaks.
     *
     * @param  array{where: string, groupby: string, join: string, orderby: string, distinct: string, fields: string, limits: string}  $clauses
     * @return array{where: string, groupby: string, join: string, orderby: string, distinct: string, fields: string, limits: string}
     */
    public static function applyLookupTableClauses(array $clauses, \WP_Query $query): array
    {
        $lookup = $query->get('gds_llms_wc_lookup');
        if (! is_array($lookup) || $lookup === []) {
            return $clauses;
        }

        global $wpdb;

        $table = $wpdb->prefix.'wc_product_meta_lookup';
        if (! str_contains($clauses['join'], 'gds_wc_lookup')) {
            $clauses['join'] .= " INNER JOIN {$table} AS gds_wc_lookup ON {$wpdb->posts}.ID = gds_wc_lookup.product_id";
        }

        if (isset($lookup['min_price'])) {
            $clauses['where'] .= $wpdb->prepare(' AND gds_wc_lookup.max_price >= %f', (float) $lookup['min_price']);
        }

        if (isset($lookup['max_price'])) {
            $clauses['where'] .= $wpdb->prepare(' AND gds_wc_lookup.min_price <= %f', (float) $lookup['max_price']);
        }

        if (array_key_exists('in_stock', $lookup)) {
            $clauses['where'] .= $lookup['in_stock']
                ? $wpdb->prepare(' AND gds_wc_lookup.stock_status IN (%s, %s)', 'instock', 'onbackorder')
                : $wpdb->prepare(' AND gds_wc_lookup.stock_status = %s', 'outofstock');
        }

        if (array_key_exists('on_sale', $lookup)) {
            $clauses['where'] .= $wpdb->prepare(' AND gds_wc_lookup.onsale = %d', $lookup['on_sale'] ? 1 : 0);
        }

        if (isset($lookup['min_rating'])) {
            $clauses['where'] .= $wpdb->prepare(' AND gds_wc_lookup.average_rating >= %f', (float) $lookup['min_rating']);
        }

        if (isset($lookup['sku']) && is_string($lookup['sku']) && $lookup['sku'] !== '') {
            // Prefix LIKE uses the `sku` index on wc_product_meta_lookup.
            $clauses['where'] .= $wpdb->prepare(' AND gds_wc_lookup.sku LIKE %s', $wpdb->esc_like($lookup['sku']).'%');
        }

        if (isset($lookup['sort'])) {
            $orderClause = match ($lookup['sort']) {
                'price_asc' => "gds_wc_lookup.min_price ASC, {$wpdb->posts}.ID ASC",
                'price_desc' => "gds_wc_lookup.max_price DESC, {$wpdb->posts}.ID DESC",
                'popularity' => "gds_wc_lookup.total_sales DESC, {$wpdb->posts}.ID DESC",
                'rating' => "gds_wc_lookup.average_rating DESC, gds_wc_lookup.rating_count DESC, {$wpdb->posts}.ID DESC",
                default => '',
            };
            if ($orderClause !== '') {
                $clauses['orderby'] = $orderClause;
            }
        }

        return $clauses;
    }

    /**
     * Whether `wp_wc_product_meta_lookup` can be used for this query.
     *
     * Relevanssi does not execute WordPress' `posts_clauses`, so keyword queries
     * handled by Relevanssi keep standard `meta_query` / `meta_key` args.
     *
     * @param  array<string, mixed>  $args
     */
    protected static function canUseLookupTable(array $args): bool
    {
        if (! empty($args['s']) && Relevanssi::isActive()) {
            return false;
        }

        return self::hasLookupTable();
    }

    public static function hasLookupTable(): bool
    {
        if (! self::isActive()) {
            return false;
        }

        global $wpdb;

        return in_array('wc_product_meta_lookup', $wpdb->tables, true);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected static function addLookupConstraint(array $args, string $key, mixed $value): array
    {
        $lookup = isset($args['gds_llms_wc_lookup']) && is_array($args['gds_llms_wc_lookup']) ? $args['gds_llms_wc_lookup'] : [];
        $lookup[$key] = $value;
        $args['gds_llms_wc_lookup'] = $lookup;

        return $args;
    }

    /**
     * Exclude hidden/excluded-from-search products and (when configured in
     * WooCommerce settings) out-of-stock products, without dropping non-product
     * post types in mixed queries.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected static function applyCatalogVisibility(array $args, Request $request): array
    {
        $postTypes = (array) ($args['post_type'] ?? []);
        $includesProducts = in_array('product', $postTypes, true) || in_array('any', $postTypes, true);
        if (! $includesProducts || ! taxonomy_exists('product_visibility')) {
            return $args;
        }

        $excludedNames = [$request->query !== '' ? 'exclude-from-search' : 'exclude-from-catalog'];

        if (
            get_option('woocommerce_hide_out_of_stock_items') === 'yes'
            && $request->filter('in_stock') !== false
        ) {
            $excludedNames[] = 'outofstock';
        }

        $taxQuery = isset($args['tax_query']) && is_array($args['tax_query']) ? $args['tax_query'] : [];
        $termIds = self::isActive() ? wc_get_product_visibility_term_ids() : [];
        $resolvedIds = [];
        foreach ($excludedNames as $name) {
            if (isset($termIds[$name])) {
                $resolvedIds[] = (int) $termIds[$name];
            }
        }

        $clause = count($resolvedIds) === count($excludedNames)
            ? [
                'taxonomy' => 'product_visibility',
                'field' => 'term_taxonomy_id',
                'terms' => $resolvedIds,
                'operator' => 'NOT IN',
            ]
            : [
                'taxonomy' => 'product_visibility',
                'field' => 'name',
                'terms' => $excludedNames,
                'operator' => 'NOT IN',
            ];

        if (strtoupper((string) ($taxQuery['relation'] ?? '')) === 'OR') {
            $args['tax_query'] = [
                'relation' => 'AND',
                $clause,
                $taxQuery,
            ];
        } else {
            $taxQuery[] = $clause;
            $args['tax_query'] = $taxQuery;
        }

        return $args;
    }

    protected static function hasSearchableProducts(Provider $provider): bool
    {
        if (! $provider instanceof WordPressProvider) {
            return false;
        }

        return in_array('product', $provider->searchablePostTypes(), true)
            && (self::isActive() || taxonomy_exists('product_cat') || taxonomy_exists('product_visibility'));
    }

    /**
     * Narrow post_type to `product` when a product-specific filter or sort is used.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected static function restrictToProducts(array $args): array
    {
        $types = (array) ($args['post_type'] ?? []);
        if ($types === [] || in_array('product', $types, true)) {
            $args['post_type'] = ['product'];
        }

        return $args;
    }

    /**
     * Intersect an existing `post__in` constraint with $ids (returning [0] when empty).
     *
     * @param  array<string, mixed>  $args
     * @param  int[]  $ids
     * @return array<string, mixed>
     */
    protected static function intersectPostIn(array $args, array $ids): array
    {
        if (isset($args['post__in']) && is_array($args['post__in']) && $args['post__in'] !== []) {
            $ids = array_values(array_intersect(array_map('intval', $args['post__in']), $ids));
        }

        $args['post__in'] = $ids !== [] ? $ids : [0];

        return $args;
    }
}

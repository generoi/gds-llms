<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Integrations\Polylang;
use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_Post;
use WP_Query;

/**
 * Core WordPress search provider backed by WP_Query.
 *
 * Respects public searchable post types, Yoast/Rank Math noindex, Polylang
 * language filtering, WooCommerce catalog visibility and out-of-stock rules,
 * and exposes built-in + site-registered filters.
 */
class WordPressProvider implements Provider
{
    /**
     * Public, viewable post types not excluded from search, without attachments.
     *
     * @return string[]
     */
    public static function postTypes(): array
    {
        $types = get_post_types(['public' => true, 'exclude_from_search' => false]);
        $types = array_values(array_filter($types, static fn (string $type) => $type !== 'attachment' && is_post_type_viewable($type)));

        /**
         * Post types searched by /.well-known/search.
         *
         * @param  string[]  $types
         */
        return array_values(apply_filters('gds/llms/search_post_types', $types));
    }

    public function supportsNaturalLanguage(): bool
    {
        return false;
    }

    /**
     * @return string[]
     */
    public function sorts(): array
    {
        $sorts = ['relevance', 'date'];

        if ($this->hasProducts()) {
            $sorts[] = 'price_asc';
            $sorts[] = 'price_desc';
        }

        return $sorts;
    }

    /**
     * @return Filter[]
     */
    public function filters(): array
    {
        $postTypes = self::postTypes();
        $filters = [];

        if ($postTypes !== []) {
            $filters[] = Filter::enum(
                name: 'type',
                label: 'Content type',
                values: $postTypes,
                multiple: true,
                description: 'Filter by content type',
                apply: static function (array $args, mixed $value): array {
                    $args['post_type'] = is_array($value) ? $value : [$value];

                    return $args;
                },
            );
        }

        if (in_array('post', $postTypes, true) && taxonomy_exists('category')) {
            $filters[] = Filter::taxonomy('category');
        }

        $filters[] = Filter::date(
            name: 'after',
            label: 'Published after',
            description: 'Published on or after YYYY-MM-DD',
            apply: static function (array $args, string $value): array {
                $dateQuery = isset($args['date_query']) && is_array($args['date_query']) ? $args['date_query'] : [];
                $dateQuery[] = ['after' => $value, 'inclusive' => true];
                $args['date_query'] = $dateQuery;

                return $args;
            },
        );

        $filters[] = Filter::date(
            name: 'before',
            label: 'Published before',
            description: 'Published on or before YYYY-MM-DD',
            apply: static function (array $args, string $value): array {
                $dateQuery = isset($args['date_query']) && is_array($args['date_query']) ? $args['date_query'] : [];
                $dateQuery[] = ['before' => $value, 'inclusive' => true];
                $args['date_query'] = $dateQuery;

                return $args;
            },
        );

        if ($this->hasProducts()) {
            if (taxonomy_exists('product_cat')) {
                $filters[] = Filter::taxonomy(
                    taxonomy: 'product_cat',
                    label: 'Product category',
                    description: 'Filter products by category slug',
                );
            }

            $filters[] = Filter::number(
                name: 'min_price',
                label: 'Minimum price',
                description: 'Minimum product price',
                apply: static function (array $args, float $value): array {
                    $args = self::restrictToProducts($args);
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
            );

            $filters[] = Filter::number(
                name: 'max_price',
                label: 'Maximum price',
                description: 'Maximum product price',
                apply: static function (array $args, float $value): array {
                    $args = self::restrictToProducts($args);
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
            );

            $filters[] = Filter::boolean(
                name: 'in_stock',
                label: 'In stock',
                description: 'Only products in stock',
                apply: static function (array $args, bool $value): array {
                    $args = self::restrictToProducts($args);
                    $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                    $metaQuery[] = [
                        'key' => '_stock_status',
                        'value' => $value ? 'instock' : 'outofstock',
                        'compare' => '=',
                    ];
                    $args['meta_query'] = $metaQuery;

                    return $args;
                },
            );
        }

        /**
         * Filters accepted by /.well-known/search.
         *
         * Sites can add custom Filter::taxonomy(), Filter::meta(), Filter::enum()
         * or drop built-in filters here.
         *
         * @param  Filter[]  $filters
         */
        return array_values(apply_filters('gds/llms/search_filters', $filters));
    }

    public function search(Request $request): Response
    {
        $args = $this->buildQueryArgs($request);
        $query = $this->executeQuery($args, $request);

        $rawPosts = array_values(array_filter($query->posts, static fn ($post) => $post instanceof WP_Post));
        $visible = [];
        $hiddenCount = 0;

        foreach ($rawPosts as $post) {
            if (Markdown::isNoindex($post)) {
                $hiddenCount++;

                continue;
            }
            $visible[] = $post;
        }

        $pagePosts = array_slice($visible, 0, $request->perPage);
        $results = array_map(fn (WP_Post $post) => $this->toResult($post, $request), $pagePosts);

        $found = max(count($visible), (int) $query->found_posts - $hiddenCount);
        $pages = $found > 0 ? (int) ceil($found / $request->perPage) : 1;

        return new Response(
            results: $results,
            total: $found,
            page: $request->page,
            pages: max(1, $pages),
        );
    }

    /**
     * Build WP_Query arguments for $request.
     *
     * @return array<string, mixed>
     */
    protected function buildQueryArgs(Request $request): array
    {
        // Ask for twice as many on page 1 so dropping noindex posts rarely leaves
        // the first page short. Subsequent pages keep exact SQL pagination.
        $fetchCount = $request->page === 1 ? $request->perPage * 2 : $request->perPage;

        $args = [
            'post_type' => self::postTypes(),
            'post_status' => 'publish',
            'posts_per_page' => $fetchCount,
            'paged' => $request->page,
            'no_found_rows' => false,
            'ignore_sticky_posts' => true,
        ];

        if ($request->query !== '') {
            $args['s'] = $request->query;
        }

        // '' is every language to Polylang, which otherwise searches the current one.
        if (Polylang::isActive()) {
            $args['lang'] = $request->language;
        }

        // Apply each active filter's query callback.
        foreach ($request->filters as $name => $value) {
            $definition = $request->filterDefinitions[$name] ?? null;
            if ($definition instanceof Filter) {
                $args = $definition->applyToQuery($args, $value);
            }
        }

        // Apply sorting.
        $args = $this->applySort($args, $request);

        // Enforce WooCommerce catalog visibility & hide-out-of-stock rules when
        // products can appear in the query.
        $args = $this->applyWooCommerceVisibility($args, $request);

        /**
         * WP_Query arguments for /.well-known/search before execution.
         *
         * @param  array<string, mixed>  $args
         * @param  Request  $request
         */
        return apply_filters('gds/llms/search_query_args', $args, $request);
    }

    /**
     * Execute the underlying WP_Query. Overridden by RelevanssiProvider.
     *
     * @param  array<string, mixed>  $args
     */
    protected function executeQuery(array $args, Request $request): WP_Query
    {
        return new WP_Query($args);
    }

    /**
     * Convert a matched WP_Post into a Result. Overridden by RelevanssiProvider
     * to supply Relevanssi's matched snippet and relevance score.
     */
    protected function toResult(WP_Post $post, Request $request): Result
    {
        return Result::fromPost($post);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function applySort(array $args, Request $request): array
    {
        $sort = $request->sort;

        if ($sort === 'date' || ($sort === '' && $request->query === '')) {
            $args['orderby'] = 'date';
            $args['order'] = 'DESC';
        } elseif ($sort === 'price_asc' || $sort === 'price_desc') {
            $args = self::restrictToProducts($args);
            $args['meta_key'] = '_price';
            $args['orderby'] = 'meta_value_num';
            $args['order'] = $sort === 'price_asc' ? 'ASC' : 'DESC';
        }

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
    protected function applyWooCommerceVisibility(array $args, Request $request): array
    {
        $postTypes = (array) ($args['post_type'] ?? []);
        if (! in_array('product', $postTypes, true) || ! taxonomy_exists('product_visibility')) {
            return $args;
        }

        $excluded = [$request->query !== '' ? 'exclude-from-search' : 'exclude-from-catalog'];

        if (
            get_option('woocommerce_hide_out_of_stock_items') === 'yes'
            && $request->filter('in_stock') !== false
        ) {
            $excluded[] = 'outofstock';
        }

        $taxQuery = isset($args['tax_query']) && is_array($args['tax_query']) ? $args['tax_query'] : [];
        $taxQuery[] = [
            'taxonomy' => 'product_visibility',
            'field' => 'name',
            'terms' => $excluded,
            'operator' => 'NOT IN',
        ];
        $args['tax_query'] = $taxQuery;

        return $args;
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

    protected function hasProducts(): bool
    {
        $postTypes = self::postTypes();

        return in_array('product', $postTypes, true)
            && (WooCommerce::isActive() || taxonomy_exists('product_cat') || taxonomy_exists('product_visibility'));
    }
}

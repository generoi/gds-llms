<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Integrations\Relevanssi;
use GeneroWP\Llms\Integrations\WooCommerce;
use WP_Post;
use WP_Query;

/**
 * Product-only WooCommerce search provider.
 *
 * Opt-in for stores whose /.well-known/search endpoint should search products
 * exclusively (e.g. matching a product-only storefront):
 *
 *   add_filter('gds/llms/search_provider', fn () => new WooCommerceProvider);
 *
 * Automatically inherits every WooCommerce filter, sort and visibility rule
 * registered by Integrations\WooCommerce, uses Relevanssi when active (avoiding
 * a WooCommerce-vs-Relevanssi conflict), and matches exact SKUs on `q` even
 * without Relevanssi.
 */
class WooCommerceProvider extends WordPressProvider
{
    public function __construct(protected bool $useRelevanssi = true) {}

    public function usesRelevanssi(): bool
    {
        return $this->useRelevanssi && Relevanssi::isActive();
    }

    /**
     * @return string[]
     */
    public function searchablePostTypes(): array
    {
        return ['product'];
    }

    /**
     * @param  array<string, mixed>  $args
     */
    protected function executeQuery(array $args, Request $request): WP_Query
    {
        if ($request->query !== '' && $this->usesRelevanssi()) {
            return RelevanssiProvider::runRelevanssiQuery($args);
        }

        // Exact SKU shortcut on core WP_Query: if `q` matches a product SKU
        // directly (and no post__in excludes it), query that product cleanly
        // through the same visibility, stock and filter constraints.
        if ($request->query !== '' && ($skuId = $this->findProductIdBySku($request->query)) > 0) {
            $skuArgs = $args;
            unset($skuArgs['s']);
            $existing = isset($skuArgs['post__in']) && is_array($skuArgs['post__in']) ? array_map('intval', $skuArgs['post__in']) : [];
            $skuArgs['post__in'] = $existing !== [] ? (array_values(array_intersect($existing, [$skuId])) ?: [0]) : [$skuId];
            $skuQuery = new WP_Query($skuArgs);
            if ($skuQuery->found_posts > 0) {
                return $skuQuery;
            }
        }

        return parent::executeQuery($args, $request);
    }

    protected function toResult(WP_Post $post, Request $request): Result
    {
        if ($request->query !== '' && $this->usesRelevanssi()) {
            return Result::fromPost(
                post: $post,
                snippet: Relevanssi::snippet($post, $request->query),
                score: Relevanssi::score($post),
                plainSnippet: true,
            );
        }

        return parent::toResult($post, $request);
    }

    protected function findProductIdBySku(string $query): int
    {
        $sku = trim($query);
        // Skip plain dictionary words (e.g. "autonostin") to avoid an extra DB
        // query on normal searches; SKUs contain digits or code separators.
        if ($sku === '' || strlen($sku) > 64 || preg_match('/\s/', $sku) || ! preg_match('/[\d\-_.\/]/', $sku)) {
            return 0;
        }

        if (WooCommerce::isActive()) {
            return WooCommerce::resolveProductId((int) wc_get_product_id_by_sku($sku));
        }

        $ids = get_posts([
            'post_type' => ['product', 'product_variation'],
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => 1,
            'no_found_rows' => true,
            'meta_query' => [
                ['key' => '_sku', 'value' => $sku, 'compare' => '='],
            ],
        ]);

        return isset($ids[0]) ? WooCommerce::resolveProductId((int) $ids[0]) : 0;
    }
}

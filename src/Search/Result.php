<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\Integrations\Polylang;
use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Post;
use WP_Post;

/**
 * One normalized search result returned by any Search\Provider.
 */
class Result
{
    public function __construct(
        public readonly string $title,
        public readonly string $url,
        public readonly string $markdownUrl = '',
        public readonly string $snippet = '',
        public readonly string $type = '',
        public readonly string $date = '',
        public readonly string $price = '',
        public readonly string $availability = '',
        public readonly string $sku = '',
        public readonly string $language = '',
        public readonly ?float $score = null,
        public readonly ?int $postId = null,
        public readonly ?WP_Post $post = null,
    ) {}

    /**
     * Build a result from a WordPress post without rendering its full content.
     */
    public static function fromPost(WP_Post $post, ?string $snippet = null, ?float $score = null): self
    {
        $url = (string) get_permalink($post);
        $markdownUrl = Markdown::url($url);
        $description = post_password_required($post)
            ? ''
            : ($snippet !== null ? Format::truncate(Format::text($snippet)) : Endpoint::description($post));

        $availability = '';
        $sku = '';
        if ($post->post_type === 'product' && function_exists('wc_get_product') && ($product = wc_get_product($post))) {
            $availability = WooCommerce::availabilityText($product);
            $sku = (string) $product->get_sku();
        }

        $language = Polylang::isActive() && function_exists('pll_get_post_language')
            ? (string) pll_get_post_language($post->ID, 'slug')
            : '';

        return new self(
            title: Format::text(get_the_title($post)),
            url: $url,
            markdownUrl: $markdownUrl,
            snippet: $description,
            type: $post->post_type,
            date: Post::isDated($post) ? (string) get_the_date('Y-m-d', $post) : '',
            price: WooCommerce::priceText($post),
            availability: $availability,
            sku: $sku,
            language: $language,
            score: $score,
            postId: $post->ID,
            post: $post,
        );
    }
}

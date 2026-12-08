<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Post;
use WP_Post;

/**
 * One normalized search result returned by any Search\Provider.
 *
 * Integrations (WooCommerce, Polylang, site code) enrich results via the
 * `gds/llms/search_result` filter using `$meta` and `$language` rather than
 * hardcoding plugin logic into Search.
 */
class Result
{
    /**
     * @param  array<string, string>  $meta  Keyed display badges rendered after the link (e.g. price, availability, sku).
     */
    public function __construct(
        public readonly string $title,
        public readonly string $url,
        public readonly string $markdownUrl = '',
        public readonly string $snippet = '',
        public readonly string $type = '',
        public readonly string $date = '',
        public readonly string $language = '',
        public readonly ?float $score = null,
        public readonly array $meta = [],
        public readonly ?int $postId = null,
        public readonly ?WP_Post $post = null,
    ) {}

    /**
     * Return a copy with selected fields replaced (for `gds/llms/search_result` hooks).
     *
     * @param  array<string, string>|null  $meta
     */
    public function with(
        ?string $snippet = null,
        ?string $language = null,
        ?float $score = null,
        ?array $meta = null,
    ): self {
        return new self(
            title: $this->title,
            url: $this->url,
            markdownUrl: $this->markdownUrl,
            snippet: $snippet ?? $this->snippet,
            type: $this->type,
            date: $this->date,
            language: $language ?? $this->language,
            score: $score ?? $this->score,
            meta: $meta ?? $this->meta,
            postId: $this->postId,
            post: $this->post,
        );
    }

    /**
     * Build a result from a WordPress post without rendering its full content.
     */
    public static function fromPost(WP_Post $post, ?string $snippet = null, ?float $score = null, bool $plainSnippet = false): self
    {
        $url = (string) get_permalink($post);
        $markdownUrl = Markdown::url($url);

        // Check post_password directly rather than cookie-dependent post_password_required()
        // so unlocked excerpts are never written into shared caches.
        if ($post->post_password !== '') {
            $description = '';
        } elseif ($snippet !== null) {
            $description = $plainSnippet
                ? Format::truncate(Format::whitespace($snippet))
                : Format::truncate(Format::text($snippet));
        } else {
            $description = Endpoint::description($post);
        }

        $result = new self(
            title: Format::text(get_the_title($post)),
            url: $url,
            markdownUrl: $markdownUrl,
            snippet: $description,
            type: $post->post_type,
            date: Post::isDated($post) ? (string) get_the_date('Y-m-d', $post) : '',
            score: $score,
            postId: $post->ID,
            post: $post,
        );

        /**
         * Enrich a post-backed search result (e.g. WooCommerce price/stock/SKU,
         * Polylang language, or site-specific metadata).
         *
         * @param  Result  $result
         * @param  WP_Post  $post
         */
        return apply_filters('gds/llms/search_result', $result, $post);
    }
}

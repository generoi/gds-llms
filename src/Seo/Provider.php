<?php

namespace GeneroWP\Llms\Seo;

use WP_Post;
use WP_Term;

/**
 * Contract for an SEO plugin integration (Yoast SEO, Rank Math, The SEO
 * Framework, or a custom provider registered via `gds/llms/seo_providers`).
 */
interface Provider
{
    public function isActive(): bool;

    /**
     * Register any plugin-specific WordPress hooks (e.g. disabling a
     * conflicting llms.txt generator in wp-admin).
     */
    public function register(): void;

    /**
     * Whether a post or term is set to noindex, on itself or by the default
     * for its post type or taxonomy.
     */
    public function isNoindex(WP_Post|WP_Term $object): bool;

    /**
     * The meta description for a post in llms.txt, '' without one, or null
     * when the SEO plugin keeps the post out of search.
     */
    public function description(int $postId): ?string;

    /**
     * The explicit meta description an editor wrote on the post itself
     * (variables replaced, no post-type templates), for search snippets;
     * '' without one.
     */
    public function postDescription(WP_Post $post): string;

    /**
     * The homepage meta description for a latest-posts front page; '' without one.
     */
    public function homeDescription(): string;

    /**
     * The sitemap index URL served by this plugin, or '' to fall back to
     * WordPress core's sitemap.
     */
    public function sitemapUrl(): string;

    /**
     * What this plugin would print in a post's `<head>`, or without a post in
     * the home page's, or null when unavailable.
     *
     * @return array{title: string, description: string, image: string, schema: array<mixed>}|null
     */
    public function head(?WP_Post $post = null): ?array;

    /**
     * Whether this plugin serves its own `/llms.txt` and gds-llms should stand
     * down rather than race it for the rewrite rule.
     */
    public function handlesLlmsTxt(): bool;

    /**
     * Options whose changes should flush the cached llms.txt.
     *
     * @return string[]
     */
    public function watchedOptions(): array;

    /**
     * Whether changes to this post meta key should flush the cached llms.txt.
     */
    public function watchesPostMeta(string $key): bool;

    /**
     * Whether changes to this term meta key should flush the cached llms.txt.
     */
    public function watchesTermMeta(string $key): bool;
}

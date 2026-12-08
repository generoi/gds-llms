<?php

namespace GeneroWP\Llms\Integrations;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\Markdown\Blocks;
use GeneroWP\Llms\Search\Provider;
use GeneroWP\Llms\Search\RelevanssiProvider;
use GeneroWP\Llms\Search\WordPressProvider;
use GeneroWP\Llms\Seo\Seo;
use WP_Post;
use WP_Query;

/**
 * Relevanssi integration for /.well-known/search.
 *
 * Relevanssi only intercepts WordPress' main search query unless invoked
 * explicitly via relevanssi_do_query(). Calling it here preserves each site's
 * configured index, ACF/PDF indexing, stemming, weights and synonyms, and uses
 * Relevanssi's matched snippets without rendering full post content.
 */
class Relevanssi
{
    public static function register(): void
    {
        // Priority 5 so a site hooking at default priority 10 still overrides it.
        add_filter('gds/llms/search_provider', [self::class, 'searchProvider'], 5);
    }

    public static function searchProvider(Provider $provider): Provider
    {
        return self::isActive() && $provider::class === WordPressProvider::class
            ? new RelevanssiProvider
            : $provider;
    }

    public static function isActive(): bool
    {
        return function_exists('relevanssi_do_query');
    }

    /**
     * Populate $query->posts and $query->found_posts via Relevanssi.
     */
    public static function query(WP_Query $query): void
    {
        if (self::isActive()) {
            relevanssi_do_query($query);
        }
    }

    /**
     * The snippet Relevanssi produced for $post, stripped of highlight markup.
     * Returns null when Relevanssi produced nothing so the caller can fall back
     * to the editor's excerpt / SEO meta description.
     */
    public static function snippet(WP_Post $post, string $query): ?string
    {
        if ($post->post_password !== '') {
            return null;
        }

        // Relevanssi stores generated snippets on $post->post_excerpt (or
        // $post->relevanssi_excerpt in some configurations) during do_query().
        if (isset($post->relevanssi_excerpt) && is_string($post->relevanssi_excerpt) && $post->relevanssi_excerpt !== '') {
            return Format::truncate(Format::text($post->relevanssi_excerpt));
        }

        if ($post->post_excerpt !== '') {
            return Format::truncate(Format::text($post->post_excerpt));
        }

        // Prefer written SEO meta description over rendering full the_content via relevanssi_do_excerpt().
        $seoDescription = Seo::postDescription($post);
        if ($seoDescription !== '') {
            return Format::truncate(Format::text($seoDescription));
        }

        if (get_option('relevanssi_excerpts') === 'off') {
            return null;
        }

        $excerpt = Blocks::whileRendering(static fn (): string => (string) relevanssi_do_excerpt($post, $query));

        return $excerpt !== '' ? Format::truncate(Format::text($excerpt)) : null;
    }

    /**
     * Numeric relevance score attached by Relevanssi, if present.
     */
    public static function score(WP_Post $post): ?float
    {
        return isset($post->relevance_score) && is_numeric($post->relevance_score)
            ? (float) $post->relevance_score
            : null;
    }
}

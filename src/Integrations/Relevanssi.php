<?php

namespace GeneroWP\Llms\Integrations;

use GeneroWP\Llms\Format;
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
        // Relevanssi stores generated snippets on $post->post_excerpt (or
        // $post->relevanssi_excerpt in some configurations) during do_query().
        if (isset($post->relevanssi_excerpt) && is_string($post->relevanssi_excerpt) && $post->relevanssi_excerpt !== '') {
            return Format::truncate(Format::text($post->relevanssi_excerpt));
        }

        if ($post->post_excerpt !== '') {
            return Format::truncate(Format::text($post->post_excerpt));
        }

        if (function_exists('relevanssi_do_excerpt')) {
            $excerpt = (string) relevanssi_do_excerpt($post, $query);
            if ($excerpt !== '') {
                return Format::truncate(Format::text($excerpt));
            }
        }

        return null;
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

<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Integrations\Relevanssi;
use stdClass;
use WP_Post;
use WP_Query;

/**
 * Relevanssi-backed search provider.
 *
 * Uses the exact same filter/visibility layer as WordPressProvider, executes
 * keyword queries through relevanssi_do_query() so the site's Relevanssi index,
 * stemming, synonyms, ACF/PDF fields and weights apply, and falls back to
 * WP_Query for filter-only requests (empty `q`).
 */
class RelevanssiProvider extends WordPressProvider
{
    /**
     * @param  array<string, mixed>  $args
     */
    protected function executeQuery(array $args, Request $request): WP_Query
    {
        if ($request->query === '' || ! Relevanssi::isActive()) {
            return parent::executeQuery($args, $request);
        }

        return self::runRelevanssiQuery($args);
    }

    /**
     * Execute a keyword query through Relevanssi with Polylang's all-languages
     * option forced `'on'` (so PolylangProvider's `language` `tax_query` is the
     * single source of truth for both all-languages and explicit `&lang=` queries,
     * including HTTP QUERY / programmatic calls), hydrate `stdClass` rows, adjust
     * `found_posts` for stripped synthetic rows, and batch-prime meta/term caches.
     *
     * @param  array<string, mixed>  $args
     */
    public static function runRelevanssiQuery(array $args): WP_Query
    {
        $query = new WP_Query;
        $query->parse_query($args);

        $allowAllLanguages = static fn (): string => 'on';
        add_filter('pre_option_relevanssi_polylang_all_languages', $allowAllLanguages, PHP_INT_MAX);

        try {
            Relevanssi::query($query);
        } finally {
            remove_filter('pre_option_relevanssi_polylang_all_languages', $allowAllLanguages, PHP_INT_MAX);
        }

        $originalCount = count($query->posts);
        $hydrated = array_values(array_filter(array_map([self::class, 'hydratePost'], $query->posts)));
        $dropped = $originalCount - count($hydrated);

        $query->posts = $hydrated;
        $query->post_count = count($hydrated);
        if ($dropped > 0) {
            $query->found_posts = max(count($hydrated), (int) $query->found_posts - $dropped);
        }

        if ($hydrated !== []) {
            $ids = array_map(static fn (WP_Post $post): int => $post->ID, $hydrated);
            $types = array_values(array_unique(array_map(static fn (WP_Post $post): string => $post->post_type, $hydrated)));
            update_postmeta_cache($ids);
            update_object_term_cache($ids, $types);
        }

        return $query;
    }

    /**
     * Relevanssi's `relevanssi_populate_array()` bulk-loads matching rows via
     * `$wpdb->get_results()`, leaving `$query->posts` holding `stdClass` rows
     * instead of `WP_Post` instances. Wrap real posts in `WP_Post` (keeping
     * Relevanssi's `relevanssi_excerpt`, `relevance_score` and `post_excerpt`)
     * and skip Relevanssi Premium's synthetic user/term/post-type archive rows.
     */
    protected static function hydratePost(mixed $post): ?WP_Post
    {
        if ($post instanceof WP_Post) {
            return $post;
        }

        if (! $post instanceof stdClass || ! isset($post->ID) || (int) $post->ID <= 0) {
            return null;
        }

        if (isset($post->user_id) || isset($post->term_id) || isset($post->post_type_id)) {
            return null;
        }

        $hydrated = new WP_Post($post);
        $hydrated->ID = (int) $hydrated->ID;

        return $hydrated;
    }

    protected function toResult(WP_Post $post, Request $request): Result
    {
        if ($request->query === '' || ! Relevanssi::isActive()) {
            return parent::toResult($post, $request);
        }

        return Result::fromPost(
            post: $post,
            snippet: Relevanssi::snippet($post, $request->query),
            score: Relevanssi::score($post),
            plainSnippet: true,
        );
    }
}

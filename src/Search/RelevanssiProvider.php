<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Integrations\Relevanssi;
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

        $query = new WP_Query;
        $query->parse_query($args);
        Relevanssi::query($query);

        return $query;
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
        );
    }
}

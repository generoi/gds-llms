<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Integrations\CacheTags;
use WP_Post;
use WP_Query;

/**
 * Core WordPress search provider backed by WP_Query.
 *
 * Keeps itself decoupled from third-party plugins: Polylang, WooCommerce and
 * site code hook `gds/llms/search_filters`, `gds/llms/search_sorts`,
 * `gds/llms/search_query_args` and `gds/llms/search_result`.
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

    /**
     * Post types this provider instance searches (overridden by subclasses such
     * as WooCommerceProvider).
     *
     * @return string[]
     */
    public function searchablePostTypes(): array
    {
        return self::postTypes();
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

        /**
         * Sort keys accepted by /.well-known/search.
         *
         * @param  string[]  $sorts
         * @param  Provider  $provider
         */
        return array_values(array_unique(apply_filters('gds/llms/search_sorts', $sorts, $this)));
    }

    /**
     * @return FilterContract[]
     */
    public function filters(): array
    {
        $postTypes = $this->searchablePostTypes();
        $filters = [];

        if (count($postTypes) > 1) {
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

        if (in_array('post', $postTypes, true)) {
            if (taxonomy_exists('category')) {
                $filters[] = Filter::taxonomy('category');
            }
            if (taxonomy_exists('post_tag')) {
                $filters[] = Filter::taxonomy('post_tag', 'tag', 'Tag');
            }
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

        /**
         * Filters accepted by /.well-known/search.
         *
         * Integrations (Polylang, WooCommerce) and site code register custom
         * FilterContract / QueryFilter instances here.
         *
         * @param  FilterContract[]  $filters
         * @param  Provider  $provider
         */
        return array_values(apply_filters('gds/llms/search_filters', $filters, $this));
    }

    public function search(Request $request): Response
    {
        $args = $this->buildQueryArgs($request);
        $query = $this->executeQuery($args, $request);

        $rawPosts = array_values(array_filter($query->posts, static fn ($post) => $post instanceof WP_Post));
        $visible = [];
        $hiddenCount = 0;

        foreach ($rawPosts as $post) {
            if (! Endpoint::isPostVisible($post, $request)) {
                $hiddenCount++;

                continue;
            }
            $visible[] = $post;
            if (count($visible) >= $request->perPage) {
                break;
            }
        }

        $results = array_map(fn (WP_Post $post) => $this->toResult($post, $request), $visible);

        $found = max(count($visible), (int) $query->found_posts - $hiddenCount);
        $pages = $found > 0 ? (int) ceil($found / $request->perPage) : 1;

        $queriedTypes = array_values(array_filter((array) ($args['post_type'] ?? []), 'is_string'));
        if ($queriedTypes === [] || in_array('any', $queriedTypes, true)) {
            $queriedTypes = $this->searchablePostTypes();
        }

        return new Response(
            results: $results,
            total: $found,
            page: $request->page,
            pages: max(1, $pages),
            cacheTags: [CacheTags::anyArchive($queriedTypes)],
        );
    }

    /**
     * Build WP_Query arguments for $request.
     *
     * @return array<string, mixed>
     */
    protected function buildQueryArgs(Request $request): array
    {
        $args = [
            'post_type' => $this->searchablePostTypes(),
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $request->perPage,
            'paged' => $request->page,
            'no_found_rows' => false,
            'ignore_sticky_posts' => true,
        ];

        if ($request->query !== '') {
            $args['s'] = $request->query;
        }

        foreach ($request->filters as $name => $value) {
            $definition = $request->filterDefinitions[$name] ?? null;
            if ($definition instanceof QueryFilter) {
                $args = $definition->applyToQuery($args, $value, $request);
            }
        }

        $args = $this->applySort($args, $request);

        /**
         * WP_Query arguments for /.well-known/search before execution.
         *
         * Integrations (Polylang, WooCommerce) and site code adjust query args here.
         *
         * @param  array<string, mixed>  $args
         * @param  Request  $request
         * @param  Provider  $provider
         */
        return apply_filters('gds/llms/search_query_args', $args, $request, $this);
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
        if ($request->sort === 'date' || ($request->sort === '' && $request->query === '')) {
            $args['orderby'] = 'date';
            $args['order'] = 'DESC';
        }

        return $args;
    }
}

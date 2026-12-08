<?php

namespace GeneroWP\Llms\Search;

use GeneroWP\Llms\Integrations\CacheTags;
use GeneroWP\Llms\Integrations\FacetWP;
use WP_Post;
use WP_Query;

/**
 * FacetWP-backed search provider for sites that configure FacetWP facets.
 *
 * A site registers the facet names it wants exposed at /.well-known/search:
 *
 *   add_filter('gds/llms/search_provider', fn () => FacetWPProvider::make(
 *       facets: ['product_cat', 'brand', 'price'],
 *       searchFacet: 'search',
 *       queryArgs: ['post_type' => 'product'],
 *   ));
 *
 * Filter schemas and labels are derived from FacetWP's facet definitions, and
 * each response includes live refinement links with counts from FacetWP's index.
 */
class FacetWPProvider implements Provider
{
    /** @var array<string, string> param name => FacetWP facet name */
    protected array $paramToFacet = [];

    /** @var array<string, string> FacetWP facet name => param name */
    protected array $facetToParam = [];

    /**
     * @param  string[]  $facets  FacetWP facet names to expose as filters and refinements.
     * @param  string  $searchFacet  Optional FacetWP search facet name for `q` (otherwise `s` is set on query_args).
     * @param  string  $template  FacetWP template name ('wp' uses queryArgs directly).
     * @param  array<string, mixed>  $queryArgs  Base WP_Query args passed to FacetWP.
     * @param  array<string, string>  $paramMap  Optional URL param name => FacetWP facet name overrides.
     */
    public function __construct(
        protected array $facets = [],
        protected string $searchFacet = '',
        protected string $template = 'wp',
        protected array $queryArgs = [],
        array $paramMap = [],
    ) {
        $flipped = array_flip($paramMap);
        foreach ($facets as $facetName) {
            $param = $flipped[$facetName] ?? $facetName;
            $this->paramToFacet[$param] = $facetName;
            $this->facetToParam[$facetName] = $param;
        }
    }

    /**
     * @param  string[]  $facets
     * @param  array<string, mixed>  $queryArgs
     * @param  array<string, string>  $paramMap
     */
    public static function make(
        array $facets = [],
        string $searchFacet = '',
        string $template = 'wp',
        array $queryArgs = [],
        array $paramMap = [],
    ): self {
        return new self($facets, $searchFacet, $template, $queryArgs, $paramMap);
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
        return ['relevance', 'date'];
    }

    /**
     * Post types explicitly pinned by `$this->queryArgs['post_type']`, or []
     * when searching across all public types.
     *
     * @return string[]
     */
    protected function postTypes(): array
    {
        $raw = $this->queryArgs['post_type'] ?? null;
        if ($raw === null || $raw === '' || $raw === 'any') {
            return [];
        }

        return array_values(array_filter((array) $raw, 'is_string'));
    }

    /**
     * @return FilterContract[]
     */
    public function filters(): array
    {
        if (! FacetWP::isActive()) {
            return (new WordPressProvider)->filters();
        }

        $filters = [];
        $postTypes = $this->postTypes();

        foreach ($this->facets as $facetName) {
            if ($facetName === $this->searchFacet) {
                continue;
            }

            $definition = FWP()->helper->get_facet_by_name($facetName);
            $facetType = is_array($definition) ? (string) ($definition['type'] ?? 'checkboxes') : 'checkboxes';

            if (in_array($facetType, ['pager', 'sort', 'reset', 'search'], true)) {
                continue;
            }

            $param = $this->facetToParam[$facetName] ?? $facetName;
            $label = is_array($definition) && ! empty($definition['label']) ? (string) $definition['label'] : $facetName;
            $multiple = ! in_array($facetType, ['dropdown', 'radio'], true);

            if (in_array($facetType, ['slider', 'number_range', 'date_range'], true)) {
                $filters[] = Filter::range(
                    name: $param,
                    label: $label,
                    description: sprintf('Filter by %s (min,max)', strtolower($label)),
                    postTypes: $postTypes,
                );

                continue;
            }

            $source = is_array($definition) && is_string($definition['source'] ?? null) ? $definition['source'] : '';
            if (str_starts_with($source, 'tax/')) {
                $taxonomy = substr($source, 4);
                if ($taxonomy !== '' && taxonomy_exists($taxonomy)) {
                    $filters[] = Filter::taxonomy(
                        taxonomy: $taxonomy,
                        param: $param,
                        label: $label,
                        multiple: $multiple,
                        postTypes: $postTypes,
                    );

                    continue;
                }
            }

            $filters[] = Filter::string(
                name: $param,
                label: $label,
                multiple: $multiple,
                description: sprintf('Filter by %s', strtolower($label)),
                postTypes: $postTypes,
            );
        }

        /** @var FilterContract[] */
        return array_values(apply_filters('gds/llms/search_filters', $filters, $this));
    }

    public function search(Request $request): Response
    {
        if (! FacetWP::isActive()) {
            return (new WordPressProvider)->search($request);
        }

        $isNamedTemplate = $this->template !== 'wp';
        $defaults = [
            'post_status' => 'publish',
            'has_password' => false,
        ];
        if (! $isNamedTemplate) {
            $defaults['post_type'] = WordPressProvider::postTypes();
        }

        $queryArgs = array_merge($defaults, $this->queryArgs, [
            'posts_per_page' => $request->perPage,
            'paged' => $request->page,
            'facetwp' => true,
        ]);

        if ($request->query !== '' && $this->searchFacet === '') {
            $queryArgs['s'] = $request->query;
        }

        if ($request->sort === 'date' || ($request->sort === '' && $request->query === '')) {
            $queryArgs['orderby'] = 'date';
            $queryArgs['order'] = 'DESC';
        }

        $selected = [];
        foreach ($this->facets as $facetName) {
            $selected[$facetName] = [];
        }

        if ($this->searchFacet !== '') {
            $selected[$this->searchFacet] = $request->query;
        }

        foreach ($request->filters as $param => $value) {
            if (isset($this->paramToFacet[$param])) {
                $facetName = $this->paramToFacet[$param];
                $selected[$facetName] = is_array($value) ? array_values($value) : [(string) $value];
            } else {
                // Skip router-injected `type` when a named template or explicit
                // queryArgs already pins post_type.
                if ($param === 'type' && ($isNamedTemplate || isset($this->queryArgs['post_type']))) {
                    continue;
                }

                // Non-facet filters added via hooks (e.g. Polylang `lang`) apply to query_args.
                $definition = $request->filterDefinitions[$param] ?? null;
                if ($definition instanceof QueryFilter) {
                    $queryArgs = $definition->applyToQuery($queryArgs, $value, $request);
                }
            }
        }

        /** @var array<string, mixed> $queryArgs */
        $queryArgs = apply_filters('gds/llms/search_query_args', $queryArgs, $request, $this);

        $facetEntries = [];
        foreach ($selected as $facetName => $value) {
            $facetEntries[] = [
                'facet_name' => $facetName,
                'selected_values' => $value,
            ];
        }

        $params = [
            'facets' => $facetEntries,
            'frozen_facets' => [],
            'http_params' => [
                'get' => $request->queryParams(),
                'uri' => Endpoint::PATH,
                'url_vars' => [],
            ],
            'template' => $this->template,
            'extras' => ['pager' => true],
            'soft_refresh' => 0,
            'is_bfcache' => 0,
            'first_load' => 1,
            'paged' => $request->page,
            'is_preload' => true,
        ];

        $fwp = FWP();
        $prevQueryVars = $fwp->request->query_vars;
        $prevFiltered = $fwp->is_filtered;
        $prevModified = $fwp->is_modified;

        // Snapshot all mutable FacetWP_Renderer properties so render() never
        // leaks state into the rest of the request.
        $facetProps = ['query', 'query_args', 'facets', 'http_params', 'template', 'pager_args', 'ajax_params'];
        $prevFacetState = [];
        foreach ($facetProps as $prop) {
            if (property_exists($fwp->facet, $prop)) {
                $prevFacetState[$prop] = $fwp->facet->$prop;
            }
        }

        $requestedLang = $request->filter('lang');
        $lang = is_string($requestedLang) && $requestedLang !== '' ? $requestedLang : null;

        $mergeQueryArgs = static function (array $args) use ($queryArgs): array {
            $merged = array_merge($args, $queryArgs);

            if (! empty($args['tax_query']) && is_array($args['tax_query']) && ! empty($queryArgs['tax_query']) && is_array($queryArgs['tax_query'])) {
                $merged['tax_query'] = [
                    'relation' => 'AND',
                    $args['tax_query'],
                    $queryArgs['tax_query'],
                ];
            }

            if (! empty($args['meta_query']) && is_array($args['meta_query']) && ! empty($queryArgs['meta_query']) && is_array($queryArgs['meta_query'])) {
                $merged['meta_query'] = [
                    'relation' => 'AND',
                    $args['meta_query'],
                    $queryArgs['meta_query'],
                ];
            }

            return $merged;
        };
        // Keep facetwp-i18n's preloader (priority 10) from forcing pll_current_language()
        // over an explicit `&lang=` or an all-languages /.well-known/search request.
        $syncRenderLang = static function (array $renderParams) use ($lang): array {
            if (! isset($renderParams['http_params']) || ! is_array($renderParams['http_params'])) {
                return $renderParams;
            }

            if ($lang !== null) {
                $renderParams['http_params']['lang'] = $lang;
            } else {
                unset($renderParams['http_params']['lang']);
            }

            return $renderParams;
        };

        add_filter('facetwp_query_args', $mergeQueryArgs, 1);
        add_filter('facetwp_render_params', $syncRenderLang, 20);

        try {
            if (! $isNamedTemplate) {
                $fwp->request->query_vars = $queryArgs;
            }
            $fwp->facet->query_args = null;
            $fwp->is_filtered = false;
            $fwp->is_modified = false;

            $output = $fwp->facet->render($params);
            $query = $fwp->facet->query;
        } finally {
            remove_filter('facetwp_query_args', $mergeQueryArgs, 1);
            remove_filter('facetwp_render_params', $syncRenderLang, 20);
            $fwp->request->query_vars = $prevQueryVars;
            foreach ($prevFacetState as $prop => $value) {
                $fwp->facet->$prop = $value;
            }
            $fwp->is_filtered = $prevFiltered;
            $fwp->is_modified = $prevModified;
        }

        $rawPosts = $query instanceof WP_Query
            ? array_values(array_filter($query->posts, static fn ($post) => $post instanceof WP_Post))
            : [];
        $posts = [];
        $hiddenCount = 0;

        foreach ($rawPosts as $post) {
            if (! Endpoint::isPostVisible($post, $request)) {
                $hiddenCount++;

                continue;
            }
            $posts[] = $post;
        }

        $results = array_map(static fn (WP_Post $post) => Result::fromPost($post), array_slice($posts, 0, $request->perPage));

        $pager = is_array($output['settings']['pager'] ?? null) ? $output['settings']['pager'] : [];
        $rawTotal = isset($pager['total_rows'])
            ? (int) $pager['total_rows']
            : ($query instanceof WP_Query ? (int) $query->found_posts : count($results));
        $total = max(count($results), $rawTotal - $hiddenCount);
        $pages = $hiddenCount > 0 || ! isset($pager['total_pages'])
            ? max(1, (int) ceil($total / max(1, $request->perPage)))
            : max(1, (int) $pager['total_pages']);

        $facets = $this->buildFacets($output);
        $rawTypes = $queryArgs['post_type'] ?? ($query instanceof WP_Query ? $query->get('post_type') : []);
        $postTypes = array_values(array_filter((array) $rawTypes, 'is_string'));
        if (in_array('any', $postTypes, true)) {
            $postTypes = WordPressProvider::postTypes();
        }

        return new Response(
            results: $results,
            total: $total,
            page: $request->page,
            pages: $pages,
            facets: $facets,
            cacheTags: $postTypes !== [] ? [CacheTags::anyArchive($postTypes)] : [],
        );
    }

    /**
     * Turn FacetWP's rendered facet HTML back into Search\Facet objects for
     * Markdown refinement links.
     *
     * @param  array<string, mixed>  $output
     * @return Facet[]
     */
    protected function buildFacets(array $output): array
    {
        $rendered = is_array($output['facets'] ?? null) ? $output['facets'] : [];
        $labels = is_array($output['settings']['labels'] ?? null) ? $output['settings']['labels'] : [];
        $facets = [];

        foreach ($this->facets as $facetName) {
            if ($facetName === $this->searchFacet || ! isset($rendered[$facetName]) || ! is_string($rendered[$facetName])) {
                continue;
            }

            $choices = FacetWP::parseFacetChoices($rendered[$facetName]);
            if ($choices === []) {
                continue;
            }

            $param = $this->facetToParam[$facetName] ?? $facetName;
            $definition = FWP()->helper->get_facet_by_name($facetName);
            $label = (string) ($labels[$facetName] ?? (is_array($definition) ? ($definition['label'] ?? $facetName) : $facetName));

            $facets[] = new Facet($param, $label, $choices);
        }

        return $facets;
    }
}

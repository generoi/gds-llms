<?php

namespace GeneroWP\Llms\Search;

/**
 * Delegates /.well-known/search requests to different providers by `type`.
 *
 * Useful for sites that run distinct search engines per content type:
 *
 *   add_filter('gds/llms/search_provider', fn () => new RouterProvider(
 *       default: new RelevanssiProvider,
 *       byType: [
 *           'product' => new WooCommerceProvider,
 *           'case' => FacetWPProvider::make(facets: ['industry'], queryArgs: ['post_type' => 'case']),
 *       ],
 *   ));
 */
class RouterProvider implements Provider
{
    /**
     * @param  Provider  $default  Provider used when no single routed `type` is requested.
     * @param  array<string, Provider>  $byType  Post type slug => Provider.
     */
    public function __construct(
        protected Provider $default,
        protected array $byType = [],
    ) {}

    public function search(Request $request): Response
    {
        $types = array_values(array_filter((array) $request->filter('type', []), 'is_string'));

        if (count($types) === 1 && isset($this->byType[$types[0]])) {
            return $this->dispatch($this->byType[$types[0]], $request);
        }

        // Only infer a routed type when no explicit `type` filter was provided;
        // an explicit multi-type request (`type=post,product`) stays on default.
        if ($types === []) {
            $inferred = $this->inferRoutedType($request);
            if ($inferred !== null) {
                return $this->dispatch($this->byType[$inferred], $request);
            }
        }

        return $this->dispatch($this->default, $request);
    }

    /**
     * Dispatch to $target, clearing any unioned sort key that $target itself
     * does not support.
     */
    protected function dispatch(Provider $target, Request $request): Response
    {
        if ($request->sort !== '') {
            $supported = $target->sorts();
            if ($supported !== [] && ! in_array($request->sort, $supported, true)) {
                $request = new Request(
                    query: $request->query,
                    page: $request->page,
                    perPage: $request->perPage,
                    sort: '',
                    filters: $request->filters,
                    filterDefinitions: $request->filterDefinitions,
                );
            }
        }

        return $target->search($request);
    }

    /**
     * Merge filters from the default provider and every routed provider,
     * ensuring `type` lists every routed post type.
     *
     * @return FilterContract[]
     */
    public function filters(): array
    {
        $byName = [];
        $types = $this->default instanceof WordPressProvider ? $this->default->searchablePostTypes() : [];

        foreach ($this->default->filters() as $filter) {
            if ($filter->name() === 'type' && $filter instanceof Filter) {
                $types = array_merge($types, $filter->values);
            }
            $byName[$filter->name()] = $filter;
        }

        foreach ($this->byType as $type => $provider) {
            $types[] = $type;
            foreach ($provider->filters() as $filter) {
                $name = $filter->name();
                if ($name === 'type' || isset($byName[$name])) {
                    continue;
                }
                $byName[$name] = $filter;
            }
        }

        $types = array_values(array_unique($types));
        if (count($types) > 1) {
            $byName = ['type' => Filter::enum(
                name: 'type',
                label: 'Content type',
                values: $types,
                multiple: true,
                description: 'Filter by content type',
                apply: static function (array $args, mixed $value): array {
                    $args['post_type'] = is_array($value) ? $value : [$value];

                    return $args;
                },
            )] + $byName;
        }

        return array_values($byName);
    }

    /**
     * @return string[]
     */
    public function sorts(): array
    {
        $sorts = $this->default->sorts();
        foreach ($this->byType as $provider) {
            $sorts = array_merge($sorts, $provider->sorts());
        }

        return array_values(array_unique($sorts));
    }

    public function supportsNaturalLanguage(): bool
    {
        return $this->default->supportsNaturalLanguage();
    }

    protected function inferRoutedType(Request $request): ?string
    {
        $candidate = null;

        foreach ($request->filters as $name => $unused) {
            if ($name === 'type') {
                continue;
            }
            $definition = $request->filterDefinitions[$name] ?? null;
            if (! $definition instanceof FilterContract) {
                continue;
            }

            $scope = $definition->postTypes();
            if (count($scope) === 1 && isset($this->byType[$scope[0]])) {
                if ($candidate !== null && $candidate !== $scope[0]) {
                    return null;
                }
                $candidate = $scope[0];
            }
        }

        return $candidate;
    }
}

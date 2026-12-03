<?php

namespace GeneroWP\Llms\Search;

/**
 * Validated search request passed to a Search\Provider.
 */
class Request
{
    /**
     * @param  array<string, mixed>  $filters  Validated filter values keyed by parameter name.
     * @param  array<string, Filter>  $filterDefinitions  Filter schemas indexed by parameter name.
     */
    public function __construct(
        public readonly string $query = '',
        public readonly string $language = '',
        public readonly int $page = 1,
        public readonly int $perPage = Endpoint::PER_PAGE,
        public readonly string $sort = '',
        public readonly array $filters = [],
        public readonly array $filterDefinitions = [],
    ) {}

    /**
     * True when neither a search query nor any filter was given.
     */
    public function isEmpty(): bool
    {
        return $this->query === '' && $this->filters === [];
    }

    public function filter(string $name, mixed $default = null): mixed
    {
        return $this->filters[$name] ?? $default;
    }

    /**
     * Canonical query parameters for pagination and facet refinement links.
     *
     * @param  array<string, string|null>  $overrides  Key => string to set, or null to omit.
     * @return array<string, string>
     */
    public function queryParams(array $overrides = []): array
    {
        $params = [];

        if ($this->query !== '') {
            $params['q'] = $this->query;
        }

        if ($this->language !== '') {
            $params['lang'] = $this->language;
        }

        if ($this->sort !== '') {
            $params['sort'] = $this->sort;
        }

        foreach ($this->filters as $name => $value) {
            $definition = $this->filterDefinitions[$name] ?? null;
            $formatted = $definition ? $definition->formatValue($value) : (is_array($value) ? implode(',', $value) : (string) $value);
            if ($formatted !== '') {
                $params[$name] = $formatted;
            }
        }

        if ($this->page > 1) {
            $params['page'] = (string) $this->page;
        }

        foreach ($overrides as $key => $value) {
            if ($value === null || $value === '' || ($key === 'page' && $value === '1')) {
                unset($params[$key]);
            } else {
                $params[$key] = $value;
            }
        }

        // Keep `q` first for readability and sort the rest for cache-key stability.
        $q = $params['q'] ?? null;
        unset($params['q']);
        ksort($params);

        return $q !== null ? ['q' => $q] + $params : $params;
    }

    /**
     * Build a canonical endpoint URL with optional parameter overrides.
     *
     * @param  array<string, string|null>  $overrides
     */
    public function url(array $overrides = []): string
    {
        $base = home_url('/'.Endpoint::PATH);
        $params = $this->queryParams($overrides);

        return $params ? $base.'?'.http_build_query($params) : $base;
    }
}

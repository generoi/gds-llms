<?php

namespace GeneroWP\Llms\Search;

/**
 * A refinement facet returned alongside search results (for example by FacetWP
 * or an external search index), turned into clickable search links in Markdown.
 *
 * @phpstan-type FacetChoice array{value: string, label: string, count?: int|null, depth?: int}
 */
class Facet
{
    /**
     * @param  list<FacetChoice>  $choices
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly array $choices = [],
    ) {}
}

<?php

namespace GeneroWP\Llms\Search;

use InvalidArgumentException;

/**
 * Contract for a query parameter accepted by /.well-known/search.
 *
 * Any provider (WordPress, Relevanssi, FacetWP, WooCommerce, external) can
 * declare filters implementing this interface for validation, canonical URL
 * building and self-describing Markdown usage documentation.
 */
interface FilterContract
{
    /**
     * Parameter name in the query string or JSON body.
     */
    public function name(): string;

    /**
     * Human-readable label shown in documentation and active-filter summaries.
     */
    public function label(): string;

    /**
     * Post types this filter applies to, or [] for all searchable types.
     *
     * @return string[]
     */
    public function postTypes(): array;

    /**
     * Validate and normalize a raw value.
     *
     * Return null when the input is empty; throw InvalidArgumentException when invalid.
     *
     * @throws InvalidArgumentException
     */
    public function parse(mixed $raw): mixed;

    /**
     * Format a parsed value back into its canonical query-string representation.
     */
    public function formatValue(mixed $value): string;

    /**
     * One-line Markdown description for the endpoint's usage reference.
     */
    public function describe(): string;
}

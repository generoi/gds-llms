<?php

namespace GeneroWP\Llms\Search;

/**
 * Retrieval backend for /.well-known/search.
 *
 * Transport, discovery metadata, caching headers and Markdown formatting live
 * in Endpoint; a Provider only declares what it supports and executes searches.
 */
interface Provider
{
    public function search(Request $request): Response;

    /**
     * Query filters this provider accepts (in addition to q, page, sort).
     *
     * @return FilterContract[]
     */
    public function filters(): array;

    /**
     * Sort keys this provider accepts (the first is the default), e.g. ['relevance', 'date'].
     *
     * @return string[]
     */
    public function sorts(): array;

    /**
     * Whether this provider handles natural-language questions (e.g. vector or
     * hybrid AI search) rather than lexical keyword search.
     */
    public function supportsNaturalLanguage(): bool;
}

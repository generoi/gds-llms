<?php

namespace GeneroWP\Llms\Search;

/**
 * A Search filter that knows how to apply itself to WP_Query arguments.
 */
interface QueryFilter extends FilterContract
{
    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function applyToQuery(array $args, mixed $value, Request $request): array;
}

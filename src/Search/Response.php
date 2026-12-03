<?php

namespace GeneroWP\Llms\Search;

use WP_Post;

/**
 * Output of a Search\Provider for one Search\Request.
 */
class Response
{
    /**
     * @param  Result[]  $results
     * @param  Facet[]  $facets
     * @param  array<mixed>  $cacheTags
     */
    public function __construct(
        public readonly array $results,
        public readonly int $total = -1,
        public readonly int $page = 1,
        public readonly int $pages = 1,
        public readonly array $facets = [],
        public readonly array $cacheTags = [],
    ) {}

    /**
     * The WordPress posts represented in this response, if any.
     *
     * @return WP_Post[]
     */
    public function posts(): array
    {
        $posts = [];
        foreach ($this->results as $result) {
            if ($result->post instanceof WP_Post) {
                $posts[] = $result->post;
            }
        }

        return $posts;
    }

    /**
     * Post IDs represented in this response, for surrogate-key cache tags.
     *
     * @return int[]
     */
    public function postIds(): array
    {
        $ids = [];
        foreach ($this->results as $result) {
            if ($result->postId !== null) {
                $ids[] = $result->postId;
            }
        }

        return array_values(array_unique($ids));
    }
}

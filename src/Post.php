<?php

namespace GeneroWP\Llms;

use WP_Post;

class Post
{
    /**
     * Runs $callback with $target as the global post, as inside WordPress' loop.
     *
     * Filters on `the_content` -- paywalls and many plugins -- ask get_the_ID()
     * which post they are filtering, and would otherwise act on whichever post
     * the request left there: on a listing, the first one for every item.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function with(WP_Post $target, callable $callback): mixed
    {
        global $post;

        $previous = $post;
        // setup_postdata() sets everything around the global, but not the global.
        $post = $target;
        setup_postdata($target);

        try {
            return $callback();
        } finally {
            $post = $previous;

            if ($previous instanceof WP_Post) {
                setup_postdata($previous);
            }
        }
    }
}

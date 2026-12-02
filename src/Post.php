<?php

namespace GeneroWP\Llms;

use WP_Post;

class Post
{
    /**
     * Whether a post is an article of a date: a blog post, or an entry of a
     * type filed under core's categories or tags. A page or a product is not,
     * and who saved it when says nothing to a reader.
     */
    public static function isDated(WP_Post $post): bool
    {
        $type = $post->post_type;

        return ! is_post_type_hierarchical($type)
            && ($type === 'post' || is_object_in_taxonomy($type, 'category') || is_object_in_taxonomy($type, 'post_tag'));
    }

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

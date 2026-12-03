<?php

/**
 * The slice of Relevanssi that Integrations\Relevanssi calls: scanned by
 * phpstan, and loaded by RelevanssiTest as a fake whose behaviour tests control.
 */
if (! function_exists('relevanssi_do_query')) {
    /**
     * @param  WP_Query  $query
     * @return WP_Post[]|int[]
     */
    function relevanssi_do_query($query)
    {
        if (isset($GLOBALS['relevanssi_do_query']) && is_callable($GLOBALS['relevanssi_do_query'])) {
            return ($GLOBALS['relevanssi_do_query'])($query);
        }

        return [];
    }
}

if (! function_exists('relevanssi_do_excerpt')) {
    /**
     * @param  WP_Post  $post
     * @param  string  $query
     * @return string
     */
    function relevanssi_do_excerpt($post, $query)
    {
        if (isset($GLOBALS['relevanssi_do_excerpt']) && is_callable($GLOBALS['relevanssi_do_excerpt'])) {
            return (string) ($GLOBALS['relevanssi_do_excerpt'])($post, $query);
        }

        return '';
    }
}

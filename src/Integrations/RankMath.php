<?php

namespace GeneroWP\Llms\Integrations;

use RankMath\Helper;
use WP_Post;
use WP_Term;

class RankMath
{
    public static function isActive(): bool
    {
        return class_exists('RankMath', false);
    }

    /**
     * Whether a post or term is set to noindex, on itself or by the default
     * for its type or taxonomy.
     */
    public static function isNoindex(WP_Post|WP_Term $object): bool
    {
        if (! self::isActive()) {
            return false;
        }

        // False: leaving a post out of the sitemap is not noindex.
        return $object instanceof WP_Post
            ? ! Helper::is_post_indexable($object->ID, false)
            : ! Helper::is_term_indexable($object);
    }

    /**
     * Rank Math instantiates RankMath\LLMS\LLMS_Txt only when its `llms-txt`
     * module is switched on, and registers the same `^llms\.txt$` rule. Where it
     * does, llms.txt stands down entirely rather than race it for the rule.
     */
    public static function handlesLlmsTxt(): bool
    {
        return class_exists('RankMath\\LLMS\\LLMS_Txt', false);
    }
}

<?php

namespace GeneroWP\Llms\Integrations;

use RankMath\Helper;
use WP_Post;
use WP_Term;

class RankMath
{
    public static function register(): void
    {
        add_filter('gds/llms/search_result_description', [self::class, 'searchDescription'], 15, 2);
    }

    public static function searchDescription(string $description, WP_Post $post): string
    {
        return $description !== '' ? $description : self::postDescription($post);
    }

    public static function isActive(): bool
    {
        return class_exists('RankMath', false);
    }

    /**
     * The meta description an editor wrote on the post itself, its variables
     * replaced; '' without one. Not the post type's template, which would
     * describe it from its content.
     */
    public static function postDescription(WP_Post $post): string
    {
        if (! self::isActive()) {
            return '';
        }

        $description = (string) get_post_meta($post->ID, 'rank_math_description', true);

        return $description !== '' && method_exists(Helper::class, 'replace_vars') ? (string) Helper::replace_vars($description, $post) : $description;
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

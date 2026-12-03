<?php

namespace GeneroWP\Llms\Integrations;

use WP_Post;
use WP_Term;

/**
 * The SEO Framework (`autodescription`): reads meta descriptions, noindex
 * settings and its `/sitemap.xml` endpoint directly from options and meta,
 * ignoring site-wide `blog_public` so staging/local audits still see per-object
 * indexability.
 */
class TheSeoFramework
{
    public const SETTINGS_OPTION = 'autodescription-site-settings';

    public const TERM_META_KEY = 'autodescription-term-settings';

    public const POST_DESCRIPTION_KEY = '_genesis_description';

    public const POST_NOINDEX_KEY = '_genesis_noindex';

    public static function register(): void
    {
        add_filter('gds/llms/search_result_description', [self::class, 'searchDescription'], 20, 2);
    }

    public static function searchDescription(string $description, WP_Post $post): string
    {
        return $description !== '' ? $description : self::postDescription($post);
    }

    public static function isActive(): bool
    {
        return defined('THE_SEO_FRAMEWORK_VERSION');
    }

    /**
     * The explicit meta description an editor set in The SEO Framework, ''
     * without one, or null when the post is set to noindex.
     */
    public static function description(int $postId): ?string
    {
        if (! self::isActive()) {
            return '';
        }

        $post = get_post($postId);
        if (! $post || self::isNoindex($post)) {
            return null;
        }

        $description = self::postDescription($post);
        if ($description === '' && (int) get_option('page_on_front') === $postId) {
            return self::homeDescription();
        }

        return $description;
    }

    /**
     * The explicit meta description written on the post itself; '' without one.
     */
    public static function postDescription(WP_Post $post): string
    {
        if (! self::isActive()) {
            return '';
        }

        return (string) get_post_meta($post->ID, self::POST_DESCRIPTION_KEY, true);
    }

    /**
     * The homepage meta description configured in The SEO Framework's settings.
     */
    public static function homeDescription(): string
    {
        if (! self::isActive()) {
            return '';
        }

        $options = get_option(self::SETTINGS_OPTION);

        return is_array($options) ? (string) ($options['homepage_description'] ?? '') : '';
    }

    /**
     * Whether a post or term is set to noindex, on itself (`1`, with `-1`
     * forcing index) or by the default for its post type or taxonomy.
     */
    public static function isNoindex(WP_Post|WP_Term $object): bool
    {
        if (! self::isActive()) {
            return false;
        }

        $options = get_option(self::SETTINGS_OPTION);
        $options = is_array($options) ? $options : [];

        if ($object instanceof WP_Post) {
            $meta = (int) get_post_meta($object->ID, self::POST_NOINDEX_KEY, true);
            if ($meta !== 0) {
                return $meta === 1;
            }

            return ! empty($options['noindex_post_types'][$object->post_type]);
        }

        $termKey = defined('THE_SEO_FRAMEWORK_TERM_OPTIONS')
            ? (string) constant('THE_SEO_FRAMEWORK_TERM_OPTIONS')
            : self::TERM_META_KEY;
        $meta = get_term_meta($object->term_id, $termKey, true);
        $noindex = is_array($meta) ? (int) ($meta['noindex'] ?? 0) : 0;
        if ($noindex !== 0) {
            return $noindex === 1;
        }

        return ! empty($options['noindex_taxonomies'][$object->taxonomy]);
    }

    /**
     * The SEO Framework serves `/sitemap.xml` and disables WordPress core's
     * `/wp-sitemap.xml` unless its sitemap output is switched off.
     */
    public static function sitemapUrl(): string
    {
        if (! self::isActive()) {
            return '';
        }

        $options = get_option(self::SETTINGS_OPTION);
        if (is_array($options) && array_key_exists('sitemaps_output', $options) && ! $options['sitemaps_output']) {
            return '';
        }

        return home_url('/sitemap.xml');
    }
}

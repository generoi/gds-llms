<?php

namespace GeneroWP\Llms\Integrations;

use GeneroWP\Llms\Search\Result;
use WP_Post;

/**
 * The site's languages, from WPML where it runs.
 */
class Wpml
{
    public static function register(): void
    {
        add_filter('gds/llms/search_result', [self::class, 'searchResult'], 10, 2);
    }

    public static function searchResult(Result $result, WP_Post $post): Result
    {
        if (! self::isActive()) {
            return $result;
        }

        $details = apply_filters('wpml_post_language_details', null, $post->ID);
        $language = is_array($details) && is_string($details['language_code'] ?? null) ? $details['language_code'] : '';

        return $language !== '' ? $result->with(language: $language) : $result;
    }

    /**
     * Polylang Pro ships a WPML compatibility layer that hooks `wpml_*`
     * filters, so Polylang takes precedence and WPML is detected by its own
     * version constant.
     */
    public static function isActive(): bool
    {
        return ! Polylang::isActive() && defined('ICL_SITEPRESS_VERSION');
    }

    /**
     * Active, non-hidden WPML language codes, none without WPML.
     *
     * @return string[]
     */
    public static function slugs(): array
    {
        if (! self::isActive()) {
            return [];
        }

        return array_map('strval', array_keys(self::activeLanguages()));
    }

    /**
     * Every language, [''] for a site with one.
     *
     * @return string[]
     */
    public static function languages(): array
    {
        return self::slugs() ?: [''];
    }

    public static function current(): string
    {
        if (! self::isActive()) {
            return '';
        }

        $current = apply_filters('wpml_current_language', null);
        if (is_string($current) && $current !== '' && $current !== 'all') {
            return $current;
        }

        $default = apply_filters('wpml_default_language', null);

        return is_string($default) ? $default : '';
    }

    /**
     * A language's root URL (domain, directory prefix or query parameter).
     */
    public static function homeUrl(string $language): string
    {
        if (! self::isActive() || $language === '') {
            return home_url('/');
        }

        $url = apply_filters('wpml_permalink', home_url('/'), $language);
        if (! is_string($url) || $url === '') {
            return home_url('/');
        }

        return str_contains($url, '?') ? $url : trailingslashit($url);
    }

    /**
     * A language's WordPress locale, from a WPML language code or a locale;
     * the site's own for ''.
     */
    public static function locale(string $language): string
    {
        if (self::isActive() && $language !== '') {
            $languages = self::activeLanguages();
            if (isset($languages[$language]['default_locale']) && is_string($languages[$language]['default_locale']) && $languages[$language]['default_locale'] !== '') {
                return $languages[$language]['default_locale'];
            }
        }

        return $language ?: get_locale();
    }

    /**
     * The page being viewed in each of its other active languages, as the
     * `<link rel="alternate" hreflang>` tags WPML prints in an HTML page's
     * head -- skipping missing translations and hidden languages.
     */
    public static function alternateLinks(): string
    {
        if (! self::isActive()) {
            return '';
        }

        $current = self::current();
        $hidden = self::hiddenLanguages();
        $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 1]);
        if (! is_array($languages)) {
            return '';
        }

        $html = '';
        foreach ($languages as $code => $language) {
            if (! is_array($language)) {
                continue;
            }

            $code = (string) ($language['code'] ?? $code);
            if ($code === '' || $code === $current || ! empty($language['active']) || ! empty($language['missing']) || in_array($code, $hidden, true)) {
                continue;
            }

            $url = isset($language['url']) && is_string($language['url']) ? $language['url'] : '';
            if ($url === '') {
                continue;
            }

            $url = (string) apply_filters('wpml_alternate_hreflang', $url, $code);
            if ($url === '') {
                continue;
            }

            $hreflang = isset($language['tag']) && is_string($language['tag']) && $language['tag'] !== ''
                ? $language['tag']
                : str_replace('_', '-', isset($language['default_locale']) && is_string($language['default_locale']) && $language['default_locale'] !== '' ? $language['default_locale'] : $code);

            $html .= sprintf('<link rel="alternate" hreflang="%s" href="%s">', esc_attr($hreflang), esc_url($url));
        }

        return $html;
    }

    /**
     * Resolve a nav menu ID to the current WPML language when `auto_adjust_ids`
     * is disabled (where get_nav_menu_locations() returns the default
     * language's menu ID).
     */
    public static function navMenuId(int $menuId): int
    {
        if (! self::isActive() || $menuId <= 0) {
            return $menuId;
        }

        $translated = apply_filters('wpml_object_id', $menuId, 'nav_menu', true, self::current() ?: null);

        return is_numeric($translated) && (int) $translated > 0 ? (int) $translated : $menuId;
    }

    /**
     * Translated post IDs for a post across all active languages.
     *
     * @return int[]
     */
    public static function postTranslations(int $postId): array
    {
        if (! self::isActive() || $postId <= 0) {
            return [];
        }

        $postType = get_post_type($postId);
        if (! is_string($postType) || $postType === '') {
            return [];
        }

        return self::objectTranslations($postId, $postType);
    }

    /**
     * Translated term IDs for a term across all active languages.
     *
     * @return int[]
     */
    public static function termTranslations(int $termId, string $taxonomy): array
    {
        if (! self::isActive() || $termId <= 0 || $taxonomy === '') {
            return [];
        }

        return self::objectTranslations($termId, $taxonomy);
    }

    /**
     * @return int[]
     */
    protected static function objectTranslations(int $objectId, string $type): array
    {
        $ids = [];
        foreach (self::slugs() as $language) {
            $translated = apply_filters('wpml_object_id', $objectId, $type, false, $language);
            if (is_numeric($translated) && (int) $translated > 0) {
                $ids[] = (int) $translated;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Active WPML languages, excluding hidden ones even for editors and WP-CLI.
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function activeLanguages(): array
    {
        if (! self::isActive()) {
            return [];
        }

        $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
        if (! is_array($languages)) {
            return [];
        }

        $hidden = self::hiddenLanguages();
        $active = [];

        foreach ($languages as $code => $language) {
            if (! is_array($language)) {
                continue;
            }

            $code = (string) ($language['code'] ?? $code);
            if ($code !== '' && ! in_array($code, $hidden, true)) {
                $active[$code] = $language;
            }
        }

        return $active;
    }

    /**
     * @return string[]
     */
    protected static function hiddenLanguages(): array
    {
        $hidden = apply_filters('wpml_setting', [], 'hidden_languages');

        return is_array($hidden) ? array_values(array_filter(array_map('strval', $hidden))) : [];
    }
}

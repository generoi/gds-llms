<?php

namespace GeneroWP\Llms\Integrations;

use GeneroWP\Llms\Plugin;

/**
 * Facade over the active multilingual plugin (Polylang or WPML). Without one,
 * the site has a single language identified by '' throughout.
 */
class Languages
{
    public static function isActive(): bool
    {
        return Polylang::isActive() || Wpml::isActive();
    }

    /**
     * Active language slugs/codes, none on a single-language site.
     *
     * @return string[]
     */
    public static function slugs(): array
    {
        if (Polylang::isActive()) {
            return Polylang::slugs();
        }

        if (Wpml::isActive()) {
            return Wpml::slugs();
        }

        return [];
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
        if (Polylang::isActive()) {
            return Polylang::current();
        }

        if (Wpml::isActive()) {
            return Wpml::current();
        }

        return '';
    }

    /**
     * A language's root URL.
     */
    public static function homeUrl(string $language): string
    {
        if (Polylang::isActive()) {
            return Polylang::homeUrl($language);
        }

        if (Wpml::isActive()) {
            return Wpml::homeUrl($language);
        }

        return home_url('/');
    }

    /**
     * A language's WordPress locale, from a language slug/code or a locale;
     * the site's own for ''.
     */
    public static function locale(string $language): string
    {
        if (Polylang::isActive()) {
            return Polylang::locale($language);
        }

        if (Wpml::isActive()) {
            return Wpml::locale($language);
        }

        return $language ?: get_locale();
    }

    /**
     * The name of a language in the current locale, from a language slug/code
     * or a locale: "Swedish (Sweden)" in English, "ruotsi (Ruotsi)" in Finnish.
     *
     * Named from the locale rather than the slug: slugs are often country codes
     * (`se`, `ch`, `us`) that intl would read as Northern Sami, Chamorro or
     * nothing, and one language commonly appears once per market, so the region
     * is kept -- "German (Switzerland)", "German (Austria)". Without the intl
     * extension the locale itself is a tolerable fallback.
     */
    public static function languageName(string $language): string
    {
        $locale = self::locale($language);

        if (function_exists('locale_get_display_name')) {
            // Without a bundled translation of gds-llms for the current locale,
            // the surrounding sentence stays English ("Written in %s."), so
            // name the language in English too rather than "Written in italiano".
            $current = determine_locale();
            $displayLocale = __('Written in %s.', 'gds-llms') !== 'Written in %s.' || str_starts_with($current, 'en')
                ? $current
                : 'en';

            return locale_get_display_name($locale, $displayLocale) ?: $locale;
        }

        return $locale;
    }

    /**
     * `<link rel="alternate" hreflang>` tags for the page being viewed in each
     * of its other active languages.
     */
    public static function alternateLinks(): string
    {
        if (Polylang::isActive()) {
            return Polylang::alternateLinks();
        }

        if (Wpml::isActive()) {
            return Wpml::alternateLinks();
        }

        return '';
    }

    /**
     * Translated post IDs for a post across all active languages.
     *
     * @return int[]
     */
    public static function postTranslations(int $postId): array
    {
        if (function_exists('pll_get_post_translations')) {
            return Polylang::postTranslations($postId);
        }

        if (Wpml::isActive()) {
            return Wpml::postTranslations($postId);
        }

        return [];
    }

    /**
     * Translated term IDs for a term across all active languages.
     *
     * @return int[]
     */
    public static function termTranslations(int $termId, string $taxonomy): array
    {
        if (function_exists('pll_get_term_translations')) {
            return Polylang::termTranslations($termId);
        }

        if (Wpml::isActive()) {
            return Wpml::termTranslations($termId, $taxonomy);
        }

        return [];
    }

    /**
     * Run $callback in the given language's locale (and WPML language context
     * when WPML is active and $language differs from the current one),
     * restoring both afterwards.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withLanguage(string $language, callable $callback): mixed
    {
        $switchedWpml = false;
        if ($language !== '' && Wpml::isActive()) {
            $rawCurrent = apply_filters('wpml_current_language', null);
            if ($rawCurrent !== $language) {
                do_action('wpml_switch_language', $language);
                $switchedWpml = true;
            }
        }

        $targetLocale = self::locale($language);
        $switched = switch_to_locale($targetLocale);
        if (! $switched && $targetLocale !== determine_locale()) {
            $fallback = Plugin::fallbackLocale($targetLocale);
            if ($fallback !== null) {
                $switched = switch_to_locale($fallback);
            }
        }

        try {
            return $callback();
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
            if ($switchedWpml) {
                do_action('wpml_switch_language', null);
            }
        }
    }
}

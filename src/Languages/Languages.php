<?php

namespace GeneroWP\Llms\Languages;

use GeneroWP\Llms\Search\Result;
use WP_Post;

/**
 * Registry and facade for multilingual plugin providers (Polylang, WPML, and
 * custom providers added through `gds/llms/language_providers`). Without an
 * active provider, the site has a single language identified by '' throughout.
 */
class Languages
{
    public static function register(): void
    {
        add_filter('gds/llms/search_result', [self::class, 'searchResult'], 10, 2);

        // Register provider hooks after the theme has loaded so custom
        // providers hooked on `gds/llms/language_providers` can register too.
        if (did_action('after_setup_theme')) {
            self::registerProviders();
        } else {
            add_action('after_setup_theme', [self::class, 'registerProviders'], 20);
        }
    }

    public static function registerProviders(): void
    {
        foreach (self::providers() as $provider) {
            $provider->register();
        }
    }

    /**
     * All registered multilingual providers, in priority order.
     *
     * Polylang comes before WPML so Polylang Pro's WPML compatibility layer
     * is never mistaken for WPML.
     *
     * @return Provider[]
     */
    public static function providers(): array
    {
        $defaults = [
            new PolylangProvider,
            new WpmlProvider,
        ];

        /**
         * Registered multilingual plugin providers. Add a custom
         * `Languages\Provider` for another multilingual plugin or reorder them.
         *
         * @param  Provider[]  $providers
         */
        return array_values(array_filter(
            (array) apply_filters('gds/llms/language_providers', $defaults),
            static fn (mixed $provider): bool => $provider instanceof Provider,
        ));
    }

    /**
     * The active multilingual provider, or null on a single-language site.
     */
    public static function active(): ?Provider
    {
        foreach (self::providers() as $provider) {
            if ($provider->isActive()) {
                return $provider;
            }
        }

        return null;
    }

    public static function isActive(): bool
    {
        return self::active() !== null;
    }

    public static function searchResult(Result $result, WP_Post $post): Result
    {
        $language = self::postLanguage($post);

        return $language !== '' ? $result->with(language: $language) : $result;
    }

    /**
     * Active language slugs/codes, none on a single-language site.
     *
     * @return string[]
     */
    public static function slugs(): array
    {
        return self::active()?->slugs() ?? [];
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
        return self::active()?->current() ?? '';
    }

    /**
     * A language's root URL.
     */
    public static function homeUrl(string $language): string
    {
        return self::active()?->homeUrl($language) ?? home_url('/');
    }

    /**
     * A language's WordPress locale, from a language slug/code or a locale;
     * the site's own for ''.
     */
    public static function locale(string $language): string
    {
        return self::active()?->locale($language) ?? ($language ?: get_locale());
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
        return self::active()?->alternateLinks() ?? '';
    }

    public static function postLanguage(WP_Post $post): string
    {
        return self::active()?->postLanguage($post) ?? '';
    }

    /**
     * Translated post IDs for a post across all active languages.
     *
     * @return int[]
     */
    public static function postTranslations(int $postId): array
    {
        if ($active = self::active()) {
            return $active->postTranslations($postId);
        }

        foreach (self::providers() as $provider) {
            $ids = $provider->postTranslations($postId);
            if ($ids !== []) {
                return $ids;
            }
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
        if ($active = self::active()) {
            return $active->termTranslations($termId, $taxonomy);
        }

        foreach (self::providers() as $provider) {
            $ids = $provider->termTranslations($termId, $taxonomy);
            if ($ids !== []) {
                return $ids;
            }
        }

        return [];
    }

    /**
     * Adjust `get_terms()` arguments to scope a query to `$language`.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public static function termQueryArgs(array $args, string $language): array
    {
        return self::active()?->termQueryArgs($args, $language) ?? $args;
    }

    public static function navMenuId(int $menuId): int
    {
        if ($menuId <= 0) {
            return $menuId;
        }

        return self::active()?->navMenuId($menuId) ?? $menuId;
    }

    /**
     * CSS classes on nav menu items that identify a language switcher.
     *
     * @return string[]
     */
    public static function menuSwitcherClasses(): array
    {
        $classes = [];
        foreach (self::providers() as $provider) {
            $classes = array_merge($classes, $provider->menuSwitcherClasses());
        }

        return array_values(array_unique($classes));
    }

    /**
     * Run $callback in the given language's context and WordPress locale,
     * restoring both afterwards.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withLanguage(string $language, callable $callback): mixed
    {
        $localeBefore = determine_locale();

        $run = static function () use ($language, $callback, $localeBefore): mixed {
            $targetLocale = self::locale($language);
            $switched = switch_to_locale($targetLocale);
            if (! $switched && $targetLocale !== determine_locale()) {
                $fallback = self::availableLocaleFallback($targetLocale);
                if ($fallback !== null) {
                    $switched = switch_to_locale($fallback);
                }
            }

            // If the provider changed determine_locale() to an uninstalled regional
            // locale (e.g. WPML switching to sv_FI), switch_to_locale() returns
            // false and never reloads textdomains; unload gds-llms so JIT picks up
            // the bundled translation for the new locale.
            $reloadedTextdomain = ! $switched && determine_locale() !== $localeBefore;
            if ($reloadedTextdomain) {
                unload_textdomain('gds-llms', true);
            }

            try {
                return $callback();
            } finally {
                if ($switched) {
                    restore_previous_locale();
                } elseif ($reloadedTextdomain) {
                    unload_textdomain('gds-llms', true);
                }
            }
        };

        $provider = self::active();

        return $provider ? $provider->withLanguage($language, $run) : $run();
    }

    public static function watchesOption(string $option): bool
    {
        foreach (self::providers() as $provider) {
            if (in_array($option, $provider->watchedOptions(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An installed WordPress locale sharing the same base language (e.g.
     * `sv_FI` -> `sv_SE`, `fi_FI` -> `fi`) when a regional locale has no core
     * language pack and switch_to_locale() returns false.
     */
    protected static function availableLocaleFallback(string $locale): ?string
    {
        $prefix = strstr($locale, '_', true);
        if ($prefix === false || $prefix === '') {
            return null;
        }

        $available = get_available_languages();
        if (in_array($prefix, $available, true)) {
            return $prefix;
        }

        sort($available);
        foreach ($available as $candidate) {
            if ($candidate !== $locale && str_starts_with($candidate, $prefix.'_')) {
                return $candidate;
            }
        }

        return null;
    }
}

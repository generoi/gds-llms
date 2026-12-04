<?php

namespace GeneroWP\Llms\Integrations;

use GeneroWP\Llms\Search\Filter;
use GeneroWP\Llms\Search\FilterContract;
use GeneroWP\Llms\Search\Provider;
use GeneroWP\Llms\Search\Request;
use GeneroWP\Llms\Search\Result;
use WP_Post;

/**
 * The site's languages, from Polylang where it runs. Without it the site has
 * one language, identified by '' throughout.
 */
class Polylang
{
    public static function register(): void
    {
        add_filter('gds/llms/search_filters', [self::class, 'searchFilters'], 10, 2);
        add_filter('gds/llms/search_query_args', [self::class, 'searchQueryArgs'], 10, 2);
        add_filter('gds/llms/search_result', [self::class, 'searchResult'], 10, 2);
        add_filter('gds/llms/search_advertisement', [self::class, 'searchAdvertisement']);
        add_filter('gds/llms/search_sentence', [self::class, 'searchSentence'], 10, 2);
    }

    /**
     * Expose `lang` as a standard Search filter when Polylang is active.
     *
     * @param  FilterContract[]  $filters
     * @return FilterContract[]
     */
    public static function searchFilters(array $filters, Provider $provider): array
    {
        $slugs = self::slugs();
        if ($slugs === []) {
            return $filters;
        }

        $filters[] = Filter::enum(
            name: 'lang',
            label: 'Language',
            values: $slugs,
            multiple: false,
            description: 'Filter by language code',
            apply: static function (array $args, mixed $value): array {
                $args['lang'] = (string) $value;

                return $args;
            },
        );

        return $filters;
    }

    /**
     * Default Polylang search queries to every language (`'lang' => ''`) unless
     * a specific `lang` filter was passed.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public static function searchQueryArgs(array $args, Request $request): array
    {
        if (self::isActive() && ! array_key_exists('lang', $args)) {
            $lang = $request->filter('lang', '');
            $args['lang'] = is_string($lang) ? $lang : '';
        }

        return $args;
    }

    public static function searchResult(Result $result, WP_Post $post): Result
    {
        if (! self::isActive()) {
            return $result;
        }

        $language = (string) pll_get_post_language($post->ID, 'slug');

        return $language !== '' ? $result->with(language: $language) : $result;
    }

    /**
     * @param  array{instructions: string, endpoint: string, method: string, documentation: string}  $advertisement
     * @return array{instructions: string, endpoint: string, method: string, documentation: string}
     */
    public static function searchAdvertisement(array $advertisement): array
    {
        if (count($languages = self::slugs()) > 1) {
            $advertisement['instructions'] .= sprintf(
                ' It searches every language; add &lang=%s to search one (%s).',
                $languages[0],
                implode(', ', $languages),
            );
        }

        return $advertisement;
    }

    public static function searchSentence(string $sentence, string $url): string
    {
        $languages = self::slugs();
        if (count($languages) <= 1) {
            return $sentence;
        }

        /* translators: 1: search URL, ending in `?q=`, 2: list of language codes */
        return sprintf(__('Search every page, in every language, at `%1$s` followed by your query; add `&lang=` and one of %2$s for one language.', 'gds-llms'), $url, wp_sprintf('%l', $languages));
    }

    public static function isActive(): bool
    {
        return function_exists('pll_languages_list');
    }

    /**
     * Active Polylang language slugs, none without it.
     *
     * @return string[]
     */
    public static function slugs(): array
    {
        if (! self::isActive()) {
            return [];
        }

        if (function_exists('PLL') && isset(PLL()->model)) {
            return array_map(
                static fn (\PLL_Language $language): string => (string) $language->slug,
                self::activeLanguages(),
            );
        }

        return pll_languages_list() ?: [];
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
        if (! function_exists('pll_current_language')) {
            return '';
        }

        return (string) (pll_current_language() ?: pll_default_language());
    }

    /**
     * A language's root URL, with its trailing slash.
     *
     * From the language's root rather than pll_home_url(), which returns the
     * language's static front page (`/fi/etusivu/`) where one is set.
     */
    public static function homeUrl(string $language): string
    {
        $object = self::language($language);

        return $object ? PLL()->links_model->home_url($object) : home_url('/');
    }

    /**
     * A language's WordPress locale, from a Polylang slug or a locale; the
     * site's own for ''.
     */
    public static function locale(string $language): string
    {
        $object = self::language($language);

        return $object ? $object->locale : ($language ?: get_locale());
    }

    /**
     * The name of a language in the current locale, from a Polylang slug or a
     * locale: "Swedish (Sweden)" in English, "ruotsi (Ruotsi)" in Finnish.
     *
     * Named from the locale rather than the slug: slugs are often country codes
     * (`se`, `ch`, `us`) that intl would read as Northern Sami, Chamorro or
     * nothing, and one language commonly appears once per market, so the region
     * is kept -- "German (Switzerland)", "German (Austria)". Polylang's own
     * `name` field is the endonym, which reads as a mistake inside a sentence
     * in another language. Without the intl extension the locale itself is a
     * tolerable fallback.
     */
    public static function languageName(string $language): string
    {
        return Languages::languageName($language);
    }

    /**
     * The page being viewed in each of its other languages, as the
     * `<link rel="alternate" hreflang>` tags Polylang prints in an HTML page's
     * head -- from the same get_translation_url(), so a post, an archive and
     * a term all resolve as they do there, and a missing translation is left
     * out.
     */
    public static function alternateLinks(): string
    {
        if (! self::isActive() || ! isset(PLL()->links)) {
            return '';
        }

        $html = '';
        foreach (self::activeLanguages() as $language) {
            if ($language->slug !== self::current() && ($url = PLL()->links->get_translation_url($language))) {
                $html .= sprintf('<link rel="alternate" hreflang="%s" href="%s">', esc_attr(str_replace('_', '-', $language->locale)), esc_url($url));
            }
        }

        return $html;
    }

    /**
     * Translated post IDs for a post across all languages.
     *
     * @return int[]
     */
    public static function postTranslations(int $postId): array
    {
        if ($postId <= 0 || ! function_exists('pll_get_post_translations')) {
            return [];
        }

        return array_values(array_unique(array_map('intval', pll_get_post_translations($postId))));
    }

    /**
     * Translated term IDs for a term across all languages.
     *
     * @return int[]
     */
    public static function termTranslations(int $termId): array
    {
        if ($termId <= 0 || ! function_exists('pll_get_term_translations')) {
            return [];
        }

        return array_values(array_unique(array_map('intval', pll_get_term_translations($termId))));
    }

    /**
     * Active Polylang languages, excluding ones deactivated in Polylang Pro.
     *
     * Polylang Pro's PLL_Active_Languages only filters deactivated languages
     * out for users who cannot edit posts, so WP-CLI and logged-in editors
     * still receive them from pll_languages_list() and get_languages_list().
     *
     * @return \PLL_Language[]
     */
    protected static function activeLanguages(): array
    {
        if (! self::isActive() || ! function_exists('PLL') || ! isset(PLL()->model)) {
            return [];
        }

        return array_values(array_filter(
            PLL()->model->get_languages_list(),
            static fn (\PLL_Language $language): bool => ! empty($language->active),
        ));
    }

    protected static function language(string $language): \PLL_Language|false
    {
        return $language && function_exists('PLL') ? PLL()->model->get_language($language) : false;
    }
}

<?php

namespace GeneroWP\Llms\Languages;

use GeneroWP\Llms\Search\Filter;
use GeneroWP\Llms\Search\FilterContract;
use GeneroWP\Llms\Search\Provider as SearchProvider;
use GeneroWP\Llms\Search\Request;
use WP_Post;

class PolylangProvider extends AbstractProvider
{
    public function isActive(): bool
    {
        return function_exists('pll_languages_list');
    }

    public function register(): void
    {
        add_filter('gds/llms/search_filters', [$this, 'searchFilters'], 10, 2);
        add_filter('gds/llms/search_query_args', [$this, 'searchQueryArgs'], 10, 2);
        add_filter('gds/llms/search_advertisement', [$this, 'searchAdvertisement']);
        add_filter('gds/llms/search_sentence', [$this, 'searchSentence'], 10, 2);
    }

    /**
     * Expose `lang` as a standard Search filter when Polylang is active.
     *
     * @param  FilterContract[]  $filters
     * @return FilterContract[]
     */
    public function searchFilters(array $filters, SearchProvider $provider): array
    {
        $slugs = $this->slugs();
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
    public function searchQueryArgs(array $args, Request $request): array
    {
        if ($this->isActive() && ! array_key_exists('lang', $args)) {
            $lang = $request->filter('lang', '');
            $args['lang'] = is_string($lang) ? $lang : '';
        }

        return $args;
    }

    /**
     * @param  array{instructions: string, endpoint: string, method: string, documentation: string}  $advertisement
     * @return array{instructions: string, endpoint: string, method: string, documentation: string}
     */
    public function searchAdvertisement(array $advertisement): array
    {
        if (count($languages = $this->slugs()) > 1) {
            $advertisement['instructions'] .= sprintf(
                ' It searches every language; add &lang=%s to search one (%s).',
                $languages[0],
                implode(', ', $languages),
            );
        }

        return $advertisement;
    }

    public function searchSentence(string $sentence, string $url): string
    {
        $languages = $this->slugs();
        if (count($languages) <= 1) {
            return $sentence;
        }

        /* translators: 1: search URL, ending in `?q=`, 2: list of language codes */
        return sprintf(__('Search every page, in every language, at `%1$s` followed by your query; add `&lang=` and one of %2$s for one language.', 'gds-llms'), $url, wp_sprintf('%l', $languages));
    }

    /**
     * Active Polylang language slugs, none without it.
     *
     * @return string[]
     */
    public function slugs(): array
    {
        if (! $this->isActive()) {
            return [];
        }

        if (function_exists('PLL') && isset(PLL()->model)) {
            return array_map(
                static fn (\PLL_Language $language): string => (string) $language->slug,
                $this->activeLanguages(),
            );
        }

        return pll_languages_list() ?: [];
    }

    public function current(): string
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
    public function homeUrl(string $language): string
    {
        $object = $this->language($language);

        return $object && isset(PLL()->links_model) ? PLL()->links_model->home_url($object) : home_url('/');
    }

    /**
     * A language's WordPress locale, from a Polylang slug or a locale; the
     * site's own for ''.
     */
    public function locale(string $language): string
    {
        $object = $this->language($language);

        return $object ? $object->locale : ($language ?: get_locale());
    }

    /**
     * The page being viewed in each of its other languages, as the
     * `<link rel="alternate" hreflang>` tags Polylang prints in an HTML page's
     * head -- from the same get_translation_url(), so a post, an archive and
     * a term all resolve as they do there, and a missing translation is left
     * out.
     */
    public function alternateLinks(): string
    {
        if (! $this->isActive() || ! isset(PLL()->links)) {
            return '';
        }

        $html = '';
        foreach ($this->activeLanguages() as $language) {
            if ($language->slug !== $this->current() && ($url = PLL()->links->get_translation_url($language))) {
                $html .= sprintf('<link rel="alternate" hreflang="%s" href="%s">', esc_attr(str_replace('_', '-', $language->locale)), esc_url($url));
            }
        }

        return $html;
    }

    public function postLanguage(WP_Post $post): string
    {
        if (! $this->isActive()) {
            return '';
        }

        return (string) pll_get_post_language($post->ID, 'slug');
    }

    public function postTranslations(int $postId): array
    {
        if ($postId <= 0 || ! function_exists('pll_get_post_translations')) {
            return [];
        }

        return array_values(array_unique(array_map('intval', pll_get_post_translations($postId))));
    }

    public function termTranslations(int $termId, string $taxonomy): array
    {
        if ($termId <= 0 || ! function_exists('pll_get_term_translations')) {
            return [];
        }

        return array_values(array_unique(array_map('intval', pll_get_term_translations($termId))));
    }

    public function termQueryArgs(array $args, string $language): array
    {
        if ($language !== '' && $this->isActive()) {
            $args['lang'] = $language;
        }

        return $args;
    }

    public function menuSwitcherClasses(): array
    {
        return ['lang-item', 'pll-parent-menu-item'];
    }

    public function watchedOptions(): array
    {
        return ['polylang'];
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
    protected function activeLanguages(): array
    {
        if (! $this->isActive() || ! function_exists('PLL') || ! isset(PLL()->model)) {
            return [];
        }

        return array_values(array_filter(
            PLL()->model->get_languages_list(),
            static fn (\PLL_Language $language): bool => ! empty($language->active),
        ));
    }

    protected function language(string $language): \PLL_Language|false
    {
        return $language && function_exists('PLL') && isset(PLL()->model) ? PLL()->model->get_language($language) : false;
    }
}

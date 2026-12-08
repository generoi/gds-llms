<?php

namespace GeneroWP\Llms\Languages;

use GeneroWP\Llms\Integrations\Relevanssi;
use GeneroWP\Llms\Search\Filter;
use GeneroWP\Llms\Search\FilterContract;
use GeneroWP\Llms\Search\Provider as SearchProvider;
use GeneroWP\Llms\Search\RelevanssiProvider;
use GeneroWP\Llms\Search\Request;
use GeneroWP\Llms\Search\WooCommerceProvider;
use WP_Post;
use WP_Term;

class PolylangProvider extends AbstractProvider
{
    /** @var array<string, string[]> */
    protected array $inactiveSlugsCache = [];

    public function isActive(): bool
    {
        return function_exists('pll_languages_list');
    }

    public function register(): void
    {
        add_filter('gds/llms/search_filters', [$this, 'searchFilters'], 10, 2);
        add_filter('gds/llms/search_query_args', [$this, 'searchQueryArgs'], 10, 3);
        add_filter('gds/llms/search_post_visible', [$this, 'searchPostVisible'], 10, 2);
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
     * Default Polylang search queries to every active language (`'lang' => ''`)
     * unless a specific `lang` filter was passed, excluding posts assigned to
     * deactivated Polylang Pro languages while keeping untranslated post types.
     *
     * When a specific `lang` is requested on a WP_Query-backed search that
     * includes untranslated post types, replace `$args['lang']` with an
     * explicit `language` `tax_query`: Polylang's `PLL_Query` otherwise either
     * drops untranslated posts on the default language or strips `lang` when
     * only untranslated post types are queried.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function searchQueryArgs(array $args, Request $request, ?SearchProvider $provider = null): array
    {
        if (! $this->isActive()) {
            return $args;
        }

        if (! array_key_exists('lang', $args)) {
            $lang = $request->filter('lang', '');
            $args['lang'] = is_string($lang) ? $lang : '';
        }

        if ($args['lang'] !== '') {
            $usesRelevanssi = ($provider instanceof RelevanssiProvider
                || ($provider instanceof WooCommerceProvider && $provider->usesRelevanssi()))
                && $request->query !== ''
                && Relevanssi::isActive();
            $hasUntranslated = $this->hasUntranslatedPostType($args);

            // Rewrite `$args['lang']` to an explicit `language` `tax_query` in
            // two cases:
            // 1. Relevanssi keyword searches: RelevanssiProvider calls
            //    `parse_query()` + `relevanssi_do_query()` without firing
            //    `pre_get_posts`, so Polylang's `PLL_Query` never translates
            //    `$args['lang']` into a taxonomy query and Relevanssi returns
            //    results from every language.
            // 2. WP_Query-backed searches with untranslated post types:
            //    `PLL_Query` otherwise drops untranslated posts on the default
            //    language or strips `lang` when only untranslated types match.
            if (taxonomy_exists('language') && ($usesRelevanssi || $hasUntranslated)) {
                $lang = (string) $args['lang'];
                $default = function_exists('pll_default_language') ? (string) pll_default_language() : '';
                $args['lang'] = '';

                $clause = $hasUntranslated && $lang === $default
                    ? [
                        'relation' => 'OR',
                        [
                            'taxonomy' => 'language',
                            'field' => 'slug',
                            'terms' => [$lang],
                        ],
                        [
                            'taxonomy' => 'language',
                            'operator' => 'NOT EXISTS',
                        ],
                    ]
                    : [
                        'taxonomy' => 'language',
                        'field' => 'slug',
                        'terms' => [$lang],
                    ];

                $args = $this->appendTaxQuery($args, $clause);
            }

            return $args;
        }

        $inactive = $this->inactiveSlugs();
        if ($inactive === []) {
            return $args;
        }

        return $this->appendTaxQuery($args, [
            'taxonomy' => 'language',
            'field' => 'slug',
            'terms' => $inactive,
            'operator' => 'NOT IN',
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    protected function hasUntranslatedPostType(array $args): bool
    {
        if (! function_exists('pll_is_translated_post_type')) {
            return false;
        }

        foreach ((array) ($args['post_type'] ?? []) as $postType) {
            if (is_string($postType) && $postType !== '' && $postType !== 'any' && ! pll_is_translated_post_type($postType)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $clause
     * @return array<string, mixed>
     */
    protected function appendTaxQuery(array $args, array $clause): array
    {
        $taxQuery = isset($args['tax_query']) && is_array($args['tax_query']) ? $args['tax_query'] : [];
        if (($taxQuery['relation'] ?? null) === 'OR') {
            $args['tax_query'] = [
                'relation' => 'AND',
                $clause,
                $taxQuery,
            ];
        } else {
            $taxQuery[] = $clause;
            $args['tax_query'] = $taxQuery;
        }

        return $args;
    }

    /**
     * Hide posts in deactivated Polylang Pro languages from search results
     * even when a provider (such as Relevanssi) bypasses `tax_query`.
     *
     * Reads raw `language` taxonomy terms when registered because Polylang
     * Pro's `Languages_Proxy` makes `pll_get_post_language()` return `false`
     * for deactivated languages on anonymous frontend requests.
     */
    public function searchPostVisible(bool $visible, WP_Post $post): bool
    {
        if (! $visible || ! $this->isActive()) {
            return $visible;
        }

        if ($this->inactiveSlugs() === []) {
            return true;
        }

        $active = $this->slugs();
        if ($active === []) {
            return true;
        }

        if (taxonomy_exists('language')) {
            $terms = get_the_terms($post, 'language');
            if (is_array($terms) && $terms !== []) {
                $slugs = array_map(static fn (WP_Term $term): string => $term->slug, $terms);

                return array_intersect($slugs, $active) !== [];
            }
        }

        $language = $this->postLanguage($post);
        if ($language === '') {
            return true;
        }

        return in_array($language, $active, true);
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
        if (! $this->isActive() || ! function_exists('pll_get_post_language')) {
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

    public function withLanguage(string $language, callable $callback): mixed
    {
        if ($language === '' || ! $this->isActive() || ! function_exists('PLL') || ! isset(PLL()->model)) {
            return $callback();
        }

        $target = $this->language($language);
        if (! $target) {
            return $callback();
        }

        $pll = PLL();
        $hadCurlang = property_exists($pll, 'curlang');
        $previous = $hadCurlang ? $pll->curlang : null;
        $pll->curlang = $target;

        try {
            return $callback();
        } finally {
            $pll->curlang = $previous;
        }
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

    /**
     * Slugs of languages deactivated in Polylang Pro.
     *
     * Checks both `get_languages_list()` (which retains inactive languages with
     * `active = false` for editors and WP-CLI) and the `language` taxonomy
     * itself (because Polylang Pro's `Languages_Proxy` strips inactive
     * languages from `get_languages_list()` for anonymous visitors).
     *
     * @return string[]
     */
    protected function inactiveSlugs(): array
    {
        if (! $this->isActive()) {
            return [];
        }

        $active = $this->slugs();
        $cacheKey = implode("\0", $active);
        if (array_key_exists($cacheKey, $this->inactiveSlugsCache)) {
            return $this->inactiveSlugsCache[$cacheKey];
        }

        $inactive = [];

        if (function_exists('PLL') && isset(PLL()->model)) {
            foreach (PLL()->model->get_languages_list() as $language) {
                if (empty($language->active) && $language->slug !== '') {
                    $inactive[] = (string) $language->slug;
                }
            }
        }

        if (taxonomy_exists('language')) {
            $terms = get_terms([
                'taxonomy' => 'language',
                'hide_empty' => false,
                'fields' => 'slugs',
                'lang' => '',
            ]);

            if (is_array($terms)) {
                foreach ($terms as $slug) {
                    if ($slug !== '' && ! in_array($slug, $active, true)) {
                        $inactive[] = $slug;
                    }
                }
            }
        }

        return $this->inactiveSlugsCache[$cacheKey] = array_values(array_unique($inactive));
    }

    protected function language(string $language): \PLL_Language|false
    {
        return $language && function_exists('PLL') && isset(PLL()->model) ? PLL()->model->get_language($language) : false;
    }
}

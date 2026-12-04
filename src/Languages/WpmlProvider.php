<?php

namespace GeneroWP\Llms\Languages;

use WP_Post;

class WpmlProvider extends AbstractProvider
{
    /**
     * Detected by WPML's own version constant rather than `wpml_*` hooks,
     * which Polylang Pro's compatibility layer also registers.
     */
    public function isActive(): bool
    {
        return defined('ICL_SITEPRESS_VERSION');
    }

    /**
     * Active, non-hidden WPML language codes, none without WPML.
     *
     * @return string[]
     */
    public function slugs(): array
    {
        if (! $this->isActive()) {
            return [];
        }

        return array_map('strval', array_keys($this->activeLanguages()));
    }

    public function current(): string
    {
        if (! $this->isActive()) {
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
    public function homeUrl(string $language): string
    {
        if (! $this->isActive() || $language === '') {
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
    public function locale(string $language): string
    {
        if ($this->isActive() && $language !== '') {
            $languages = $this->activeLanguages();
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
    public function alternateLinks(): string
    {
        if (! $this->isActive()) {
            return '';
        }

        $current = $this->current();
        $hidden = $this->hiddenLanguages();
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

    public function postLanguage(WP_Post $post): string
    {
        if (! $this->isActive()) {
            return '';
        }

        $details = apply_filters('wpml_post_language_details', null, $post->ID);

        return is_array($details) && is_string($details['language_code'] ?? null) ? $details['language_code'] : '';
    }

    /**
     * Resolve a nav menu ID to the current WPML language when `auto_adjust_ids`
     * is disabled (where get_nav_menu_locations() returns the default
     * language's menu ID).
     */
    public function navMenuId(int $menuId): int
    {
        if (! $this->isActive() || $menuId <= 0) {
            return $menuId;
        }

        $translated = apply_filters('wpml_object_id', $menuId, 'nav_menu', true, $this->current() ?: null);

        return is_numeric($translated) && (int) $translated > 0 ? (int) $translated : $menuId;
    }

    public function postTranslations(int $postId): array
    {
        if (! $this->isActive() || $postId <= 0) {
            return [];
        }

        $postType = get_post_type($postId);
        if (! is_string($postType) || $postType === '') {
            return [];
        }

        return $this->objectTranslations($postId, $postType);
    }

    public function termTranslations(int $termId, string $taxonomy): array
    {
        if (! $this->isActive() || $termId <= 0 || $taxonomy === '') {
            return [];
        }

        return $this->objectTranslations($termId, $taxonomy);
    }

    public function menuSwitcherClasses(): array
    {
        return ['wpml-ls-item', 'wpml-ls-menu-item'];
    }

    public function withLanguage(string $language, callable $callback): mixed
    {
        $switched = false;
        if ($language !== '' && $this->isActive()) {
            $rawCurrent = apply_filters('wpml_current_language', null);
            if ($rawCurrent !== $language) {
                do_action('wpml_switch_language', $language);
                $switched = true;
            }
        }

        try {
            return $callback();
        } finally {
            if ($switched) {
                do_action('wpml_switch_language', null);
            }
        }
    }

    public function watchedOptions(): array
    {
        return ['icl_sitepress_settings'];
    }

    /**
     * @return int[]
     */
    protected function objectTranslations(int $objectId, string $type): array
    {
        $ids = [];
        foreach ($this->slugs() as $language) {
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
    protected function activeLanguages(): array
    {
        if (! $this->isActive()) {
            return [];
        }

        $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
        if (! is_array($languages)) {
            return [];
        }

        $hidden = $this->hiddenLanguages();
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
    protected function hiddenLanguages(): array
    {
        $hidden = apply_filters('wpml_setting', [], 'hidden_languages');

        return is_array($hidden) ? array_values(array_filter(array_map('strval', $hidden))) : [];
    }
}

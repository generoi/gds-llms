<?php

namespace GeneroWP\Llms\Languages;

use WP_Post;

/**
 * Contract for a multilingual plugin integration (Polylang, WPML, or a custom
 * provider registered via `gds/llms/language_providers`).
 */
interface Provider
{
    public function isActive(): bool;

    /**
     * Register any plugin-specific WordPress hooks (e.g. search language
     * filtering).
     */
    public function register(): void;

    /**
     * Active, public language slugs/codes, or [] when inactive.
     *
     * @return string[]
     */
    public function slugs(): array;

    /**
     * Current language slug/code (falling back to the default language when
     * active), or '' when inactive.
     */
    public function current(): string;

    /**
     * A language's root URL (domain, directory prefix, or query parameter).
     */
    public function homeUrl(string $language): string;

    /**
     * A language's WordPress locale, from a language slug/code or a locale;
     * the site's own for ''.
     */
    public function locale(string $language): string;

    /**
     * `<link rel="alternate" hreflang>` tags for the page being viewed in each
     * of its other active languages.
     */
    public function alternateLinks(): string;

    /**
     * The language slug/code of a post (for search results), or '' when unknown.
     */
    public function postLanguage(WP_Post $post): string;

    /**
     * Translated post IDs for a post across all active languages.
     *
     * @return int[]
     */
    public function postTranslations(int $postId): array;

    /**
     * Translated term IDs for a term across all active languages.
     *
     * @return int[]
     */
    public function termTranslations(int $termId, string $taxonomy): array;

    /**
     * Adjust `get_terms()` arguments to scope a query to `$language`.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function termQueryArgs(array $args, string $language): array;

    /**
     * Resolve a nav menu ID to the current language when the plugin does not
     * adjust `get_nav_menu_locations()` automatically.
     */
    public function navMenuId(int $menuId): int;

    /**
     * CSS classes on nav menu items that identify this plugin's language
     * switcher, so llms.txt skips them.
     *
     * @return string[]
     */
    public function menuSwitcherClasses(): array;

    /**
     * Run $callback in this plugin's language context for $language, restoring
     * afterwards. WordPress locale switching is handled by Languages::withLanguage().
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLanguage(string $language, callable $callback): mixed;

    /**
     * Options whose changes should flush the cached llms.txt.
     *
     * @return string[]
     */
    public function watchedOptions(): array;
}

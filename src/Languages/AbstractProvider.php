<?php

namespace GeneroWP\Llms\Languages;

use WP_Post;

/**
 * Base multilingual provider with safe no-op defaults so concrete and custom
 * providers only override the capabilities their plugin exposes.
 */
abstract class AbstractProvider implements Provider
{
    public function register(): void {}

    public function slugs(): array
    {
        return [];
    }

    public function current(): string
    {
        return '';
    }

    public function homeUrl(string $language): string
    {
        return home_url('/');
    }

    public function locale(string $language): string
    {
        return $language ?: get_locale();
    }

    public function alternateLinks(): string
    {
        return '';
    }

    public function postLanguage(WP_Post $post): string
    {
        return '';
    }

    public function postTranslations(int $postId): array
    {
        return [];
    }

    public function termTranslations(int $termId, string $taxonomy): array
    {
        return [];
    }

    public function termQueryArgs(array $args, string $language): array
    {
        return $args;
    }

    public function navMenuId(int $menuId): int
    {
        return $menuId;
    }

    public function menuSwitcherClasses(): array
    {
        return [];
    }

    public function withLanguage(string $language, callable $callback): mixed
    {
        return $callback();
    }

    public function watchedOptions(): array
    {
        return [];
    }
}

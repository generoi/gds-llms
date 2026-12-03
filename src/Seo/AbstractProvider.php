<?php

namespace GeneroWP\Llms\Seo;

use WP_Post;
use WP_Term;

/**
 * Base SEO provider with safe no-op defaults so concrete and custom providers
 * only override the capabilities their SEO plugin exposes.
 */
abstract class AbstractProvider implements Provider
{
    public function register(): void {}

    public function isNoindex(WP_Post|WP_Term $object): bool
    {
        return false;
    }

    public function description(int $postId): ?string
    {
        return '';
    }

    public function postDescription(WP_Post $post): string
    {
        return '';
    }

    public function homeDescription(): string
    {
        return '';
    }

    public function sitemapUrl(): string
    {
        return '';
    }

    public function head(?WP_Post $post = null): ?array
    {
        return null;
    }

    public function handlesLlmsTxt(): bool
    {
        return false;
    }

    public function watchedOptions(): array
    {
        return [];
    }

    public function watchesPostMeta(string $key): bool
    {
        return false;
    }

    public function watchesTermMeta(string $key): bool
    {
        return false;
    }
}

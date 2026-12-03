<?php

namespace GeneroWP\Llms\Seo;

use WP_Post;
use WP_Term;

/**
 * Registry and facade for SEO plugin providers (Yoast SEO, Rank Math, The SEO
 * Framework, and custom providers added through `gds/llms/seo_providers`).
 */
class Seo
{
    public static function register(): void
    {
        add_filter('gds/llms/search_result_description', [self::class, 'searchDescription'], 10, 2);

        // Register provider hooks after the theme has loaded so custom
        // providers hooked on `gds/llms/seo_providers` can register too.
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
     * All registered SEO providers, in priority order.
     *
     * @return Provider[]
     */
    public static function providers(): array
    {
        $defaults = [
            new YoastProvider,
            new RankMathProvider,
            new TheSeoFrameworkProvider,
        ];

        /**
         * Registered SEO plugin providers. Add a custom `Seo\Provider` for
         * another SEO plugin (SEOPress, All in One SEO, etc.) or reorder them.
         *
         * @param  Provider[]  $providers
         */
        return array_values(array_filter(
            (array) apply_filters('gds/llms/seo_providers', $defaults),
            static fn (mixed $provider): bool => $provider instanceof Provider,
        ));
    }

    /**
     * Providers whose underlying SEO plugin is active on this site.
     *
     * @return Provider[]
     */
    public static function active(): array
    {
        return array_values(array_filter(
            self::providers(),
            static fn (Provider $provider): bool => $provider->isActive(),
        ));
    }

    public static function searchDescription(string $description, WP_Post $post): string
    {
        return $description !== '' ? $description : self::postDescription($post);
    }

    public static function isNoindex(mixed $object): bool
    {
        if (! ($object instanceof WP_Post || $object instanceof WP_Term)) {
            return false;
        }

        foreach (self::active() as $provider) {
            if ($provider->isNoindex($object)) {
                return true;
            }
        }

        return false;
    }

    public static function description(int $postId): ?string
    {
        $description = '';

        foreach (self::active() as $provider) {
            $result = $provider->description($postId);

            if ($result === null) {
                return null;
            }

            if ($description === '' && $result !== '') {
                $description = $result;
            }
        }

        return $description;
    }

    public static function postDescription(WP_Post $post): string
    {
        foreach (self::active() as $provider) {
            if (($description = $provider->postDescription($post)) !== '') {
                return $description;
            }
        }

        return '';
    }

    public static function homeDescription(): string
    {
        foreach (self::active() as $provider) {
            if (($description = $provider->homeDescription()) !== '') {
                return $description;
            }
        }

        return '';
    }

    public static function sitemapUrl(): string
    {
        foreach (self::active() as $provider) {
            if (($url = $provider->sitemapUrl()) !== '') {
                return $url;
            }
        }

        return '';
    }

    /**
     * @return array{title: string, description: string, image: string, schema: array<mixed>}|null
     */
    public static function head(?WP_Post $post = null): ?array
    {
        foreach (self::active() as $provider) {
            if (($head = $provider->head($post)) !== null) {
                return $head;
            }
        }

        return null;
    }

    public static function handlesLlmsTxt(): bool
    {
        foreach (self::active() as $provider) {
            if ($provider->handlesLlmsTxt()) {
                return true;
            }
        }

        return false;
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

    public static function watchesPostMeta(string $key): bool
    {
        foreach (self::providers() as $provider) {
            if ($provider->watchesPostMeta($key)) {
                return true;
            }
        }

        return false;
    }

    public static function watchesTermMeta(string $key): bool
    {
        foreach (self::providers() as $provider) {
            if ($provider->watchesTermMeta($key)) {
                return true;
            }
        }

        return false;
    }
}

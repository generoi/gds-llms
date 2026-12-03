<?php

namespace GeneroWP\Llms\Integrations;

use Genero\Sage\CacheTags\CacheTags as SageCacheTags;
use Genero\Sage\CacheTags\Tags\CoreTags;
use Genero\Sage\CacheTags\Tags\SiteTags;
use Genero\Sage\CacheTags\Util;

/**
 * Cache tags for the responses this package sends, when the site runs
 * generoi/sage-cachetags. Without it the responses are left to whatever page
 * cache the host has, and may lag an edit until that cache expires.
 */
class CacheTags
{
    /**
     * A markdown page is a full render, so sage-cachetags collects its tags and
     * sends the header as for any page -- but saves them under the HTML URL the
     * request was rewritten to. The markdown URL needs its own row, or a purge
     * by URL would leave it in the cache.
     */
    public static function saveUrl(string $url): void
    {
        $cacheTags = class_exists(SageCacheTags::class) ? SageCacheTags::getInstance() : null;

        if (! $cacheTags || ! self::isCacheableRequest()) {
            return;
        }

        if ($url === '') {
            throw new \LogicException('Cache tags saved without a URL to save them under.');
        }

        $cacheTags->save($url);
    }

    /**
     * The URL sage-cachetags stores the current page under. Releases up to
     * v2.5.3 store the bare path; later ones the query string as well, sorted
     * and without tracking parameters, so a purge by URL matches the cached
     * variant.
     */
    public static function currentUrl(string $fallback): string
    {
        return class_exists(Util::class) ? Util::currentUrl() : $fallback;
    }

    /**
     * llms.txt exits before `wp_footer`, which is where sage-cachetags saves the
     * URL and writes the header for a normal page, so both happen here.
     *
     * It also exits before `template_redirect:10`, which is where the Site action
     * would otherwise attach the bare `site:N` key. That key is the only one
     * `cachetags:flush` purges, and deploys run a flush after every release --
     * without it a code change here would sit in the CDN until it expired.
     *
     * Cache-Control is CacheControl's: the theme's where it sets one.
     *
     * @param  callable(): array<mixed>  $tags  only called when sage-cachetags is running
     */
    public static function send(callable $tags, string $url): void
    {
        $cacheTags = class_exists(SageCacheTags::class) ? SageCacheTags::getInstance() : null;

        if (! $cacheTags) {
            return;
        }

        // The same verdict sage-cachetags applies to a page: logged-in users,
        // previews and the admin bar are never cached at the edge.
        if (! self::isCacheableRequest()) {
            if (! defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }

            return;
        }

        $cacheTags->add(SiteTags::sites(), $tags());

        if ($url === '') {
            throw new \LogicException('Cache tags sent without a URL to save them under.');
        }

        $cacheTags->save($url);

        self::sendHeaders($cacheTags);
    }

    /**
     * The tags as headers only, for a response whose URL is not worth a row
     * in the store: a search, one per query, which would grow it without
     * limit. A CDN purging by tag drops it with the posts it lists; a cache
     * purging by URL only, Kinsta's, waits for it to expire.
     *
     * @param  callable(): array<mixed>  $tags  only called when sage-cachetags is running
     */
    public static function sendTags(callable $tags): void
    {
        $cacheTags = class_exists(SageCacheTags::class) ? SageCacheTags::getInstance() : null;

        if (! $cacheTags) {
            return;
        }

        if (! self::isCacheableRequest()) {
            if (! defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }

            return;
        }

        $cacheTags->add(SiteTags::sites(), $tags());
        self::sendHeaders($cacheTags);
    }

    protected static function sendHeaders(SageCacheTags $cacheTags): void
    {
        $tagList = $cacheTags->get();
        if (! $tagList) {
            return;
        }

        foreach (self::headers($cacheTags->httpHeader) as $header => $separator) {
            header(sprintf('%s: %s', $header, implode($separator, $tagList)));
        }
    }

    /**
     * The configured headers mapped to their separator, as sage-cachetags'
     * HttpHeader action reads them: v3 takes a name, a list of names, or names
     * mapped to separators (e.g. Cloudflare's Cache-Tag needs commas).
     *
     * @param  string|array<int|string, string>|null  $httpHeader
     * @return array<string, string>
     */
    protected static function headers(string|array|null $httpHeader): array
    {
        $headers = [];
        foreach ((array) $httpHeader as $name => $separator) {
            if (is_int($name)) {
                [$name, $separator] = [$separator, ' '];
            }
            if ($name) {
                $headers[$name] = $separator;
            }
        }

        return $headers;
    }

    /**
     * Option tags, which sage-cachetags only has after v2.5.3.
     *
     * @param  string[]  $options
     * @return array<mixed>
     */
    public static function options(array $options): array
    {
        return method_exists(CoreTags::class, 'option') ? CoreTags::option($options) : [];
    }

    /**
     * The tags cleared by any change to a post of these types, which
     * sage-cachetags only has after v2.5.3; before it, by one being published
     * or unpublished.
     *
     * @param  string[]  $postTypes
     * @return array<mixed>
     */
    public static function anyArchive(array $postTypes): array
    {
        if (! class_exists(CoreTags::class)) {
            return [];
        }

        return method_exists(CoreTags::class, 'anyArchive') ? CoreTags::anyArchive($postTypes) : CoreTags::archive($postTypes);
    }

    /**
     * sage-cachetags' own verdict where it has one; it arrived after v2.5.3,
     * which the fleet runs and which tags every request. Without it, the two
     * cases that must never reach the edge.
     */
    protected static function isCacheableRequest(): bool
    {
        return method_exists(Util::class, 'isCacheableRequest')
            ? Util::isCacheableRequest()
            : ! is_user_logged_in() && ! is_preview();
    }
}

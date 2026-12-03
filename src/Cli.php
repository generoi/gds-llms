<?php

namespace GeneroWP\Llms;

use GeneroWP\Llms\Search\Endpoint as SearchEndpoint;
use WP_CLI;

/**
 * WP-CLI diagnostics for /.well-known/search:
 *
 *   wp gds-llms search --info
 *   wp gds-llms search "autonostin" --filter=type=product --sort=price_asc
 */
class Cli
{
    public static function register(): void
    {
        if (! class_exists(WP_CLI::class)) {
            return;
        }

        WP_CLI::add_command('gds-llms search', [self::class, 'search']);
    }

    /**
     * Inspect or run a /.well-known/search query against the active provider.
     *
     * ## OPTIONS
     *
     * [<query>]
     * : Search query string (omit when using --info or filter-only queries).
     *
     * [--info]
     * : Show active provider, registered filters, sorts, cache status and advertisement.
     *
     * [--filter=<pairs>]
     * : Filter parameter(s) as key=value (comma-separate multiple pairs, e.g. type=product,in_stock=true).
     *
     * [--sort=<sort>]
     * : Sort key (e.g. relevance, date, price_asc).
     *
     * [--page=<page>]
     * : Result page number.
     *
     * [--lang=<lang>]
     * : Language code (when Polylang is active).
     *
     * @param  string[]  $args
     * @param  array<string, mixed>  $assocArgs
     */
    public static function search(array $args, array $assocArgs): void
    {
        if (! empty($assocArgs['info'])) {
            WP_CLI::line(self::infoText());

            return;
        }

        $params = self::parseParams($args, $assocArgs);
        $result = (new SearchEndpoint)->handle($params);

        WP_CLI::line(sprintf(
            '# HTTP %d | tokens=%s | cached=%s',
            $result['status'],
            $result['headers']['X-Markdown-Tokens'] ?? '0',
            $result['cached'] ? 'yes' : 'no',
        ));
        WP_CLI::line('');
        WP_CLI::line(rtrim($result['body']));
    }

    /**
     * Format a diagnostic summary of the site's /.well-known/search setup.
     */
    public static function infoText(): string
    {
        $enabled = SearchEndpoint::isEnabled();
        $provider = SearchEndpoint::provider();
        $ad = SearchEndpoint::advertisement($provider);
        $extCache = wp_using_ext_object_cache();

        $lines = [
            'Enabled: '.($enabled ? 'yes' : 'no'),
            'Endpoint: '.SearchEndpoint::endpoint(),
            'Provider: '.$provider::class,
            'Natural language: '.(SearchEndpoint::supportsNaturalLanguage($provider) ? 'yes' : 'no'),
            'External object cache: '.($extCache ? 'active (group: '.SearchEndpoint::CACHE_GROUP.')' : 'inactive'),
            'Search engines: '.(get_option('blog_public') ? 'allowed' : 'discouraged (blog_public=0; Yoast/Rank Math may mark all posts noindex)'),
            'Sorts: '.implode(', ', $provider->sorts()),
            'Instructions: '.$ad['instructions'],
            '',
            'Filters:',
        ];

        $filters = $provider->filters();
        if ($filters === []) {
            $lines[] = '- (none)';
        } else {
            foreach ($filters as $filter) {
                $lines[] = $filter->describe();
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Turn WP-CLI positional + associative arguments into Endpoint::handle() params.
     *
     * @param  string[]  $args
     * @param  array<string, mixed>  $assocArgs
     * @return array<string, mixed>
     */
    public static function parseParams(array $args, array $assocArgs): array
    {
        $params = [];

        if (isset($args[0]) && $args[0] !== '') {
            $params['q'] = $args[0];
        }

        if (isset($assocArgs['filter']) && is_string($assocArgs['filter']) && $assocArgs['filter'] !== '') {
            foreach (explode(',', $assocArgs['filter']) as $pair) {
                $parts = explode('=', $pair, 2);
                if (count($parts) === 2) {
                    $key = trim($parts[0]);
                    $value = trim($parts[1]);
                    if ($key !== '') {
                        $params[$key] = isset($params[$key])
                            ? $params[$key].','.$value
                            : $value;
                    }
                }
            }
        }

        foreach (['sort', 'page', 'lang'] as $key) {
            if (isset($assocArgs[$key]) && is_scalar($assocArgs[$key]) && (string) $assocArgs[$key] !== '') {
                $params[$key] = (string) $assocArgs[$key];
            }
        }

        return $params;
    }
}

<?php

namespace GeneroWP\Llms\Search;

use Genero\Sage\CacheTags\Tags\CoreTags;
use GeneroWP\Llms\CacheControl;
use GeneroWP\Llms\Format;
use GeneroWP\Llms\Integrations\CacheTags;
use GeneroWP\Llms\Integrations\Polylang;
use GeneroWP\Llms\Integrations\RankMath;
use GeneroWP\Llms\Integrations\Relevanssi;
use GeneroWP\Llms\Integrations\Yoast;
use GeneroWP\Llms\Markdown\Converter;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Markdown\Listings;
use GeneroWP\Llms\Robots;
use InvalidArgumentException;
use WP;
use WP_Post;
use WP_Query;

/**
 * Cloudflare's Search for Agents at `/.well-known/search`.
 *
 * Transport, discovery metadata, caching headers, parameter validation and
 * Markdown formatting live here; actual retrieval is delegated to a
 * Search\Provider (Relevanssi when active, else WordPressProvider, or a
 * site-registered FacetWP / custom provider via `gds/llms/search_provider`).
 *
 * Answered last on template_redirect, as the markdown is, so a login wall
 * that redirects there stops it too.
 */
class Endpoint
{
    public const PATH = '.well-known/search';

    public const DOCUMENTATION = 'https://developers.cloudflare.com/ai-search/how-to/search-for-agents/';

    public const PER_PAGE = 10;

    /**
     * Longer queries are cut here: nothing that long is a search, and the
     * query is echoed in the heading.
     */
    public const MAX_QUERY = 200;

    /**
     * Maximum HTTP QUERY request body size in bytes.
     */
    public const MAX_BODY = 4096;

    public function register(): void
    {
        add_action('parse_request', [$this, 'maybeTakeOver']);
        add_action('wp_head', [$this, 'printMetaTags']);
        // After a site's own fields, so the block closes the frontmatter.
        add_filter('gds/llms/frontmatter', [$this, 'addFrontmatter'], 20);
    }

    public static function isEnabled(): bool
    {
        /**
         * Whether the site answers /.well-known/search and advertises it.
         *
         * @param  bool  $enabled
         */
        return (bool) apply_filters('gds/llms/search_enabled', true);
    }

    /**
     * The active search provider: Relevanssi where active, else WordPressProvider,
     * filterable so a site can plug in FacetWPProvider or an external engine.
     */
    public static function provider(): Provider
    {
        $default = Relevanssi::isActive() ? new RelevanssiProvider : new WordPressProvider;

        /**
         * The search provider handling /.well-known/search requests.
         *
         * @param  Provider  $provider
         */
        return apply_filters('gds/llms/search_provider', $default);
    }

    /**
     * The endpoint with Cloudflare's literal `{query}` placeholder, which an
     * agent replaces with its URL-encoded query.
     */
    public static function endpoint(): string
    {
        return home_url('/'.self::PATH).'?q={query}';
    }

    /**
     * What the meta tags and the frontmatter tell an agent, derived from the
     * active provider's real capabilities and registered filters.
     *
     * @return array{instructions: string, endpoint: string, method: string, documentation: string}
     */
    public static function advertisement(?Provider $provider = null): array
    {
        $provider ??= self::provider();
        $mode = $provider->supportsNaturalLanguage()
            ? 'keywords, filters or natural-language queries'
            : 'keywords or filters';

        $instructions = sprintf(
            'Use this search API to find relevant content across this site with %s, instead of crawling individual pages. Results are returned in Markdown.',
            $mode,
        );

        if (count($languages = Polylang::slugs()) > 1) {
            $instructions .= sprintf(' It searches every language; add &lang=%s to search one (%s).', $languages[0], implode(', ', $languages));
        }

        $filterNames = array_map(static fn (Filter $filter) => $filter->name, $provider->filters());
        if ($filterNames !== []) {
            $instructions .= sprintf(' Filters: %s.', implode(', ', $filterNames));
        }

        return [
            'instructions' => $instructions,
            'endpoint' => self::endpoint(),
            'method' => 'GET',
            'documentation' => self::DOCUMENTATION,
        ];
    }

    public function printMetaTags(): void
    {
        if (! self::isEnabled()) {
            return;
        }

        foreach (self::advertisement() as $name => $content) {
            // esc_attr() rather than esc_url(), which would strip the placeholder's braces.
            printf('<meta name="agent:%s" content="%s" />'."\n", esc_attr($name), esc_attr($content));
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function addFrontmatter(array $fields): array
    {
        if (self::isEnabled()) {
            $fields['agent'] = self::advertisement();
        }

        return $fields;
    }

    public function isRequested(WP $wp): bool
    {
        return $wp->request === self::PATH;
    }

    /**
     * Take over `/.well-known/search` before WordPress turns it into a 404 or
     * canonical redirect guess, without running a wasted front-page SQL query.
     * The response is still sent last on template_redirect so login walls run.
     */
    public function maybeTakeOver(WP $wp): void
    {
        if (! self::isEnabled() || ! $this->isRequested($wp)) {
            return;
        }

        $wp->query_vars = [];
        add_filter('redirect_canonical', '__return_false');
        add_filter('pre_handle_404', '__return_true');
        add_filter('posts_pre_query', [$this, 'shortCircuitMainQuery'], 10, 2);
        // Last, so every gate on template_redirect has had its say.
        add_action('template_redirect', [$this, 'send'], PHP_INT_MAX);
    }

    /**
     * Skip the main front-page SQL query on search endpoint requests.
     *
     * @param  WP_Post[]|int[]|null  $posts
     * @return WP_Post[]|int[]|null
     */
    public function shortCircuitMainQuery(?array $posts, WP_Query $query): ?array
    {
        if ($query->is_main_query()) {
            remove_filter('posts_pre_query', [$this, 'shortCircuitMainQuery'], 10);

            return [];
        }

        return $posts;
    }

    public function send(): never
    {
        $result = $this->handle($this->rawParams());

        status_header($result['status']);
        foreach ($result['headers'] as $name => $value) {
            header($name.': '.$value);
        }
        CacheControl::send(CacheControl::searchValue());

        // Tags only: a row per query in sage-cachetags' store would grow it
        // without limit, so a cache that purges by URL lets these expire.
        if ($result['status'] === 200 && $result['response'] instanceof Response) {
            $searchResponse = $result['response'];
            CacheTags::sendTags(fn () => [
                CoreTags::posts($searchResponse->postIds()),
                CacheTags::anyArchive(WordPressProvider::postTypes()),
                ...$searchResponse->cacheTags,
            ]);
        }

        echo $result['body'];
        exit;
    }

    /**
     * Raw parameters from the current HTTP request: URL query string, plus
     * plain-text or JSON body on HTTP QUERY requests.
     *
     * @return array<string, mixed>
     */
    public function rawParams(): array
    {
        $params = [];
        foreach ($_GET as $key => $value) {
            $params[(string) $key] = wp_unslash($value);
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'QUERY') {
            $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY);
            if (str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json')) {
                $decoded = json_decode($body, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $key => $value) {
                        $params[(string) $key] = $value;
                    }
                }
            } elseif ($body !== '') {
                $params['q'] = $body;
            }
        }

        return $params;
    }

    /**
     * The cleaned search query from the current request.
     */
    public function query(): string
    {
        $raw = $this->rawParams()['q'] ?? '';

        return is_string($raw) ? self::clean($raw) : '';
    }

    /**
     * The `lang` parameter: '' for every language, null for one the site
     * does not have. Ignored on a site without Polylang.
     */
    public static function requestedLanguage(mixed $raw = null): ?string
    {
        $language = func_num_args() === 0 ? ($_GET['lang'] ?? '') : $raw;

        if (! Polylang::isActive() || $language === '' || $language === null) {
            return '';
        }

        return is_string($language) && in_array($language, Polylang::slugs(), true) ? $language : null;
    }

    /**
     * Parse and validate raw parameters against the provider's schema.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws InvalidArgumentException
     */
    public function parseRequest(array $params, Provider $provider): Request
    {
        $rawQuery = $params['q'] ?? '';
        $query = is_string($rawQuery) ? self::clean($rawQuery) : '';

        $language = self::requestedLanguage($params['lang'] ?? '');
        if ($language === null) {
            throw new InvalidArgumentException(sprintf(
                'Unknown language `%s`. Allowed: %s.',
                is_scalar($params['lang'] ?? null) ? (string) $params['lang'] : '',
                implode(', ', Polylang::slugs()),
            ));
        }

        $page = 1;
        if (isset($params['page']) && $params['page'] !== '') {
            $rawPage = $params['page'];
            if (is_bool($rawPage) || is_array($rawPage) || ! ctype_digit(trim((string) $rawPage)) || (int) $rawPage < 1) {
                throw new InvalidArgumentException('`page` must be a positive integer.');
            }
            $page = (int) $rawPage;
        }

        $sorts = $provider->sorts();
        $sort = '';
        if (isset($params['sort']) && $params['sort'] !== '') {
            $rawSort = is_string($params['sort']) ? trim($params['sort']) : '';
            if ($rawSort === '' || ($sorts !== [] && ! in_array($rawSort, $sorts, true))) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid `sort` value. Allowed: %s.',
                    implode(', ', $sorts),
                ));
            }
            $sort = $rawSort;
        }

        $filterDefinitions = [];
        $parsedFilters = [];
        foreach ($provider->filters() as $filter) {
            $filterDefinitions[$filter->name] = $filter;
            if (array_key_exists($filter->name, $params)) {
                $parsed = $filter->parse($params[$filter->name]);
                if ($parsed !== null) {
                    $parsedFilters[$filter->name] = $parsed;
                }
            }
        }

        /**
         * How many results a search page answers with.
         *
         * @param  int  $perPage
         */
        $perPage = max(1, min(Listings::PER_PAGE, (int) apply_filters('gds/llms/search_per_page', self::PER_PAGE)));

        return new Request(
            query: $query,
            language: $language,
            page: $page,
            perPage: $perPage,
            sort: $sort,
            filters: $parsedFilters,
            filterDefinitions: $filterDefinitions,
        );
    }

    /**
     * Execute a full request/response cycle from raw query/body parameters.
     *
     * @param  array<string, mixed>  $params
     * @return array{status: int, headers: array<string, string>, body: string, posts: WP_Post[], response: ?Response}
     */
    public function handle(array $params = [], ?Provider $provider = null): array
    {
        $provider ??= self::provider();
        $headers = $this->baseHeaders();

        try {
            $request = $this->parseRequest($params, $provider);
        } catch (InvalidArgumentException $error) {
            return [
                'status' => 400,
                'headers' => $headers,
                'body' => $this->usage($provider, $error->getMessage()),
                'posts' => [],
                'response' => null,
            ];
        }

        if ($request->isEmpty()) {
            return [
                'status' => 400,
                'headers' => $headers,
                'body' => $this->usage($provider),
                'posts' => [],
                'response' => null,
            ];
        }

        $searchResponse = $provider->search($request);

        return [
            'status' => 200,
            'headers' => $headers,
            'body' => $this->render($request, $searchResponse, $provider),
            'posts' => $searchResponse->posts(),
            'response' => $searchResponse,
        ];
    }

    /**
     * Convenience wrapper for programmatic and test calls.
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, headers: array<string, string>, body: string, posts: WP_Post[], response: ?Response}
     */
    public function response(
        string $query = '',
        ?string $language = '',
        array $filters = [],
        int $page = 1,
        string $sort = '',
        ?Provider $provider = null,
    ): array {
        $params = $filters;
        if ($query !== '') {
            $params['q'] = $query;
        }
        if ($language === null) {
            $params['lang'] = '__invalid__';
        } elseif ($language !== '') {
            $params['lang'] = $language;
        }
        if ($page !== 1) {
            $params['page'] = (string) $page;
        }
        if ($sort !== '') {
            $params['sort'] = $sort;
        }

        return $this->handle($params, $provider);
    }

    /**
     * Render a Search\Response as Markdown.
     */
    protected function render(Request $request, Response $response, Provider $provider): string
    {
        $heading = $request->query !== ''
            ? '# Search results for: "'.self::escape($request->query).'"'
            : '# Search results';

        $blocks = [$heading];

        if ($response->results === []) {
            $summary = $this->activeFiltersLine($request);
            $blocks[] = $summary !== '' ? "No results. {$summary}" : 'No results.';
            $refine = $this->refineSection($request, $response, $provider, false);
            if ($refine !== '') {
                $blocks[] = $refine;
            }

            return implode("\n\n", $blocks)."\n";
        }

        $meta = [];
        if ($response->total >= 0) {
            $meta[] = Format::resultCount($response->total, $response->page, max(1, $response->pages));
        }
        if (($active = $this->activeFiltersLine($request)) !== '') {
            $meta[] = $active;
        }
        if ($meta !== []) {
            $blocks[] = implode(' ', $meta);
        }

        $items = array_map(fn (Result $result) => $this->formatItemHtml($result), $response->results);
        $blocks[] = (new Converter(home_url('/')))->fragment('<ul><li>'.implode('</li><li>', $items).'</li></ul>');

        $refine = $this->refineSection($request, $response, $provider, true);
        if ($refine !== '') {
            $blocks[] = $refine;
        }

        return implode("\n\n", $blocks)."\n";
    }

    protected function formatItemHtml(Result $result): string
    {
        $item = sprintf('<a href="%s">%s</a>', esc_url($result->url), esc_html($result->title));

        if ($result->markdownUrl !== '') {
            $item .= sprintf(' (<a href="%s">markdown</a>)', esc_url($result->markdownUrl));
        }

        if ($result->date !== '') {
            $item .= ' ('.esc_html($result->date).')';
        }

        $commerce = array_filter([
            $result->price,
            $result->availability,
            $result->sku !== '' ? 'SKU: '.$result->sku : '',
        ]);
        if ($commerce !== []) {
            $item .= ' — '.esc_html(implode(' · ', $commerce));
        }

        if ($result->snippet !== '') {
            $item .= ': '.esc_html($result->snippet);
        }

        if ($result->post instanceof WP_Post) {
            return (string) apply_filters('gds/llms/markdown_listing_item', $item, $result->post);
        }

        return $item;
    }

    protected function activeFiltersLine(Request $request): string
    {
        $pairs = [];

        if ($request->language !== '') {
            $pairs[] = '`lang='.self::escape($request->language).'`';
        }

        foreach ($request->filters as $name => $value) {
            $definition = $request->filterDefinitions[$name] ?? null;
            $formatted = $definition ? $definition->formatValue($value) : (is_array($value) ? implode(',', $value) : (string) $value);
            $pairs[] = '`'.$name.'='.self::escape($formatted).'`';
        }

        if ($request->sort !== '') {
            $pairs[] = '`sort='.self::escape($request->sort).'`';
        }

        return $pairs !== [] ? 'Filters: '.implode(', ', $pairs).'.' : '';
    }

    protected function refineSection(Request $request, Response $response, Provider $provider, bool $includePagination): string
    {
        $lines = [];

        foreach ($response->facets as $facet) {
            if ($facet->choices === []) {
                continue;
            }

            $links = [];
            foreach ($facet->choices as $choice) {
                $label = Format::linkLabel($choice['label']);
                if (isset($choice['count'])) {
                    $label .= ' ('.$choice['count'].')';
                }
                $url = $request->url([$facet->name => $choice['value'], 'page' => '1']);
                $links[] = sprintf('[%s](%s)', $label, Format::linkUrl($url));
            }

            $lines[] = sprintf('- **%s:** %s', Format::text($facet->label), implode(', ', $links));
        }

        if ($includePagination && $response->pages > 1) {
            $nav = [];
            if ($response->page > 1) {
                $nav[] = sprintf(
                    '[Previous page (%d of %d)](%s)',
                    $response->page - 1,
                    $response->pages,
                    Format::linkUrl($request->url(['page' => (string) ($response->page - 1)])),
                );
            }
            if ($response->page < $response->pages) {
                $nav[] = sprintf(
                    '[Next page (%d of %d)](%s)',
                    $response->page + 1,
                    $response->pages,
                    Format::linkUrl($request->url(['page' => (string) ($response->page + 1)])),
                );
            }
            $lines[] = '- **Pagination:** '.implode(' · ', $nav);
        }

        $filterNames = array_map(static fn (Filter $f) => '`'.$f->name.'`', $provider->filters());
        if (count($provider->sorts()) > 1) {
            $filterNames[] = '`sort`';
        }
        if (count(Polylang::slugs()) > 1) {
            $filterNames[] = '`lang`';
        }

        if ($lines !== [] && $filterNames !== []) {
            $lines[] = '- **Available filters:** '.implode(', ', $filterNames);
        }

        return $lines !== [] ? "## Refine search\n\n".implode("\n", $lines) : '';
    }

    /**
     * Only what an editor wrote: the excerpt, else the post's own Yoast or
     * Rank Math meta description, else none. A description generated from
     * the content would render it, once per result of every query the cache
     * has not seen.
     */
    public static function description(WP_Post $post): string
    {
        $description = has_excerpt($post) ? $post->post_excerpt : (Yoast::postDescription($post) ?: RankMath::postDescription($post));

        return Format::truncate(Format::text($description));
    }

    /**
     * The intro sentence of llms.txt that points agents here, '' when off.
     */
    public static function sentence(): string
    {
        if (! self::isEnabled()) {
            return '';
        }

        $url = home_url('/'.self::PATH).'?q=';
        $languages = Polylang::slugs();

        return count($languages) > 1
            /* translators: 1: search URL, ending in `?q=`, 2: list of language codes */
            ? sprintf(__('Search every page, in every language, at `%1$s` followed by your query; add `&lang=` and one of %2$s for one language.', 'gds-llms'), $url, wp_sprintf('%l', $languages))
            /* translators: %s: search URL, ending in `?q=` */
            : sprintf(__('Search every page at `%s` followed by your query.', 'gds-llms'), $url);
    }

    protected function usage(Provider $provider, string $error = ''): string
    {
        $lines = ['# Search', ''];

        if ($error !== '') {
            $lines[] = $error;
            $lines[] = '';
        }

        $lines[] = 'Search this site: `GET '.self::endpoint().'` with `{query}` replaced by your URL-encoded query, or pass one or more filters without `q`.';
        $lines[] = 'HTTP `QUERY` requests are also supported with a plain-text query or JSON body (`{"q": "..."}`).';

        $params = ['- `q`: Search query (optional when at least one filter is provided).'];

        if ($languages = Polylang::slugs()) {
            $params[] = sprintf('- `lang`: Language code (%s).', implode(', ', array_map(static fn (string $l) => '`'.$l.'`', $languages)));
        }

        foreach ($provider->filters() as $filter) {
            $params[] = $filter->describe();
        }

        if (count($sorts = $provider->sorts()) > 1) {
            $params[] = sprintf('- `sort`: Sort order (%s).', implode(', ', array_map(static fn (string $s) => '`'.$s.'`', $sorts)));
        }

        $params[] = '- `page`: Result page number (default `1`).';

        $lines[] = '';
        $lines[] = '## Parameters';
        $lines[] = '';
        $lines = array_merge($lines, $params);

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array<string, string>
     */
    protected function baseHeaders(): array
    {
        return [
            'Content-Type' => 'text/markdown; charset=utf-8',
            // The query is echoed back, so the body must never be sniffed as HTML.
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            // What an HTTP QUERY request may send; its presence tells agents
            // and Cloudflare's scanner this is a search endpoint.
            'Accept-Query' => 'text/plain, application/json',
            'Content-Signal' => Robots::contentSignal(),
            'Content-Usage' => Robots::contentUsage(),
        ];
    }

    /**
     * A query as running text: one line, tags stripped, no longer than MAX_QUERY.
     */
    public static function clean(string $query): string
    {
        return mb_substr(Format::text($query), 0, self::MAX_QUERY);
    }

    /**
     * The query is the requester's own text, echoed in the heading: escaped,
     * so it cannot open a link, an image, an HTML tag or a code span there.
     */
    public static function escape(string $query): string
    {
        return addcslashes($query, '\\`*_[]<>"!');
    }
}

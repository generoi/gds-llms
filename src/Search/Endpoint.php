<?php

namespace GeneroWP\Llms\Search;

use Genero\Sage\CacheTags\Tags\CoreTags;
use GeneroWP\Llms\CacheControl;
use GeneroWP\Llms\Format;
use GeneroWP\Llms\Integrations\CacheTags;
use GeneroWP\Llms\Languages\Languages;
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
 * Markdown formatting live here. Retrieval is delegated to a Search\Provider,
 * and plugin integrations (Polylang, Relevanssi, WooCommerce, Yoast, Rank Math)
 * hook into the exposed filters rather than coupling into Search itself.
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
     * Cap search tokens so core WP_Query cannot be forced into dozens of
     * `LIKE '%w%'` clauses by a string of single-letter words.
     */
    public const MAX_QUERY_WORDS = 16;

    /**
     * Upper bound on `page` to prevent deep SQL OFFSET scans (`LIMIT 999980, 10`).
     */
    public const MAX_PAGE = 20;

    /**
     * Maximum filter names listed inline in `agent:instructions` so sites with
     * dozens of product attributes do not bloat `<head>` and every frontmatter.
     */
    public const MAX_ADVERTISED_FILTERS = 10;

    /**
     * Default cap on refinement choices rendered per facet.
     */
    public const MAX_FACET_CHOICES = 20;

    /**
     * Maximum HTTP QUERY request body size in bytes.
     */
    public const MAX_BODY = 4096;

    /**
     * External object cache group and default TTL (seconds) for anonymous search
     * responses. Only used when `wp_using_ext_object_cache()` is true (Redis /
     * Memcached) -- never written to `wp_options` transients.
     */
    public const CACHE_GROUP = 'gds_llms_search';

    public const OBJECT_CACHE_TTL = 300;

    protected static bool $pendingGenerationBump = false;

    public function register(): void
    {
        add_action('parse_request', [$this, 'maybeTakeOver']);
        add_action('wp_head', [$this, 'printMetaTags']);
        // After a site's own fields, so the block closes the frontmatter.
        add_filter('gds/llms/frontmatter', [$this, 'addFrontmatter'], 20);

        add_action('transition_post_status', [$this, 'scheduleCacheBumpForStatus'], 10, 3);
        add_action('save_post', [$this, 'scheduleCacheBumpForSave'], 10, 2);
        add_action('deleted_post', [$this, 'scheduleCacheBumpForDelete'], 10, 2);
        add_action('saved_term', [$this, 'scheduleCacheBumpForTerm']);
        add_action('delete_term', [$this, 'scheduleCacheBumpForTerm']);
        add_action('shutdown', [$this, 'flushPendingCacheBump']);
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
     * The active search provider. Integrations (e.g. Relevanssi at priority 5)
     * and site code (priority 10) hook `gds/llms/search_provider` to swap it.
     */
    public static function provider(): Provider
    {
        $default = new WordPressProvider;

        /**
         * The search provider handling /.well-known/search requests.
         *
         * @param  Provider  $provider
         */
        return apply_filters('gds/llms/search_provider', $default);
    }

    /**
     * Whether the active search setup supports natural-language questions.
     *
     * Filterable independently of Provider so a site adding semantic search or
     * query rewriting on top of any provider can advertise it without subclassing.
     */
    public static function supportsNaturalLanguage(?Provider $provider = null): bool
    {
        $provider ??= self::provider();

        /**
         * Whether /.well-known/search accepts natural-language questions.
         *
         * @param  bool  $supported
         * @param  Provider  $provider
         */
        return (bool) apply_filters('gds/llms/search_supports_natural_language', $provider->supportsNaturalLanguage(), $provider);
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
     * active provider's capabilities, registered filters and integration hooks.
     *
     * @return array{instructions: string, endpoint: string, method: string, documentation: string}
     */
    public static function advertisement(?Provider $provider = null): array
    {
        $provider ??= self::provider();
        $mode = self::supportsNaturalLanguage($provider)
            ? 'keywords, filters or natural-language queries'
            : 'keywords or filters';

        $instructions = sprintf(
            'Use this search API to find relevant content across this site with %s, instead of crawling individual pages. Results are returned in Markdown.',
            $mode,
        );

        $filterNames = array_map(static fn (FilterContract $filter) => $filter->name(), $provider->filters());
        if ($filterNames !== []) {
            $shown = array_slice($filterNames, 0, self::MAX_ADVERTISED_FILTERS);
            $suffix = count($filterNames) > self::MAX_ADVERTISED_FILTERS ? ' (call without q for full list)' : '';
            $instructions .= sprintf(' Filters: %s%s.', implode(', ', $shown), $suffix);
        }

        $advertisement = [
            'instructions' => $instructions,
            'endpoint' => self::endpoint(),
            'method' => 'GET',
            'documentation' => self::DOCUMENTATION,
        ];

        /**
         * The `agent:*` meta / frontmatter advertisement for /.well-known/search.
         *
         * @param  array{instructions: string, endpoint: string, method: string, documentation: string}  $advertisement
         * @param  Provider  $provider
         */
        return apply_filters('gds/llms/search_advertisement', $advertisement, $provider);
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
        add_filter('gds/llms/markdown_available', '__return_false');
        add_filter('posts_pre_query', [$this, 'shortCircuitMainQuery'], 10, 2);
        // Last, so every gate on template_redirect has had its say.
        add_action('template_redirect', [$this, 'send'], PHP_INT_MAX);
    }

    /**
     * Skip the main front-page SQL query on search endpoint requests and clear
     * template flags so template_redirect listeners (e.g. sage-cachetags'
     * Core::addTemplateCacheTags() or alternate-link headers) do not treat
     * /.well-known/search as a static front page with a null queried object.
     *
     * @param  WP_Post[]|int[]|null  $posts
     * @return WP_Post[]|int[]|null
     */
    public function shortCircuitMainQuery(?array $posts, WP_Query $query): ?array
    {
        if ($query->is_main_query()) {
            remove_filter('posts_pre_query', [$this, 'shortCircuitMainQuery'], 10);

            $query->is_home = false;
            $query->is_page = false;
            $query->is_singular = false;
            $query->is_single = false;
            $query->is_archive = false;
            $query->is_post_type_archive = false;
            $query->is_category = false;
            $query->is_tag = false;
            $query->is_tax = false;
            $query->is_author = false;
            $query->is_date = false;
            $query->is_attachment = false;
            $query->is_search = false;
            $query->is_404 = false;
            $query->queried_object = null;
            $query->queried_object_id = 0;

            return [];
        }

        return $posts;
    }

    public function send(): never
    {
        $provider = self::provider();
        $result = $this->handle($this->rawParams(), $provider);

        status_header($result['status']);
        foreach ($result['headers'] as $name => $value) {
            header($name.': '.$value);
        }
        $isQueryMethod = ($_SERVER['REQUEST_METHOD'] ?? '') === 'QUERY';
        $isPrivate = CacheControl::isPrivateRequest();

        if ($isPrivate || $result['status'] !== 200 || $isQueryMethod) {
            nocache_headers();
            header('Cache-Control: private, no-store', true);
        } else {
            CacheControl::send(CacheControl::searchValue(), replacePublic: true);
        }

        // Tags only: a row per query in sage-cachetags' store would grow it
        // without limit, so a cache that purges by URL lets these expire.
        if (! $isPrivate && ! $isQueryMethod && $result['status'] === 200 && $result['request'] instanceof Request) {
            $searchResponse = $result['response'];
            $searchRequest = $result['request'];
            $postIds = $result['post_ids'];
            $extraTags = $result['cache_tags'];

            CacheTags::sendTags(static function () use ($searchResponse, $searchRequest, $provider, $postIds, $extraTags): array {
                $tags = [
                    CoreTags::posts($postIds),
                    ...$extraTags,
                ];

                /**
                 * Surrogate-key cache tags for a 200 /.well-known/search response.
                 *
                 * @param  array<mixed>  $tags
                 * @param  ?Response  $searchResponse
                 * @param  Request  $searchRequest
                 * @param  Provider  $provider
                 */
                return apply_filters('gds/llms/search_cache_tags', $tags, $searchResponse, $searchRequest, $provider);
            });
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

        $page = 1;
        if (isset($params['page']) && $params['page'] !== '') {
            $rawPage = $params['page'];
            if (is_bool($rawPage) || is_array($rawPage) || ! ctype_digit(trim((string) $rawPage)) || (int) $rawPage < 1) {
                throw new InvalidArgumentException('`page` must be a positive integer.');
            }
            $page = (int) $rawPage;
            $maxPage = self::maxPage();
            if ($page > $maxPage) {
                throw new InvalidArgumentException(sprintf('`page` cannot exceed %d.', $maxPage));
            }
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
            $name = $filter->name();
            $filterDefinitions[$name] = $filter;
            if (array_key_exists($name, $params)) {
                $parsed = $filter->parse($params[$name]);
                if ($parsed !== null) {
                    $parsedFilters[$name] = $parsed;
                }
            }
        }

        // Validate that post-type-scoped filters don't contradict `type` or each other.
        $effectiveScope = isset($parsedFilters['type']) ? (array) $parsedFilters['type'] : [];
        foreach ($parsedFilters as $name => $unused) {
            if ($name === 'type') {
                continue;
            }
            $scope = $filterDefinitions[$name]->postTypes();
            if ($scope === []) {
                continue;
            }
            if ($effectiveScope === []) {
                $effectiveScope = $scope;

                continue;
            }
            $intersection = array_values(array_intersect($effectiveScope, $scope));
            if ($intersection === []) {
                throw new InvalidArgumentException(sprintf(
                    '`%s` only applies to content type %s.',
                    $name,
                    implode(', ', array_map(static fn (string $t) => '`'.$t.'`', $scope)),
                ));
            }
            $effectiveScope = $intersection;
        }

        /**
         * How many results a search page answers with.
         *
         * @param  int  $perPage
         */
        $perPage = max(1, min(Listings::PER_PAGE, (int) apply_filters('gds/llms/search_per_page', self::PER_PAGE)));

        return new Request(
            query: $query,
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
     * @return array{status: int, headers: array<string, string>, body: string, posts: WP_Post[], post_ids: int[], cache_tags: array<mixed>, response: ?Response, request: ?Request, total: ?int, result_count: int, cached: bool}
     */
    public function handle(array $params = [], ?Provider $provider = null): array
    {
        $provider ??= self::provider();
        $result = $this->execute($params, $provider);

        /**
         * Fires after /.well-known/search handles a request (200 or 400, cached or fresh).
         *
         * Allows sites or analytics plugins to observe the validated query, filters,
         * result count, HTTP status and cache state without coupling into gds-llms.
         * On a 400, `$result['request']` and `$result['total']` are null. On a 200
         * served from external object cache (`$result['cached'] === true`),
         * `$result['response']` is null while `total` and `result_count` remain set.
         *
         * @param  array{status: int, headers: array<string, string>, body: string, posts: WP_Post[], post_ids: int[], cache_tags: array<mixed>, response: ?Response, request: ?Request, total: ?int, result_count: int, cached: bool}  $result
         * @param  Provider  $provider
         * @param  array<string, mixed>  $params  Raw request parameters.
         */
        do_action('gds/llms/search_handled', $result, $provider, $params);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{status: int, headers: array<string, string>, body: string, posts: WP_Post[], post_ids: int[], cache_tags: array<mixed>, response: ?Response, request: ?Request, total: ?int, result_count: int, cached: bool}
     */
    protected function execute(array $params, Provider $provider): array
    {
        $headers = $this->baseHeaders();

        try {
            $request = $this->parseRequest($params, $provider);
        } catch (InvalidArgumentException $error) {
            $body = $this->usage($provider, $error->getMessage());

            return [
                'status' => 400,
                'headers' => $this->withTokenHeader($headers, $body),
                'body' => $body,
                'posts' => [],
                'post_ids' => [],
                'cache_tags' => [],
                'response' => null,
                'request' => null,
                'total' => null,
                'result_count' => 0,
                'cached' => false,
            ];
        }

        if ($request->isEmpty()) {
            $body = $this->usage($provider);

            return [
                'status' => 400,
                'headers' => $this->withTokenHeader($headers, $body),
                'body' => $body,
                'posts' => [],
                'post_ids' => [],
                'cache_tags' => [],
                'response' => null,
                'request' => null,
                'total' => null,
                'result_count' => 0,
                'cached' => false,
            ];
        }

        $cacheTtl = self::objectCacheTtl($request, $provider);
        $cacheKey = $cacheTtl > 0 ? self::objectCacheKey($request, $provider) : '';

        if ($cacheKey !== '') {
            $hit = wp_cache_get($cacheKey, self::CACHE_GROUP);
            if (is_array($hit) && isset($hit['body']) && is_string($hit['body'])) {
                $cachedPostIds = is_array($hit['post_ids'] ?? null) ? $hit['post_ids'] : [];

                return [
                    'status' => 200,
                    'headers' => $this->withTokenHeader($headers, $hit['body']),
                    'body' => $hit['body'],
                    'posts' => [],
                    'post_ids' => $cachedPostIds,
                    'cache_tags' => is_array($hit['cache_tags'] ?? null) ? $hit['cache_tags'] : [],
                    'response' => null,
                    'request' => $request,
                    'total' => isset($hit['total']) && is_int($hit['total']) ? $hit['total'] : null,
                    'result_count' => isset($hit['result_count']) && is_int($hit['result_count']) ? $hit['result_count'] : count($cachedPostIds),
                    'cached' => true,
                ];
            }
        }

        $searchResponse = $provider->search($request);

        /**
         * Refinement facets rendered under `## Refine search`. Allows any
         * provider or site integration to contribute facets, not only FacetWP.
         *
         * @param  Facet[]  $facets
         * @param  Response  $searchResponse
         * @param  Request  $request
         * @param  Provider  $provider
         */
        $facets = array_values(apply_filters('gds/llms/search_facets', $searchResponse->facets, $searchResponse, $request, $provider));

        if ($facets !== $searchResponse->facets) {
            $searchResponse = new Response(
                results: $searchResponse->results,
                total: $searchResponse->total,
                page: $searchResponse->page,
                pages: $searchResponse->pages,
                facets: $facets,
                cacheTags: $searchResponse->cacheTags,
            );
        }

        $body = $this->render($request, $searchResponse, $provider);
        $postIds = $searchResponse->postIds();
        $resultCount = count($searchResponse->results);

        if ($cacheKey !== '') {
            wp_cache_set($cacheKey, [
                'body' => $body,
                'post_ids' => $postIds,
                'cache_tags' => $searchResponse->cacheTags,
                'total' => $searchResponse->total,
                'result_count' => $resultCount,
            ], self::CACHE_GROUP, $cacheTtl);
        }

        return [
            'status' => 200,
            'headers' => $this->withTokenHeader($headers, $body),
            'body' => $body,
            'posts' => $searchResponse->posts(),
            'post_ids' => $postIds,
            'cache_tags' => $searchResponse->cacheTags,
            'response' => $searchResponse,
            'request' => $request,
            'total' => $searchResponse->total,
            'result_count' => $resultCount,
            'cached' => false,
        ];
    }

    /**
     * Convenience wrapper for programmatic and test calls.
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, headers: array<string, string>, body: string, posts: WP_Post[], post_ids: int[], cache_tags: array<mixed>, response: ?Response, request: ?Request, total: ?int, result_count: int, cached: bool}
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
            $visiblePages = max(1, min($response->pages, self::maxPage()));
            $meta[] = Format::resultCount($response->total, $response->page, $visiblePages);
        }
        if (($active = $this->activeFiltersLine($request)) !== '') {
            $meta[] = $active;
        }
        if ($meta !== []) {
            $blocks[] = implode(' ', $meta);
        }

        // Fast path: render Markdown directly without DOM parsing or HtmlConverter
        // when no site filter modifies the HTML listing item.
        if (has_filter('gds/llms/markdown_listing_item')) {
            $items = array_map(fn (Result $result) => $this->formatItemHtml($result), $response->results);
            $blocks[] = (new Converter(home_url('/')))->fragment('<ul><li>'.implode('</li><li>', $items).'</li></ul>');
        } else {
            $blocks[] = implode("\n", array_map(fn (Result $result) => $this->formatItemMarkdown($result), $response->results));
        }

        $refine = $this->refineSection($request, $response, $provider, true);
        if ($refine !== '') {
            $blocks[] = $refine;
        }

        return implode("\n\n", $blocks)."\n";
    }

    protected function formatItemMarkdown(Result $result): string
    {
        $title = str_replace(['[', ']'], ['\[', '\]'], Format::whitespace($result->title));
        $line = sprintf('- [%s](%s)', $title, Format::linkUrl($result->url));

        if ($result->markdownUrl !== '') {
            $line .= sprintf(' ([markdown](%s))', Format::linkUrl($result->markdownUrl));
        }

        if ($result->date !== '') {
            $line .= ' ('.Format::whitespace($result->date).')';
        }

        $badges = array_values(array_filter($result->meta, static fn (string $v) => $v !== ''));
        if ($badges !== []) {
            $line .= ' — '.Format::whitespace(implode(' · ', $badges));
        }

        if ($result->snippet !== '') {
            $line .= ': '.Format::whitespace($result->snippet);
        }

        return $line;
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

        $badges = array_values(array_filter($result->meta, static fn (string $v) => $v !== ''));
        if ($badges !== []) {
            $item .= ' — '.esc_html(implode(' · ', $badges));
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

        foreach ($request->filters as $name => $value) {
            $definition = $request->filterDefinitions[$name] ?? null;
            $formatted = $definition ? $definition->formatValue($value) : (is_array($value) ? implode(',', $value) : (string) $value);
            $pairs[] = '`'.self::codeSpan($name.'='.$formatted).'`';
        }

        if ($request->sort !== '') {
            $pairs[] = '`'.self::codeSpan('sort='.$request->sort).'`';
        }

        return $pairs !== [] ? 'Filters: '.implode(', ', $pairs).'.' : '';
    }

    protected static function codeSpan(string $value): string
    {
        return str_replace('`', '', Format::text($value));
    }

    protected function refineSection(Request $request, Response $response, Provider $provider, bool $includePagination): string
    {
        $lines = [];
        $facetLimit = self::facetLimit();

        foreach ($response->facets as $facet) {
            if ($facet->choices === []) {
                continue;
            }

            $links = [];
            foreach (array_slice($facet->choices, 0, $facetLimit) as $choice) {
                $label = Format::linkLabel($choice['label']);
                if (isset($choice['count'])) {
                    $label .= ' ('.$choice['count'].')';
                }
                $url = $request->url([$facet->name => $choice['value'], 'page' => '1']);
                $links[] = sprintf('[%s](%s)', $label, Format::linkUrl($url));
            }

            $lines[] = sprintf('- **%s:** %s', Format::text($facet->label), implode(', ', $links));
        }

        $maxPage = self::maxPage();
        $visiblePages = min($response->pages, $maxPage);
        if (($includePagination && $visiblePages > 1) || $response->page > 1) {
            $nav = [];
            if ($response->page > 1) {
                $prevPage = min($response->page - 1, max(1, $visiblePages));
                $nav[] = sprintf(
                    '[Previous page (%d of %d)](%s)',
                    $prevPage,
                    max(1, $visiblePages),
                    Format::linkUrl($request->url(['page' => (string) $prevPage])),
                );
            }
            if ($includePagination && $response->page < $visiblePages) {
                $nav[] = sprintf(
                    '[Next page (%d of %d)](%s)',
                    $response->page + 1,
                    $visiblePages,
                    Format::linkUrl($request->url(['page' => (string) ($response->page + 1)])),
                );
            }
            if ($nav !== []) {
                $lines[] = '- **Pagination:** '.implode(' · ', $nav);
            }
        }

        $filterNames = array_map(static fn (FilterContract $f) => '`'.$f->name().'`', $provider->filters());
        if (count($provider->sorts()) > 1) {
            $filterNames[] = '`sort`';
        }

        if ($lines !== [] && $filterNames !== []) {
            $lines[] = '- **Available filters:** '.implode(', ', $filterNames);
        }

        return $lines !== [] ? "## Refine search\n\n".implode("\n", $lines) : '';
    }

    /**
     * Whether a post may appear in search results (excludes noindexed posts by
     * default, filterable via `gds/llms/search_post_visible`).
     */
    public static function isPostVisible(WP_Post $post, ?Request $request = null): bool
    {
        /**
         * Whether $post may be included in /.well-known/search results.
         *
         * @param  bool  $visible
         * @param  WP_Post  $post
         * @param  ?Request  $request
         */
        return (bool) apply_filters('gds/llms/search_post_visible', ! Markdown::isNoindex($post), $post, $request);
    }

    /**
     * Only what an editor wrote: the excerpt, else whatever SEO integrations
     * (Yoast, Rank Math) supply through `gds/llms/search_result_description`,
     * else none. `the_content` is never rendered.
     */
    public static function description(WP_Post $post): string
    {
        $description = has_excerpt($post) ? $post->post_excerpt : '';

        /**
         * Fallback description for a search result when the post has no excerpt.
         *
         * @param  string  $description
         * @param  WP_Post  $post
         */
        $description = (string) apply_filters('gds/llms/search_result_description', $description, $post);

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
        /* translators: %s: search URL, ending in `?q=` */
        $sentence = sprintf(__('Search every page at `%s` followed by your query.', 'gds-llms'), $url);

        /**
         * The llms.txt intro sentence advertising /.well-known/search.
         *
         * @param  string  $sentence
         * @param  string  $url  Search URL ending in `?q=`
         */
        return (string) apply_filters('gds/llms/search_sentence', $sentence, $url);
    }

    protected function usage(Provider $provider, string $error = ''): string
    {
        $header = ['# Search', ''];

        if ($error !== '') {
            $header[] = $error;
            $header[] = '';
        }

        return implode("\n", $header)."\n".$this->baseUsage($provider);
    }

    /**
     * Static portion of the 400 usage doc (parameter list + taxonomy term
     * hints), cached per generation when an external object cache is active.
     */
    protected function baseUsage(Provider $provider): string
    {
        $filters = $provider->filters();
        $sorts = $provider->sorts();

        $cacheKey = '';
        if (wp_using_ext_object_cache()) {
            $cacheKey = 'usage:'.md5(wp_json_encode([
                'g' => self::cacheGeneration(),
                'p' => $provider::class,
                'l' => Languages::current(),
                'h' => home_url('/'),
                'f' => array_map(static fn (FilterContract $f): string => $f->name(), $filters),
                's' => $sorts,
            ]) ?: '');

            $cached = wp_cache_get($cacheKey, self::CACHE_GROUP);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $lines = [
            'Search this site: `GET '.self::endpoint().'` with `{query}` replaced by your URL-encoded query, or pass one or more filters without `q`.',
            'HTTP `QUERY` requests are also supported with a plain-text query or JSON body (`{"q": "..."}`).',
        ];

        $params = ['- `q`: Search query (optional when at least one filter is provided).'];

        foreach ($filters as $filter) {
            $params[] = $filter->describe();
        }

        if (count($sorts) > 1) {
            $params[] = sprintf('- `sort`: Sort order (%s).', implode(', ', array_map(static fn (string $s) => '`'.$s.'`', $sorts)));
        }

        $params[] = '- `page`: Result page number (default `1`).';

        $lines[] = '';
        $lines[] = '## Parameters';
        $lines[] = '';
        $lines = array_merge($lines, $params);

        $body = implode("\n", $lines)."\n";

        if ($cacheKey !== '') {
            wp_cache_set($cacheKey, $body, self::CACHE_GROUP, self::OBJECT_CACHE_TTL);
        }

        return $body;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    protected function withTokenHeader(array $headers, string $body): array
    {
        $headers['X-Markdown-Tokens'] = (string) (int) ceil(mb_strlen($body) / 4);

        return $headers;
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
     * A query as running text: one line, tags stripped, capped at MAX_QUERY
     * characters and MAX_QUERY_WORDS tokens.
     */
    public static function clean(string $query): string
    {
        $clean = mb_substr(Format::text($query), 0, self::MAX_QUERY);
        $words = preg_split('/\s+/u', $clean, self::MAX_QUERY_WORDS + 1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || count($words) <= self::MAX_QUERY_WORDS) {
            return $clean;
        }

        return implode(' ', array_slice($words, 0, self::MAX_QUERY_WORDS));
    }

    /**
     * Maximum allowed `page` parameter.
     */
    public static function maxPage(): int
    {
        /**
         * Maximum page number accepted by /.well-known/search.
         *
         * @param  int  $maxPage
         */
        return max(1, (int) apply_filters('gds/llms/search_max_page', self::MAX_PAGE));
    }

    /**
     * Maximum refinement choices rendered per facet.
     */
    public static function facetLimit(): int
    {
        /**
         * Maximum refinement links rendered per facet in `## Refine search`.
         *
         * @param  int  $limit
         */
        return max(1, (int) apply_filters('gds/llms/search_facet_limit', self::MAX_FACET_CHOICES));
    }

    /**
     * Object-cache TTL in seconds (0 when disabled or without an external object
     * cache such as Redis/Memcached, or for logged-in/preview requests).
     */
    public static function objectCacheTtl(Request $request, Provider $provider): int
    {
        if (! wp_using_ext_object_cache() || CacheControl::isPrivateRequest()) {
            return 0;
        }

        /**
         * External object-cache TTL (seconds) for anonymous /.well-known/search
         * responses. Return 0 to disable object caching.
         *
         * @param  int  $ttl
         * @param  Request  $request
         * @param  Provider  $provider
         */
        return max(0, (int) apply_filters('gds/llms/search_object_cache_ttl', self::OBJECT_CACHE_TTL, $request, $provider));
    }

    /**
     * Normalized canonical cache key: case-insensitive query, sorted filters,
     * unknown/tracking parameters dropped, shared across GET and QUERY.
     */
    public static function objectCacheKey(Request $request, Provider $provider): string
    {
        return 'res:'.md5(wp_json_encode([
            'g' => self::cacheGeneration(),
            'p' => $provider::class,
            'l' => Languages::current(),
            'h' => home_url('/'),
            'q' => mb_strtolower($request->query),
            'pg' => $request->page,
            'pp' => $request->perPage,
            's' => $request->sort,
            'f' => $request->queryParams(['q' => null, 'page' => null, 'sort' => null]),
        ]) ?: '');
    }

    public static function cacheGeneration(): int
    {
        $generation = wp_cache_get('generation', self::CACHE_GROUP);
        if (is_int($generation) && $generation > 0) {
            return $generation;
        }

        $seed = max(1, (int) (microtime(true) * 1000));
        if (wp_cache_add('generation', $seed, self::CACHE_GROUP)) {
            return $seed;
        }

        $existing = wp_cache_get('generation', self::CACHE_GROUP);

        return is_int($existing) && $existing > 0 ? $existing : $seed;
    }

    /**
     * Invalidate all object-cached search responses atomically in O(1) by
     * incrementing the generation counter.
     */
    public static function bumpCacheGeneration(): int
    {
        $next = wp_cache_incr('generation', 1, self::CACHE_GROUP);
        if (is_int($next) && $next > 0) {
            return $next;
        }

        $seed = max(2, (int) (microtime(true) * 1000) + 1);
        wp_cache_set('generation', $seed, self::CACHE_GROUP);

        return $seed;
    }

    public function scheduleCacheBumpForStatus(string $new, string $old, WP_Post $post): void
    {
        if (is_post_status_viewable($new) || is_post_status_viewable($old)) {
            $this->scheduleCacheBumpForPost($post->ID, $post);
        }
    }

    public function scheduleCacheBumpForSave(int $postId, ?WP_Post $post = null): void
    {
        if ($post && is_post_publicly_viewable($post)) {
            $this->scheduleCacheBumpForPost($postId, $post);
        }
    }

    public function scheduleCacheBumpForDelete(int $postId, ?WP_Post $post = null): void
    {
        if ($post && is_post_status_viewable($post->post_status)) {
            $this->scheduleCacheBumpForPost($postId, $post);
        }
    }

    public function scheduleCacheBumpForTerm(): void
    {
        if (wp_using_ext_object_cache()) {
            self::$pendingGenerationBump = true;
        }
    }

    public function scheduleCacheBumpForPost(int $postId, ?WP_Post $post = null): void
    {
        if (! wp_using_ext_object_cache() || ! $post || wp_is_post_revision($post) || wp_is_post_autosave($post) || ! is_post_type_viewable($post->post_type)) {
            return;
        }

        self::$pendingGenerationBump = true;
    }

    public function flushPendingCacheBump(): void
    {
        if (self::$pendingGenerationBump) {
            self::$pendingGenerationBump = false;
            self::bumpCacheGeneration();
        }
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

<?php

namespace GeneroWP\Llms;

use Genero\Sage\CacheTags\Tags\CoreTags;
use GeneroWP\Llms\Integrations\CacheTags;
use GeneroWP\Llms\Integrations\Polylang;
use GeneroWP\Llms\Integrations\RankMath;
use GeneroWP\Llms\Integrations\Yoast;
use GeneroWP\Llms\Markdown\ArchiveSource;
use GeneroWP\Llms\Markdown\Converter;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Markdown\Listings;
use WP;
use WP_Post;
use WP_Query;

/**
 * Cloudflare's Search for Agents: `GET /.well-known/search?q={query}` answers
 * with the most relevant pages as a markdown list, so an agent finds what it
 * needs in one request instead of crawling. HTML pages advertise it in
 * `agent:*` meta tags, markdown pages in an `agent:` frontmatter block.
 *
 * WordPress' own search over the public, searchable post types, as the
 * site's search page runs it, without what Yoast or Rank Math keep out of
 * search engines. Each result is listed as an archive lists it, with its
 * markdown URL beside its page's.
 *
 * Only at the site's root: with Polylang it searches every language unless
 * `lang` names one, since the language prefix of a URL is not something an
 * agent that read the endpoint from one page should have to swap.
 *
 * The response is answered last on template_redirect, as the markdown is, so
 * a login wall that redirects there stops it too.
 */
class Search
{
    public const PATH = '.well-known/search';

    public const DOCUMENTATION = 'https://developers.cloudflare.com/ai-search/how-to/search-for-agents/';

    public const PER_PAGE = 10;

    /**
     * Longer queries are cut here: nothing that long is a search, and the
     * query is echoed in the heading.
     */
    public const MAX_QUERY = 200;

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
     * The endpoint with Cloudflare's literal `{query}` placeholder, which an
     * agent replaces with its URL-encoded query.
     */
    public static function endpoint(): string
    {
        return home_url('/'.self::PATH).'?q={query}';
    }

    /**
     * What the meta tags and the frontmatter tell an agent, in Cloudflare's
     * words, and how to narrow a search to one language where there are several.
     *
     * @return array{instructions: string, endpoint: string, method: string, documentation: string}
     */
    public static function advertisement(): array
    {
        $instructions = 'Use this search API to find relevant content across this site with keywords or natural-language queries, instead of crawling individual pages. Results are returned in Markdown.';

        if (count($languages = Polylang::slugs()) > 1) {
            $instructions .= sprintf(' It searches every language; add &lang=%s to search one (%s).', $languages[0], implode(', ', $languages));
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
     * Run the main query as the front page's rather than as what the path
     * parses to: a page named `search` that does not exist, which WordPress
     * would answer as a 404, with no-cache headers, or redirect to a post it
     * guesses. Canonical redirect would still send the front page's query to
     * `/`.
     */
    public function maybeTakeOver(WP $wp): void
    {
        if (! self::isEnabled() || ! $this->isRequested($wp)) {
            return;
        }

        $wp->query_vars = [];
        add_filter('redirect_canonical', '__return_false');
        // Last, so every gate on template_redirect has had its say.
        add_action('template_redirect', [$this, 'send'], PHP_INT_MAX);
    }

    public function send(): never
    {
        $response = $this->response($this->query(), self::requestedLanguage());

        status_header($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header($name.': '.$value);
        }
        CacheControl::send(CacheControl::searchValue());

        // Tags only: a row per query in sage-cachetags' store would grow it
        // without limit, so a cache that purges by URL lets these expire.
        if ($response['status'] === 200) {
            CacheTags::sendTags(fn () => [
                CoreTags::posts(array_map(fn (WP_Post $post) => $post->ID, $response['posts'])),
                CacheTags::anyArchive(self::postTypes()),
            ]);
        }

        echo $response['body'];
        exit;
    }

    /**
     * The search query: `q` from the URL, or for an HTTP QUERY request its
     * body -- plain text, or JSON with a `q` field, as Cloudflare takes it.
     */
    public function query(): string
    {
        $query = $_GET['q'] ?? '';

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'QUERY') {
            $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_QUERY * 4);
            $query = str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json')
                ? (json_decode($body, true)['q'] ?? '')
                : $body;
        }

        return is_string($query) ? self::clean(wp_unslash($query)) : '';
    }

    /**
     * The `lang` parameter: '' for every language, null for one the site
     * does not have. Ignored on a site without Polylang.
     */
    public static function requestedLanguage(): ?string
    {
        $language = $_GET['lang'] ?? '';

        if (! Polylang::isActive() || $language === '') {
            return '';
        }

        return is_string($language) && in_array($language, Polylang::slugs(), true) ? $language : null;
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string, posts: WP_Post[]}
     */
    public function response(string $query, ?string $language = ''): array
    {
        $headers = [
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

        if ($query === '' || $language === null) {
            return ['status' => 400, 'headers' => $headers, 'body' => $this->usage(), 'posts' => []];
        }

        $posts = $this->results($query, $language);
        $items = array_map(fn (WP_Post $post) => ArchiveSource::item($post, Markdown::url(get_permalink($post)), self::description($post)), $posts);
        $list = $items ? (new Converter(home_url('/')))->fragment('<ul><li>'.implode('</li><li>', $items).'</li></ul>') : 'No results.';

        return [
            'status' => 200,
            'headers' => $headers,
            'body' => '# Search results for: "'.self::escape($query).'"'."\n\n".$list."\n",
            'posts' => $posts,
        ];
    }

    /**
     * The most relevant public posts, as WordPress' search ranks them.
     *
     * Asked for twice as many as are listed, so that leaving out what Yoast or
     * Rank Math keeps out of search engines rarely leaves the list short.
     *
     * @return WP_Post[]
     */
    public function results(string $query, string $language = ''): array
    {
        /**
         * How many results the search answers with.
         *
         * @param  int  $perPage
         */
        $perPage = max(1, min(Listings::PER_PAGE, (int) apply_filters('gds/llms/search_per_page', self::PER_PAGE)));

        $args = [
            's' => $query,
            'post_type' => self::postTypes(),
            'post_status' => 'publish',
            'posts_per_page' => $perPage * 2,
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
        ];

        // '' is every language to Polylang, which otherwise searches the current one.
        if (Polylang::isActive()) {
            $args['lang'] = $language;
        }

        $posts = array_filter((new WP_Query($args))->posts, fn ($post) => $post instanceof WP_Post && ! Markdown::isNoindex($post));

        return array_slice(array_values($posts), 0, $perPage);
    }

    /**
     * The types WordPress' own search covers: public, viewable and not
     * excluded from search. Not attachments, whose pages are a file.
     *
     * @return string[]
     */
    public static function postTypes(): array
    {
        $types = get_post_types(['public' => true, 'exclude_from_search' => false]);

        return array_values(array_filter($types, fn (string $type) => $type !== 'attachment' && is_post_type_viewable($type)));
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

    protected function usage(): string
    {
        return "# Search\n\n"
            .'Search this site: `GET '.self::endpoint().'` with `{query}` replaced by your URL-encoded query.'
            .(Polylang::slugs() ? ' Add `&lang=` and one of '.implode(', ', Polylang::slugs()).' to search one language.' : '')
            ."\n";
    }

    /**
     * A query as running text: one line, tags stripped, no longer than MAX_QUERY.
     */
    protected static function clean(string $query): string
    {
        return mb_substr(Format::text($query), 0, self::MAX_QUERY);
    }

    /**
     * The query is the requester's own text, echoed in the heading: escaped,
     * so it cannot open a link, an image, an HTML tag or a code span there.
     */
    protected static function escape(string $query): string
    {
        return addcslashes($query, '\\`*_[]<>"!');
    }
}

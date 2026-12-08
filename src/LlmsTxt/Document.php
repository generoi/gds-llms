<?php

namespace GeneroWP\Llms\LlmsTxt;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Markdown\Blocks;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Markdown\JsonLd;
use GeneroWP\Llms\Post;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Seo\Seo;
use WP_Post;

/**
 * What llms.txt says.
 *
 * Yoast picks five recently-modified entries per post type and five terms from
 * every taxonomy, which surfaces whatever was edited last rather than what
 * matters. Here the page list comes from the site's menus -- the client's own,
 * already-maintained information architecture, in the right language, with
 * headings they control -- and a webshop catalogue is described by the top of
 * its category tree.
 *
 * llms.txt is an orientation document, not a second sitemap. It earns its place
 * by being small enough to sit in a model's context alongside the actual
 * question, so anything countable is left to the sitemap it links.
 *
 * @phpstan-type Section array{heading: string, lines: string[]}
 * @phpstan-type Link array{title: string, url: string, description: string, depth: int}
 * @phpstan-type DocumentArray array{title: string, summary: string, intro: array<string, string>, links: string[], organization?: array<mixed>, sections: Section[]}
 */
class Document
{
    /**
     * Posts the document was derived from besides those Menus and Catalogue
     * record, for its cache tags.
     *
     * @var int[]
     */
    protected array $posts = [];

    protected Menus $menus;

    protected Catalogue $catalogue;

    public function __construct()
    {
        $this->menus = new Menus;
        $this->catalogue = new Catalogue;
    }

    /**
     * Built in the language's own locale, so /sv/llms.txt reads Swedish
     * whichever request builds it -- a flush followed by a Finnish visitor's
     * fetch, a test, a cache warm-up.
     */
    public function build(string $language): string
    {
        return Languages::withLanguage($language, fn () => $this->buildInLocale($language));
    }

    protected function buildInLocale(string $language): string
    {
        /**
         * The whole document before it is rendered, for anything a site needs
         * to say that cannot be derived: what the business does (prepend an
         * `about` entry to `intro`), an intro sentence dropped by its key
         * (`language`, `translations`, `markdown`, `commerce`, `catalogue`,
         * `network`), a section renamed, reordered, added or dropped.
         *
         * @param  DocumentArray  $document
         * @param  string  $language  Language slug/code, or '' on a single-language site.
         */
        $document = apply_filters('gds/llms_txt/document', $this->document($language), $language);

        return $this->render($document);
    }

    /**
     * Every post the document was built from.
     *
     * @return int[]
     */
    public function posts(): array
    {
        return array_values(array_unique([...$this->posts, ...$this->menus->posts(), ...$this->catalogue->posts()]));
    }

    /**
     * @return DocumentArray
     */
    public function document(string $language): array
    {
        $summary = $this->summary();
        $links = [];
        $sections = [];

        foreach ($this->menus->sections($summary) as $index => [$loose, $groups]) {
            // The first menu's loose links go in the header rather than under an
            // invented heading: llms.txt allows free markdown between the summary
            // and the first `##`, and a heading made up for them would be
            // untranslated English among the client's own labels.
            if ($index === 0) {
                $links = $loose['lines'];
            } elseif ($loose['lines']) {
                $sections[] = $loose;
            }

            $sections = array_merge($sections, $groups);
        }

        return [
            'title' => Format::text(get_bloginfo('name')),
            'summary' => $summary,
            'intro' => $this->intro($language),
            'links' => $links,
            'organization' => JsonLd::organization(),
            'sections' => array_merge($this->mergeSections($sections), $this->catalogue->sections($language), $this->optionalSections()),
        ];
    }

    /**
     * @param  DocumentArray  $document
     */
    public function render(array $document): string
    {
        $header = ['# '.$document['title']];

        if ($document['summary']) {
            $header[] = '';
            $header[] = '> '.$document['summary'];
        }

        if ($intro = array_filter($document['intro'])) {
            $header[] = '';
            $header[] = implode(' ', $intro);
        }

        if ($document['links']) {
            $header[] = '';
            $header = array_merge($header, $document['links']);
        }

        if (! empty($document['organization'])) {
            array_push($header, '', '```json', (string) wp_json_encode(['@context' => 'https://schema.org'] + $document['organization'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '```');
        }

        $sections = array_map(
            fn (array $section) => Format::section($section['heading'], $section['lines']),
            array_filter($document['sections'], fn (array $section) => $section['lines'] !== []),
        );

        return implode("\n", [implode("\n", $header)."\n", ...$sections]);
    }

    /**
     * The description shown for a post, preferring the one an editor wrote, and
     * none for a post Yoast keeps out of search.
     *
     * Without $generated, an excerpt WordPress manufactures from the body copy is
     * not accepted: on a block-built page it is the first few headings run
     * together, which is tolerable as a link's gloss but not as the site summary.
     */
    public static function description(int $postId, bool $generated = true): string
    {
        $post = get_post($postId);
        if (! $post || $post->post_password !== '') {
            return '';
        }

        return self::descriptionFromSeo($post, Seo::description($postId), $generated);
    }

    /**
     * Build a post's description from an already-fetched SEO description
     * (`null` = noindex, `''` = none written), avoiding duplicate SEO lookups.
     */
    public static function descriptionFromSeo(WP_Post $post, ?string $seoDescription, bool $generated = true): string
    {
        if ($post->post_password !== '' || $seoDescription === null) {
            return '';
        }

        if ($seoDescription !== '') {
            return Format::truncate(Format::text($seoDescription));
        }

        if (! $generated && ! has_excerpt($post)) {
            return '';
        }

        return Post::with($post, fn () => has_excerpt($post)
            ? Format::truncate(Format::text(get_the_excerpt($post)))
            : self::generatedDescription($post));
    }

    protected static function generatedDescription(WP_Post $post): string
    {
        // WordPress strips the rendered content's tags without leaving a space,
        // so table cells and lines split by <br> run together
        // ("AcmeMain Street 1"). A space before each break and
        // block-level closing tag keeps them apart.
        $space = fn (string $html) => Format::replace('#(?=<br\b|</(?:p|div|li|dt|dd|td|th|tr|h[1-6]|figcaption|blockquote)>)#i', ' ', self::withoutOwnHeading($html, $post));

        return Blocks::whileRendering(static function () use ($post, $space): string {
            if (has_blocks($post->post_content)) {
                $opening = self::openingBlockExcerpt($post->post_content);
                if ($opening !== '') {
                    $rendered = (string) apply_filters('the_content', $opening);
                    $text = Format::truncate(Format::text($space($rendered)));
                    if ($text !== '') {
                        return $text;
                    }
                }
            }

            add_filter('the_content', $space, PHP_INT_MAX);

            try {
                return Format::truncate(Format::text(get_the_excerpt($post)));
            } finally {
                remove_filter('the_content', $space, PHP_INT_MAX);
            }
        });
    }

    /**
     * Extract only the opening prose blocks of a block-built post (enough to
     * cover MAX_DESCRIPTION after heading removal) so generating an excerpt for
     * menus or archives does not render dozens of downstream dynamic blocks.
     */
    protected static function openingBlockExcerpt(string $content): string
    {
        $filtered = strip_shortcodes(excerpt_remove_blocks($content));
        $blocks = parse_blocks($filtered);
        $collected = [];
        $chars = 0;
        $limit = Format::MAX_DESCRIPTION * 4;

        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            if (is_string($name) && $name !== '' && Blocks::isExcluded($name)) {
                continue;
            }

            $serialized = serialize_block($block);
            $text = trim(wp_strip_all_tags($serialized));
            if ($text === '') {
                continue;
            }

            $collected[] = $serialized;
            $chars += mb_strlen($text);

            if ($chars >= $limit) {
                break;
            }
        }

        return implode("\n", $collected);
    }

    /**
     * The content without the heading it opens with, when that is the page's
     * own -- an H1, or its title repeated: a description is read next to the
     * title already.
     */
    protected static function withoutOwnHeading(string $html, WP_Post $post): string
    {
        // Only wrappers, comments and images may come before it.
        if (! preg_match('#^(?:\s|<!--.*?-->|<(?!h[1-6]\b)[^>]*>)*+(<h([1-6])\b[^>]*>(.*?)</h\2>)#is', $html, $match, PREG_OFFSET_CAPTURE)) {
            return $html;
        }

        $isOwn = $match[2][0] === '1'
            || mb_strtolower(Format::text($match[3][0])) === mb_strtolower(Format::text(get_the_title($post)));

        return $isOwn ? substr_replace($html, '', $match[1][1], strlen($match[1][0])) : $html;
    }

    /**
     * Sections with the same heading as one, where the first appears.
     *
     * Sites that split their audience (private / business) usually repeat that
     * split in every menu -- primary, tools, contact, footer -- and four
     * "## Business" sections read as four different things.
     *
     * @param  Section[]  $sections
     * @return Section[]
     */
    protected function mergeSections(array $sections): array
    {
        $merged = [];
        $positions = [];

        foreach ($sections as $section) {
            $position = $positions[$section['heading']] ?? null;

            if ($position === null) {
                $positions[$section['heading']] = count($merged);
                $merged[] = $section;
            } else {
                $merged[$position]['lines'] = array_merge($merged[$position]['lines'], $section['lines']);
            }
        }

        return $merged;
    }

    /**
     * How to read the rest of the document, one sentence per entry, keyed so a
     * site can drop one.
     *
     * Everything here is derived from what is actually configured rather than
     * described by hand, so it cannot quietly become untrue as the site changes.
     *
     * @return array<string, string>
     */
    protected function intro(string $language): array
    {
        return array_filter([
            /* translators: %s: language name */
            'language' => sprintf(__('Written in %s.', 'gds-llms'), Languages::languageName($language)),
            'translations' => $this->translationsSentence($language),
            'markdown' => $this->markdownSentence(),
            'search' => Search::sentence(),
            'commerce' => WooCommerce::commerceSentence(),
            'catalogue' => $this->catalogue->sentence($language),
            /**
             * Whether to list the other sites on the network.
             *
             * Off by default: a network is as often a set of unrelated shops,
             * or a main site nobody visits, as it is a family of sister sites
             * a reader would want pointed at.
             */
            'network' => apply_filters('gds/llms_txt/network', false) ? $this->networkSentence() : '',
        ]);
    }

    /**
     * The same document in the site's other languages, each built from that
     * language's own menus.
     */
    protected function translationsSentence(string $language): string
    {
        $links = [];

        foreach (Languages::languages() as $other) {
            if ($other !== '' && $other !== $language) {
                $links[] = sprintf('[%s](%s)', Languages::languageName($other), Format::linkUrl(Endpoint::url($other)));
            }
        }

        /* translators: %s: list of language links */
        return $links ? sprintf(__('Also available in %s.', 'gds-llms'), wp_sprintf('%l', $links)) : '';
    }

    protected function markdownSentence(): string
    {
        $structure = (string) get_option('permalink_structure');

        if ($structure === '') {
            return '';
        }

        return sprintf(
            /* translators: %s: URL suffix, e.g. `md/` */
            __('Every page is also available as markdown at its URL followed by `%s`.', 'gds-llms'),
            str_ends_with($structure, '/') ? Markdown::SUFFIX.'/' : '/'.Markdown::SUFFIX,
        );
    }

    /**
     * Sibling sites on the same network.
     *
     * Asked whether the company sells in another country, a model reading only
     * the sections below would say no; the network knows otherwise. Read through
     * get_blog_details()/get_blog_option() rather than switch_to_blog(), which
     * would drag Polylang's per-blog static-page state into this request.
     */
    protected function networkSentence(): string
    {
        if (! is_multisite()) {
            return '';
        }

        $links = [];

        foreach (get_sites(['public' => 1, 'archived' => 0, 'deleted' => 0, 'spam' => 0]) as $site) {
            $blogId = (int) $site->blog_id;

            if ($blogId === get_current_blog_id() || ! get_blog_option($blogId, 'blog_public')) {
                continue;
            }

            $details = get_blog_details($blogId);
            $name = $details ? $details->blogname : '';

            if (! $name) {
                continue;
            }

            $locale = (string) get_blog_option($blogId, 'WPLANG');

            $link = sprintf('[%s](%s)', Format::linkLabel($name), Format::linkUrl(get_home_url($blogId)));
            /* translators: 1: site link, 2: language name */
            $links[] = $locale ? sprintf(__('%1$s in %2$s', 'gds-llms'), $link, Languages::languageName($locale)) : $link;
        }

        /* translators: %s: list of site links */
        return $links ? sprintf(__('Related sites: %s.', 'gds-llms'), wp_sprintf('%l', $links)) : '';
    }

    /**
     * Where the exhaustive lists live. The `Optional` heading stays English: the
     * llms.txt format gives that word its meaning.
     *
     * @return Section[]
     */
    protected function optionalSections(): array
    {
        $url = $this->sitemapUrl();

        return $url ? [[
            'heading' => 'Optional',
            'lines' => [Format::linkLine(__('Sitemap', 'gds-llms'), $url, __('Every indexable URL, split by content type.', 'gds-llms'))],
        ]] : [];
    }

    protected function sitemapUrl(): string
    {
        return Seo::sitemapUrl() ?: (string) get_sitemap_url('index');
    }

    protected function summary(): string
    {
        $frontPage = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;

        if ($frontPage > 0) {
            $this->posts[] = $frontPage;
            $summary = self::description($frontPage, false);
        } else {
            // A front page of latest posts is described in SEO plugin settings.
            $summary = Format::truncate(Format::text(Seo::homeDescription()));
        }

        return $summary ?: $this->tagline();
    }

    /**
     * The tagline, unless it is still the one WordPress installs with.
     */
    protected function tagline(): string
    {
        $tagline = Format::truncate(Format::text(get_bloginfo('description')));
        $defaults = [__('Just another WordPress site')];

        if (is_multisite()) {
            /* translators: %s: Network title. */
            $defaults[] = sprintf(__('Just another %s site'), get_network()->site_name ?? '');
        }

        return in_array($tagline, $defaults, true) || preg_match('/^Just another .+ site$/', $tagline) ? '' : $tagline;
    }
}

<?php

namespace GeneroWP\Llms\Markdown;

use Genero\Sage\CacheTags\Tags\CoreTags;
use GeneroWP\Llms\Format;
use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Post;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_Term;
use WP_User;

/**
 * A listing -- the blog, a category or tag, a post type archive, a shop, a
 * page standing in for one -- built from its query, since no template
 * renders: the title and introduction, a term's subterms, the result count,
 * each post as a link with its description (and a product's price), then
 * the pages.
 */
class ArchiveSource implements Source
{
    /**
     * @param  string  $url  the listing's own URL
     * @param  string|null  $introHtml  pre-rendered intro content for a page standing in for a listing
     */
    public function __construct(protected WP_Query $query, protected string $url, protected ?string $introHtml = null) {}

    public function url(): string
    {
        return $this->url;
    }

    public function cacheTags(): array
    {
        $tags = [CoreTags::query($this->query)];
        $object = get_queried_object();

        if ($object instanceof WP_Post || $object instanceof WP_Term || $object instanceof WP_Post_Type) {
            $tags[] = CoreTags::queriedObject($object);
            if ($object instanceof WP_Term) {
                $tags[] = CoreTags::taxonomy($object->taxonomy);
            }
        } elseif ($object instanceof WP_User) {
            $tags[] = CoreTags::users($object);
        }

        if (is_home() || is_date() || $object instanceof WP_User) {
            $tags[] = CoreTags::archive($this->query->get('post_type') ?: 'post');
        }

        return $tags;
    }

    public function html(): string
    {
        [$title, $intro] = $this->heading();
        $page = max(1, (int) $this->query->get('paged'));
        $pages = (int) $this->query->max_num_pages;

        // The title goes in <title>: the converter makes it the H1 unless the
        // introduction starts with one.
        $main = $intro.($page === 1 ? $this->children() : '');

        // A posts page whose content lists the posts itself, with a Query Loop
        // say, is the listing already, and pages through it its own way.
        if (! (get_queried_object() instanceof WP_Post && PageListing::linksAny($intro, $this->query->posts))) {
            $main .= $this->results($page, $pages);
        }

        return sprintf(
            '<html lang="%s"><head><title>%s</title><link rel="canonical" href="%s">%s</head><body><main>%s</main></body></html>',
            esc_attr(get_bloginfo('language')),
            esc_html($title),
            esc_url($this->url),
            Languages::alternateLinks(),
            $main
        );
    }

    /**
     * The result count, this page's posts and the other pages.
     */
    protected function results(int $page, int $pages): string
    {
        $html = '<p>'.esc_html(Format::resultCount((int) $this->query->found_posts, $page, $pages)).'</p>';
        $html .= $this->list(array_map(fn (WP_Post $post) => self::item($post), array_filter($this->query->posts, fn ($post) => $post instanceof WP_Post)));

        // The neighbouring pages' own markdown, where a reader paging through
        // is going: the count above says which page of how many this is.
        $links = [];
        if ($page > 1) {
            $links[] = $this->pageLink($page - 1, __('&laquo; Previous Page'));
        }
        if ($page < $pages) {
            $links[] = $this->pageLink($page + 1, __('Next Page &raquo;'));
        }

        return $html.$this->list($links);
    }

    protected function pageLink(int $page, string $label): string
    {
        $url = get_pagenum_link($page, false);
        if ((string) get_option('permalink_structure') !== '') {
            $url = strtok($url, '?#') ?: $url;
        }

        return sprintf('<a href="%s">%s</a>', esc_url(Endpoint::url($url) ?: $url), esc_html($label));
    }

    /**
     * The title and introduction: a page in front of the listing -- the posts
     * page, a page standing in for an archive -- carries what an editor
     * wrote; an archive has its own title and description.
     *
     * @return array{string, string}
     */
    protected function heading(): array
    {
        $object = get_queried_object();

        if ($object instanceof WP_Post) {
            $intro = $this->introHtml ?? Post::with($object, fn () => Blocks::whileRendering(
                fn (): string => (string) apply_filters('the_content', $object->post_content),
            ));

            return [Format::text(get_the_title($object)), $intro];
        }

        return is_home()
            ? [Format::text(get_bloginfo('name')), '']
            : [$this->archiveTitle(), (string) get_the_archive_description()];
    }

    /**
     * The archive's own title without WordPress' taxonomy or archive prefix
     * ("Category:", "Archives:", etc.), matching what themes and WooCommerce
     * print as the page heading.
     */
    protected function archiveTitle(): string
    {
        $stripPrefix = static fn (): string => '';
        add_filter('get_the_archive_title_prefix', $stripPrefix, PHP_INT_MAX);

        try {
            return Format::text(get_the_archive_title());
        } finally {
            remove_filter('get_the_archive_title_prefix', $stripPrefix, PHP_INT_MAX);
        }
    }

    /**
     * A term's subterms -- a product category's subcategories -- each linked,
     * under the taxonomy's name: the way down to a narrower listing, which
     * the results alone don't show. Empty ones are left out, as WordPress'
     * category widgets leave them out.
     */
    protected function children(): string
    {
        $term = get_queried_object();

        if (! $term instanceof WP_Term || ! is_taxonomy_hierarchical($term->taxonomy)) {
            return '';
        }

        $children = get_terms(['taxonomy' => $term->taxonomy, 'parent' => $term->term_id, 'hide_empty' => true]);
        $links = [];
        foreach (is_array($children) ? $children : [] as $child) {
            if (Endpoint::isNoindex($child)) {
                continue;
            }

            $url = get_term_link($child);

            if (is_string($url)) {
                $links[] = sprintf('<a href="%s">%s</a>', esc_url($url), esc_html($child->name));
            }
        }

        $taxonomy = get_taxonomy($term->taxonomy);

        return $links && $taxonomy ? '<p><strong>'.esc_html((string) $taxonomy->labels->name).'</strong></p>'.$this->list($links) : '';
    }

    /**
     * One post's line: its link, and the link to its markdown where given
     * (search results, which an agent reads either way), its date, a
     * product's price and its description -- Document::description()'s
     * unless one is given.
     */
    public static function item(WP_Post $post, string $markdownUrl = '', ?string $description = null): string
    {
        $item = sprintf('<a href="%s">%s</a>', esc_url((string) get_permalink($post)), esc_html(Format::text(get_the_title($post))));

        if ($markdownUrl !== '') {
            $item .= sprintf(' (<a href="%s">markdown</a>)', esc_url($markdownUrl));
        }

        if (Post::isDated($post)) {
            $item .= ' ('.esc_html((string) get_the_date('Y-m-d', $post)).')';
        }

        if ($price = WooCommerce::priceText($post)) {
            $item .= ' — '.esc_html($price);
        }
        // Check post_password directly rather than cookie-dependent post_password_required().
        if ($post->post_password === '' && ($description ??= Document::description($post->ID))) {
            $item .= ': '.esc_html($description);
        }

        /**
         * One post of a listing, as HTML the converter reads: its link, a
         * product's price and its description. For adding what a reader
         * should know of every post -- its date, its author, a field.
         *
         * @param  string  $item
         * @param  WP_Post  $post
         */
        return (string) apply_filters('gds/llms/markdown_listing_item', $item, $post);
    }

    /**
     * @param  string[]  $items
     */
    protected function list(array $items): string
    {
        return $items ? '<ul><li>'.implode('</li><li>', $items).'</li></ul>' : '';
    }
}

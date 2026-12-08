<?php

namespace GeneroWP\Llms\Markdown;

use Genero\Sage\CacheTags\Tags\CoreTags;
use GeneroWP\Llms\Format;
use GeneroWP\Llms\Integrations\FacetWP;
use GeneroWP\Llms\Integrations\WooCommerce;
use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Post;
use GeneroWP\Llms\Seo\Seo;
use WP_Post;

/**
 * A singular page's post content rendered on its own, with the metadata the
 * template would have printed in its `<head>`.
 */
class ContentSource implements Source
{
    protected ?string $html = null;

    protected ?string $renderedContent = null;

    public function __construct(protected WP_Post $post) {}

    public function url(): string
    {
        return (string) get_permalink($this->post);
    }

    /**
     * Rendered once: PageListing inspects it before deciding between ContentSource
     * and ArchiveSource, so the_content never runs twice.
     */
    public function renderedContent(): string
    {
        return $this->renderedContent ??= Post::with($this->post, function (): string {
            $content = Blocks::whileRendering(
                fn (): string => (string) apply_filters('the_content', get_the_content(null, false, $this->post)),
            );

            /**
             * The HTML converted in `content` mode, for adding what the site's
             * template renders outside the content -- a product's price, a
             * recipe's ingredients from post meta -- without touching the HTML page.
             *
             * @param  string  $content  the rendered post content
             * @param  WP_Post  $post
             */
            return (string) apply_filters('gds/llms/markdown_content', $content, $this->post);
        });
    }

    /**
     * Rendered once: PageListing reads it before the endpoint converts it.
     */
    public function html(): string
    {
        return $this->html ??= $this->render();
    }

    public function cacheTags(): array
    {
        return CoreTags::posts([$this->post]);
    }

    protected function render(): string
    {
        return Post::with($this->post, fn () => $this->document());
    }

    protected function document(): string
    {
        $content = $this->renderedContent();

        $html = sprintf(
            '<html lang="%s"><head>%s</head><body><main>%s</main></body></html>',
            esc_attr(get_bloginfo('language')),
            $this->head(),
            $content
        );

        return FacetWP::fill($html, $this->url());
    }

    /**
     * The metadata a page's `<head>` would carry, for the frontmatter and
     * JSON-LD: Yoast's where it is active, otherwise the post's own excerpt and
     * featured image.
     */
    protected function head(): string
    {
        $post = $this->post;
        $seo = Seo::head($post);
        $description = ($seo['description'] ?? '')
            ?: Seo::postDescription($post)
            ?: (has_excerpt($post) ? get_the_excerpt($post) : '');
        $image = ($seo['image'] ?? '') ?: (string) get_the_post_thumbnail_url($post, 'full');
        $schema = $seo['schema'] ?? [];

        // A front page's post title is often an admin label ("Home", "Front page")
        // that the theme never shows; visitors see the document's title.
        $title = $this->isFrontPage()
            ? (Format::text($seo['title'] ?? '') ?: Format::text(get_bloginfo('name')))
            : Format::text(get_the_title($post));

        $head = sprintf('<title>%s</title>', esc_html($title));
        $head .= sprintf('<link rel="canonical" href="%s">', esc_url($this->url()));
        $head .= sprintf('<meta property="article:modified_time" content="%s">', esc_attr((string) get_post_modified_time('c', true, $post)));

        if ($description !== '') {
            $head .= sprintf('<meta name="description" content="%s">', esc_attr(Format::text($description)));
        }
        if ($image !== '') {
            $head .= sprintf('<meta property="og:image" content="%s">', esc_url($image));
        }
        $head .= $this->articleMeta();
        $head .= Languages::alternateLinks();
        $head .= WooCommerce::productMeta($post);
        if ($schema) {
            $head .= '<script type="application/ld+json">'.wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG).'</script>';
        }

        return $head;
    }

    /**
     * An article's date, byline and terms, which the theme's template prints
     * around the content: the frontmatter's where no schema Article says them.
     */
    protected function articleMeta(): string
    {
        $post = $this->post;

        if (! Post::isDated($post)) {
            return '';
        }

        $meta = sprintf('<meta property="article:published_time" content="%s">', esc_attr((string) get_post_time('c', true, $post)));
        $names = [];

        if (post_type_supports($post->post_type, 'author')) {
            $names['author'] = [get_the_author_meta('display_name', (int) $post->post_author)];
        }
        foreach (['category' => 'category', 'tag' => 'post_tag'] as $name => $taxonomy) {
            $terms = get_the_terms($post, $taxonomy);

            foreach (is_array($terms) ? $terms : [] as $term) {
                // "Uncategorized" is the absence of a category.
                if ($term->slug !== 'uncategorized') {
                    $names[$name][] = $term->name;
                }
            }
        }

        foreach ($names as $name => $values) {
            foreach ($values as $value) {
                // Term names are stored with their entities.
                $meta .= sprintf('<meta name="gds-llms:%s" content="%s">', $name, esc_attr(Format::text($value)));
            }
        }

        return $meta;
    }

    /**
     * The front page in any language: Polylang and WPML give each language its
     * own translation of the page the option names.
     */
    protected function isFrontPage(): bool
    {
        $front = (int) get_option('page_on_front');

        if ($front === 0) {
            return false;
        }

        return in_array($this->post->ID, [$front, ...Languages::postTranslations($front)], true);
    }
}

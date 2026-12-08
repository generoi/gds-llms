<?php

namespace GeneroWP\Llms\LlmsTxt;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * A webshop's catalogue as llms.txt sections: the top level of each catalogue
 * taxonomy.
 *
 * @phpstan-import-type Section from Document
 */
class Catalogue
{
    public const MAX_LISTED = 100;

    /**
     * Landing pages linked from the intro, for the document's cache tags.
     *
     * @var int[]
     */
    protected array $posts = [];

    /**
     * Memoized landing page lookups keyed by language + taxonomy.
     *
     * @var array<string, ?WP_Post>
     */
    protected array $landingPages = [];

    /**
     * @return int[]
     */
    public function posts(): array
    {
        return $this->posts;
    }

    /**
     * @return string[]
     */
    public function taxonomies(): array
    {
        /**
         * Taxonomies listed as a catalogue, by their top level of terms.
         *
         * Only product categories by default: most sites' other public
         * taxonomies group staff, news or references, which is noise in an
         * orientation document. A site with its own product taxonomy adds it.
         *
         * @param  string[]  $taxonomies
         */
        $taxonomies = (array) apply_filters('gds/llms_txt/taxonomies', ['product_cat']);

        // A taxonomy registered without public archives (`publicly_queryable`
        // off) would be a list of links that all 404.
        return array_values(array_filter(
            $taxonomies,
            fn (string $taxonomy) => taxonomy_exists($taxonomy) && is_taxonomy_viewable($taxonomy),
        ));
    }

    /**
     * Each catalogue as its top level of terms.
     *
     * A model asked about a webshop almost always wants to know what it sells,
     * and the top level of the category tree answers that in a couple of dozen
     * lines. Going deeper is sitemap territory. Term descriptions are left out
     * too -- they usually hold landing-page marketing copy, which buries the
     * structure the tree exists to convey.
     *
     * @return Section[]
     */
    public function sections(string $language): array
    {
        $sections = [];

        foreach ($this->taxonomies() as $taxonomy) {
            $sections[] = [
                'heading' => $this->label($taxonomy),
                'lines' => array_map(
                    fn (WP_Term $term) => Format::linkLine($term->name, $this->termLink($term)),
                    array_filter($this->topLevelTerms($taxonomy, $language), fn (WP_Term $term) => ! Markdown::isNoindex($term)),
                ),
            ];
        }

        return $sections;
    }

    /**
     * The catalogue trees, named and linked, where a page carries the
     * taxonomy's rewrite slug. Their landing pages are otherwise only section
     * headings further down, so without this there is no link to either root.
     */
    public function sentence(string $language = ''): string
    {
        $links = [];
        $types = [];

        foreach ($this->taxonomies() as $taxonomy) {
            if ($page = $this->landingPage($taxonomy)) {
                // Recorded either way: lifting its noindex changes the document.
                $this->posts[] = $page->ID;

                if (Markdown::isNoindex($page)) {
                    continue;
                }

                $links[] = sprintf('[%s](%s)', Format::linkLabel($page->post_title), Format::linkUrl((string) get_permalink($page)));
                $types = array_merge($types, (array) get_taxonomy($taxonomy)->object_type);
            }
        }

        if (! $links) {
            return '';
        }

        // What the trees hold: WooCommerce products by default, a site's own
        // product post type when it lists its own taxonomy.
        $uniqueTypes = array_values(array_unique(array_filter($types, 'is_string')));
        $count = $this->countPublished($uniqueTypes, $language);
        if ($count <= 0) {
            return '';
        }

        return sprintf(
            /* translators: 1: number of products, 2: list of category links */
            _n('The %1$s product is organised under %2$s.', 'The %1$s products are organised under %2$s.', $count, 'gds-llms'),
            Format::number($count),
            // Core's translated list separators: "a, b, and c".
            wp_sprintf('%l', $links),
        );
    }

    /**
     * Count published posts of $types, scoped to $language on multilingual sites.
     *
     * @param  string[]  $types
     */
    protected function countPublished(array $types, string $language): int
    {
        if ($types === []) {
            return 0;
        }

        if ($language !== '' && Languages::isActive()) {
            $query = new WP_Query([
                'post_type' => $types,
                'post_status' => 'publish',
                'posts_per_page' => 1,
                'fields' => 'ids',
                'no_found_rows' => false,
                'lang' => $language,
                'suppress_filters' => false,
            ]);

            return (int) $query->found_posts;
        }

        return array_sum(array_map(static fn (string $type): int => (int) (wp_count_posts($type)->publish ?? 0), $types));
    }

    /**
     * @return WP_Term[]
     */
    protected function topLevelTerms(string $taxonomy, string $language): array
    {
        $args = [
            'taxonomy' => $taxonomy,
            'parent' => 0,
            'hide_empty' => true,
            'orderby' => 'name',
            'order' => 'ASC',
            'number' => self::MAX_LISTED,
            // WooCommerce's catch-all "Uncategorized" says nothing about the catalogue.
            'exclude' => $taxonomy === 'product_cat' ? $this->defaultCategories() : [],
        ];

        $args = Languages::termQueryArgs($args, $language);

        $terms = get_terms($args);

        if (is_wp_error($terms)) {
            throw new \RuntimeException(sprintf('Listing %s terms failed: %s', $taxonomy, $terms->get_error_message()));
        }

        return $terms;
    }

    /**
     * WooCommerce's default product category, in every language: Polylang and
     * WPML give each language its own term, and the option holds only one.
     *
     * @return int[]
     */
    protected function defaultCategories(): array
    {
        $default = (int) get_option('default_product_cat');

        if (! $default) {
            return [$default];
        }

        return array_values(array_unique([$default, ...Languages::termTranslations($default, 'product_cat')]));
    }

    protected function termLink(WP_Term $term): string
    {
        $link = get_term_link($term);

        if (is_wp_error($link)) {
            throw new \RuntimeException(sprintf('No link for %s term %d: %s', $term->taxonomy, $term->term_id, $link->get_error_message()));
        }

        return $link;
    }

    /**
     * The publicly viewable page a taxonomy is rewritten under, if the site has one.
     */
    protected function landingPage(string $taxonomy): ?WP_Post
    {
        $key = Languages::current()."\0".$taxonomy;
        if (array_key_exists($key, $this->landingPages)) {
            return $this->landingPages[$key];
        }

        $object = get_taxonomy($taxonomy);
        $slug = $object && is_array($object->rewrite) ? ($object->rewrite['slug'] ?? '') : '';
        $page = $slug ? get_page_by_path($slug) : null;

        if (! $page instanceof WP_Post || ! is_post_publicly_viewable($page)) {
            $page = null;
        }

        return $this->landingPages[$key] = $page;
    }

    /**
     * Section heading for a taxonomy: the title of the landing page it is
     * rewritten under where there is one, because that is the name the site
     * actually uses; registered labels are often untranslated developer strings.
     */
    protected function label(string $taxonomy): string
    {
        $object = get_taxonomy($taxonomy);
        $page = $this->landingPage($taxonomy);
        $title = $page && ! Markdown::isNoindex($page)
            ? $page->post_title
            : ($object ? $object->labels->name : $taxonomy);

        return Format::text($title);
    }
}

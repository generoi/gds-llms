<?php

namespace GeneroWP\Llms\LlmsTxt;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Seo\Seo;
use WP_Post;
use WP_Term;

/**
 * The site's menus as llms.txt sections.
 *
 * @phpstan-import-type Section from Document
 * @phpstan-import-type Link from Document
 */
class Menus
{
    /**
     * Posts the listed links point at, for the document's cache tags.
     *
     * @var int[]
     */
    protected array $posts = [];

    /**
     * @return int[]
     */
    public function posts(): array
    {
        return $this->posts;
    }

    /**
     * Every menu assigned to a location, keyed by location, primary first.
     *
     * Locations are named differently on nearly every site, so rather than
     * guessing which ones matter all assigned ones are used and a site removes
     * what it does not want listed. A menu assigned to two locations -- the
     * mobile navigation usually reuses the primary one -- appears once.
     *
     * @return array<string, int>
     */
    public function locations(): array
    {
        $assigned = array_filter(get_nav_menu_locations());
        $locations = array_keys(array_intersect_key(get_registered_nav_menus(), $assigned));
        usort($locations, fn (string $a, string $b) => ($b === 'primary_navigation') <=> ($a === 'primary_navigation'));

        /**
         * The menu locations listed, in order. The first is treated as the
         * primary navigation.
         *
         * @param  string[]  $locations
         */
        $locations = (array) apply_filters('gds/llms_txt/menus', $locations);

        $menus = [];

        foreach ($locations as $location) {
            $menuId = Languages::navMenuId((int) ($assigned[$location] ?? 0));

            if ($menuId && ! in_array($menuId, $menus, true)) {
                $menus[$location] = $menuId;
            }
        }

        return $menus;
    }

    /**
     * Each menu as its loose links plus one section per dropdown.
     *
     * A top-level item with children -- a dropdown, a mega menu, a footer column
     * -- becomes a heading, with its own link (unless it is a `#` placeholder)
     * and its children as the links under it. Deeper levels keep the menu's
     * nesting: a mega menu column is a line of its own with its links indented
     * beneath it, as a link when it has one, else as the label it is on the page.
     * Childless top-level items are loose links, filed under the menu's own name,
     * which is what the client called it.
     *
     * Each URL is listed once, where it first appears: footers mostly repeat the
     * primary navigation, and a model gains nothing from reading it twice. A
     * description shared by several links -- typically a Yoast template, or the
     * front page's text inherited by every page without its own -- says nothing
     * about any of them and is dropped, as is one that repeats the summary.
     *
     * @return list<array{Section, Section[]}>
     */
    public function sections(string $summary): array
    {
        $menus = [];
        $seen = [];

        foreach ($this->locations() as $location => $menuId) {
            $object = wp_get_nav_menu_object($menuId);
            $children = [];

            /**
             * A menu's items as llms.txt reads them: replace one that a menu
             * plugin renders itself -- a mega menu panel standing in for a
             * page list -- with the items it stands for.
             *
             * @param  object[]  $items  wp_get_nav_menu_items() objects
             * @param  string  $location  the menu location
             */
            $items = (array) apply_filters('gds/llms_txt/menu_items', wp_get_nav_menu_items($menuId) ?: [], $location);
            $switcherClasses = Languages::menuSwitcherClasses();

            foreach ($items as $item) {
                // Language switchers: the intro already links every language's
                // llms.txt. A dropdown's languages hang off the parent, so
                // skipping that skips them too.
                if ($switcherClasses !== [] && array_intersect($switcherClasses, (array) $item->classes)) {
                    continue;
                }

                $children[(int) $item->menu_item_parent][] = $item;
            }

            $loose = [];
            $groups = [];

            foreach ($children[0] ?? [] as $item) {
                $itemId = (int) $item->ID;
                if (! isset($children[$itemId])) {
                    $loose = array_merge($loose, $this->links($item, $children, $seen, 0));

                    continue;
                }

                $resolved = $this->resolveItem($item, $seen, 0);
                $visiting = [$itemId => true];

                if ($resolved['suppressed']) {
                    // A private, draft, or noindex parent must never leak its
                    // title as a `## Heading`, while still keeping public children.
                    foreach ($children[$itemId] as $child) {
                        $loose = array_merge($loose, $this->links($child, $children, $seen, 0, $visiting));
                    }

                    continue;
                }

                // The heading's own link, then its children at the section's top level.
                $links = $resolved['link'] ? [$resolved['link']] : [];
                foreach ($children[$itemId] as $child) {
                    $links = array_merge($links, $this->links($child, $children, $seen, 0, $visiting));
                }

                $groups[] = ['heading' => Format::text($item->title), 'links' => array_values($links)];
            }

            $menus[] = [['heading' => $object ? Format::text($object->name) : '', 'links' => $loose], $groups];
        }

        // The summary has already said its text once.
        $descriptions = $summary !== '' ? [$summary => 1] : [];

        foreach ($menus as [$loose, $groups]) {
            foreach (array_merge([$loose], $groups) as $section) {
                foreach ($section['links'] as $link) {
                    if ($link['description'] !== '') {
                        $descriptions[$link['description']] = ($descriptions[$link['description']] ?? 0) + 1;
                    }
                }
            }
        }

        $format = fn (array $section) => [
            'heading' => $section['heading'],
            'lines' => array_map(fn (array $link) => str_repeat('  ', $link['depth']).($link['url'] === ''
                ? '- '.Format::text($link['title'])
                : Format::linkLine(
                    $link['title'],
                    $link['url'],
                    ($descriptions[$link['description']] ?? 0) > 1 ? '' : $link['description'],
                )), $section['links']),
        ];

        return array_map(fn (array $menu) => [
            $format($menu[0]),
            array_values(array_filter(array_map($format, $menu[1]), fn (array $group) => $group['lines'] !== [])),
        ], $menus);
    }

    /**
     * An item's own link followed by its descendants', depth first and one level
     * deeper, skipping placeholders and URLs already listed. An item without a
     * link of its own that still has links beneath it stays as a label, so its
     * children keep their group, unless the item itself is suppressed
     * (private, draft, noindex, or non-viewable).
     *
     * @param  array<int, object[]>  $children
     * @param  array<string, bool>  $seen
     * @param  array<int, bool>  $visiting
     * @return Link[]
     */
    protected function links(object $item, array $children, array &$seen, int $depth, array $visiting = []): array
    {
        $itemId = (int) $item->ID;
        if ($itemId > 0) {
            if (isset($visiting[$itemId])) {
                return [];
            }
            $visiting[$itemId] = true;
        }

        $resolved = $this->resolveItem($item, $seen, $depth);
        $link = $resolved['link'];
        $suppressed = $resolved['suppressed'];

        $childDepth = $suppressed ? $depth : $depth + 1;
        $descendants = [];
        foreach ($children[$itemId] ?? [] as $child) {
            $descendants = array_merge($descendants, $this->links($child, $children, $seen, $childDepth, $visiting));
        }

        if (! $link && ! $suppressed && $descendants && ($title = Format::text($item->title)) !== '') {
            $link = ['title' => $title, 'url' => '', 'description' => '', 'depth' => $depth];
        }

        return $link ? [$link, ...$descendants] : $descendants;
    }

    /**
     * Resolve a menu item to its link and whether the target itself is suppressed
     * (unpublished/private/noindex/non-viewable), distinguishing suppressed
     * targets from intentional `#` placeholders and already-seen URLs.
     *
     * @param  array<string, bool>  $seen
     * @return array{link: Link|null, suppressed: bool}
     */
    protected function resolveItem(object $item, array &$seen, int $depth): array
    {
        $url = $this->absoluteUrl((string) $item->url);
        $key = untrailingslashit($url);
        $postId = $item->type === 'post_type' ? (int) $item->object_id : 0;

        if ($postId) {
            $this->posts[] = $postId;
        }

        $post = null;
        $seoDescription = '';

        if ($item->type === 'post_type') {
            $post = $postId ? get_post($postId) : null;
            if (! $post instanceof WP_Post || ! is_post_publicly_viewable($post)) {
                return ['link' => null, 'suppressed' => true];
            }

            // Single SEO lookup covers both noindex and description.
            $seoDescription = Seo::description($postId);
            if ($seoDescription === null) {
                return ['link' => null, 'suppressed' => true];
            }
        } elseif ($item->type === 'taxonomy') {
            $taxonomy = is_string($item->object ?? null) ? $item->object : '';
            $term = get_term((int) $item->object_id, $taxonomy);
            if (! $term instanceof WP_Term || ! is_taxonomy_viewable($term->taxonomy) || Markdown::isNoindex($term)) {
                return ['link' => null, 'suppressed' => true];
            }
        } elseif ($item->type === 'post_type_archive') {
            $postType = is_string($item->object ?? null) ? $item->object : '';
            if ($postType === '' || ! is_post_type_viewable($postType)) {
                return ['link' => null, 'suppressed' => true];
            }
        }

        if ($url === '' || isset($seen[$key])) {
            return ['link' => null, 'suppressed' => false];
        }

        $seen[$key] = true;
        $title = Format::text($item->title);

        return [
            'link' => [
                // A label of only symbols (an `@` icon for an email link) reads as nothing.
                'title' => preg_match('/[\p{L}\p{N}]/u', $title) ? $title : Format::replace('#^(mailto:|tel:|https?://)#', '', $url),
                'url' => $url,
                // Check post_password directly rather than cookie-dependent post_password_required().
                'description' => $post instanceof WP_Post && $post->post_password === ''
                    ? Document::descriptionFromSeo($post, $seoDescription)
                    : '',
                'depth' => $depth,
            ],
            'suppressed' => false,
        ];
    }

    /**
     * A menu item's URL made absolute, or '' when it is not a link at all: `#`
     * placeholders, in-page anchors that open a cookie dialog, empty custom links.
     */
    protected function absoluteUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '#') || str_starts_with(strtolower($url), 'javascript:')) {
            return '';
        }

        return \WP_Http::make_absolute_url($url, home_url('/'));
    }
}

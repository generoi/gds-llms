<?php

namespace GeneroWP\Llms\Markdown;

use GeneroWP\Llms\Format;
use GeneroWP\Llms\Seo\Seo;

/**
 * A page's JSON-LD without what every page of a site repeats: the wrappers
 * describing the site and the document, the breadcrumb (a frontmatter field)
 * and the site's Organization (in llms.txt). The page's own entities -- a
 * Recipe, a Product, an Article -- are left as they are.
 */
class JsonLd
{
    protected const DROPPED = ['WebSite', 'SearchAction', 'ImageObject', 'WebPage', 'BreadcrumbList'];

    /**
     * @param  array<mixed>  $blocks  decoded JSON-LD blocks
     * @return array<mixed>
     */
    public static function trim(array $blocks): array
    {
        if ($blocks === []) {
            return [];
        }

        /**
         * The schema.org types left out of a page's JSON-LD. A node goes when
         * every one of its types is listed, so a `["WebPage","FAQPage"]` stays.
         *
         * @param  string[]  $types
         */
        $dropped = (array) apply_filters('gds/llms/json_ld_dropped_types', self::DROPPED);
        $organization = null;
        $trimmed = [];

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                $trimmed[] = $block;

                continue;
            }

            $graph = $block['@graph'] ?? (array_is_list($block) ? $block : null);
            $nodes = [];

            foreach ($graph ?? [$block] as $node) {
                if (! is_array($node)) {
                    $nodes[] = $node;
                } elseif (in_array('Organization', (array) ($node['@type'] ?? []), true) && ($organization ??= self::organization()) && self::isSame($node, $organization)) {
                    continue;
                } elseif (! self::isOnly($node, $dropped)) {
                    $nodes[] = $node;
                } else {
                    array_push($nodes, ...self::mainEntities($node, $block['@context'] ?? null, $graph === null));
                }
            }

            /**
             * The nodes of one JSON-LD block, after the default trim. Return
             * the ones to keep, such as without the Recipe a page's markdown
             * already spells out.
             *
             * @param  array<mixed>  $nodes
             */
            $nodes = array_values((array) apply_filters('gds/llms/json_ld_nodes', $nodes));

            if (! $nodes) {
                continue;
            }

            if (isset($block['@graph'])) {
                $trimmed[] = array_replace($block, ['@graph' => $nodes]);
            } elseif ($graph !== null) {
                $trimmed[] = $nodes;
            } else {
                array_push($trimmed, ...$nodes);
            }
        }

        return $trimmed;
    }

    /**
     * The site's Organization, which llms.txt carries once and pages therefore
     * leave out: the one in Yoast's home page schema, or none -- and then pages
     * keep theirs.
     *
     * @return array<mixed>
     */
    public static function organization(): array
    {
        // When an SEO plugin handles llms.txt itself, nothing would carry it.
        if (Seo::handlesLlmsTxt()) {
            return [];
        }

        $organization = [];
        foreach (self::nodes([Seo::head()['schema'] ?? []]) as $node) {
            if (in_array('Organization', (array) ($node['@type'] ?? []), true)) {
                $organization = $node;
                break;
            }
        }

        /**
         * The schema.org Organization printed once in llms.txt and left out of
         * each page's JSON-LD (matched by `@id`, else `name`). Return `[]` to
         * print none and leave the pages' as they are.
         *
         * @param  array<mixed>  $organization  from Yoast's home page schema
         */
        return (array) apply_filters('gds/llms_txt/organization', $organization);
    }

    /**
     * The first BreadcrumbList's crumbs, in order.
     *
     * @param  array<mixed>  $blocks
     * @return array<array{name: string, url?: string}>
     */
    public static function breadcrumb(array $blocks): array
    {
        $nodes = self::nodes($blocks);

        foreach ($nodes as $node) {
            if (! in_array('BreadcrumbList', (array) ($node['@type'] ?? []), true)) {
                continue;
            }

            $items = array_filter((array) ($node['itemListElement'] ?? []), 'is_array');
            usort($items, fn (array $a, array $b) => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));
            $crumbs = [];

            foreach ($items as $item) {
                $target = $item['item'] ?? '';
                $name = $item['name'] ?? (is_array($target) ? ($target['name'] ?? '') : '');
                $url = is_array($target) ? ($target['@id'] ?? $target['url'] ?? '') : $target;

                if (is_string($name) && ($name = Format::text($name)) !== '') {
                    $crumbs[] = ['name' => $name] + (is_string($url) && $url !== '' ? ['url' => $url] : []);
                }
            }

            return $crumbs;
        }

        return [];
    }

    /**
     * The schema.org nodes of every block, out of their `@graph`s and lists.
     *
     * @param  array<mixed>  $blocks
     * @return array<array<mixed>>
     */
    public static function nodes(array $blocks): array
    {
        $nodes = [];
        foreach ($blocks as $data) {
            if (is_array($data)) {
                array_push($nodes, ...array_values(array_filter($data['@graph'] ?? (array_is_list($data) ? $data : [$data]), 'is_array')));
            }
        }

        return $nodes;
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<mixed>  $types
     */
    protected static function isOnly(array $node, array $types): bool
    {
        $own = (array) ($node['@type'] ?? []);

        return $own !== [] && array_diff($own, $types) === [];
    }

    /**
     * What a dropped wrapper holds written out as its `mainEntity`, rather than
     * referred to by `@id`, is the page's own.
     *
     * @param  array<mixed>  $node
     * @return array<array<mixed>>
     */
    protected static function mainEntities(array $node, mixed $context, bool $standalone): array
    {
        $entities = $node['mainEntity'] ?? [];

        if (! is_array($entities)) {
            return [];
        }

        $entities = array_values(array_filter(
            array_is_list($entities) ? $entities : [$entities],
            fn (mixed $entity) => is_array($entity) && isset($entity['@type']),
        ));

        // Out of a block of its own, an entity needs the block's context.
        return $standalone && $context !== null
            ? array_map(fn (array $entity) => ['@context' => $context] + $entity, $entities)
            : $entities;
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<mixed>  $organization
     */
    protected static function isSame(array $node, array $organization): bool
    {
        if (! in_array('Organization', (array) ($node['@type'] ?? []), true)) {
            return false;
        }

        $key = isset($node['@id'], $organization['@id']) ? '@id' : 'name';

        return isset($node[$key], $organization[$key]) && $node[$key] === $organization[$key];
    }
}

<?php

namespace GeneroWP\Llms\Markdown;

use Dom\HTMLDocument;
use GeneroWP\Llms\Format;

/**
 * A page's metadata, laid out as Cloudflare's Markdown for Agents lays it out:
 * YAML frontmatter before the content, the page's JSON-LD in a fenced `json`
 * block after it.
 */
class Frontmatter
{
    /**
     * Fields written as an indented block rather than on one line.
     */
    protected const BLOCK_FIELDS = ['agent'];

    /**
     * @param  string  $base  absolute URL of the page, the `url` without a canonical link
     */
    public function __construct(protected HTMLDocument $doc, protected string $base) {}

    /**
     * YAML frontmatter from the page's metadata, only for the fields it has.
     *
     * Values are JSON strings, which YAML reads as double-quoted scalars, so a
     * colon or quote in a title cannot break the block.
     */
    public function yaml(): string
    {
        $offer = $this->offer();
        $cart = $this->cartOptions();
        $article = $this->article();
        $fields = [
            'title' => $this->meta('og:title') ?: Format::text($this->doc->querySelector('title')?->textContent),
            'description' => $this->meta('description') ?: $this->meta('og:description'),
            'image' => $this->meta('og:image'),
            'images' => $this->metas('gds-llms:image'),
            'url' => $this->doc->querySelector('link[rel="canonical"]')?->getAttribute('href') ?: $this->base,
            'language' => $language = Format::text($this->doc->documentElement?->getAttribute('lang')),
            'translations' => $this->translations($language),
            'breadcrumb' => $this->breadcrumb(),
            'published' => $article['published'] ?: $this->meta('article:published_time'),
            'modified' => $this->meta('article:modified_time'),
            'author' => $article['author'] ?: $this->metas('gds-llms:author'),
            'categories' => $article['categories'] ?: $this->metas('gds-llms:category'),
            'tags' => $article['tags'] ?: $this->metas('gds-llms:tag'),
            'paywalled' => $article['paywalled'] || $this->pagePaywalled(),
            // Open Graph's product tags, else the page's schema.org Offer.
            'price' => $this->meta('product:price:amount') ?: $offer['price'],
            'currency' => $this->meta('product:price:currency') ?: $offer['priceCurrency'],
            'availability' => $this->meta('product:availability') ?: $offer['availability'],
            'sku' => $this->meta('product:retailer_item_id') ?: $offer['sku'],
            'ucp' => $this->meta('gds-llms:ucp'),
            'add_to_cart' => $this->addToCart($cart),
            // A simple product's; each option carries its own.
            'item_id' => array_keys($cart) === [''] ? (string) ($cart['']['item_id'] ?? '') : '',
            'max_quantity' => array_keys($cart) === [''] ? (int) ($cart['']['max_quantity'] ?? 0) : 0,
        ];

        /**
         * The frontmatter's fields, in order; empty ones are left out.
         *
         * @param  array<string, mixed>  $fields
         * @param  HTMLDocument  $doc  the page the fields were read from
         * @param  string  $url  the page's URL
         */
        $fields = (array) apply_filters('gds/llms/frontmatter', $fields, $this->doc, $this->base);

        $lines = [];
        foreach (array_filter($fields) as $name => $value) {
            // Cloudflare's `agent:` block is a nested mapping, as its own
            // markdown and agent-readiness scanner write it.
            if (in_array($name, self::BLOCK_FIELDS, true) && is_array($value)) {
                $lines[] = $name.':';
                foreach (array_filter($value) as $key => $item) {
                    $lines[] = '  '.$key.': '.wp_json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }

                continue;
            }

            $lines[] = $name.': '.wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $lines ? "---\n".implode("\n", $lines)."\n---\n" : '';
    }

    /**
     * Every JSON-LD block on the page, decoded.
     *
     * @return array<mixed>
     */
    public function jsonLd(): array
    {
        $blocks = [];
        foreach ($this->doc->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $data = json_decode(trim($script->textContent), true);
            if ($data !== null) {
                $blocks[] = $data;
            }
        }

        return $blocks;
    }

    /**
     * The trail from the front page to this one, from the page's schema.org
     * BreadcrumbList.
     *
     * @return array<array{name: string, url?: string}>
     */
    protected function breadcrumb(): array
    {
        /**
         * The frontmatter's `breadcrumb`. Return `[]` to leave it out.
         *
         * @param  array<array{name: string, url?: string}>  $crumbs
         * @param  string  $url  the page's URL
         */
        return (array) apply_filters('gds/llms/breadcrumb', JsonLd::breadcrumb($this->jsonLd()), $this->base);
    }

    /**
     * What the page's schema.org Article says of it, as Yoast and most themes
     * describe an article.
     *
     * @return array{published: string, author: string[], categories: string[], tags: string[], paywalled: bool}
     */
    protected function article(): array
    {
        $nodes = JsonLd::nodes($this->jsonLd());

        foreach ($nodes as $node) {
            if (! preg_grep('/(Article|BlogPosting)$/', array_filter((array) ($node['@type'] ?? []), 'is_string'))) {
                continue;
            }

            $keywords = $node['keywords'] ?? [];

            return [
                'published' => is_string($node['datePublished'] ?? null) ? $node['datePublished'] : '',
                'author' => $this->names($node['author'] ?? [], $nodes),
                'categories' => $this->strings($node['articleSection'] ?? []),
                'tags' => $this->strings(is_string($keywords) ? explode(',', $keywords) : $keywords),
                'paywalled' => in_array($node['isAccessibleForFree'] ?? true, [false, 'False', 'false'], true),
            ];
        }

        return ['published' => '', 'author' => [], 'categories' => [], 'tags' => [], 'paywalled' => false];
    }

    /**
     * Whether the page's schema.org WebPage (or ItemPage etc.) says it is not
     * free: a paywall may mark the page rather than the Article, and the
     * WebPage node itself is trimmed from the markdown's JSON-LD.
     */
    protected function pagePaywalled(): bool
    {
        foreach (JsonLd::nodes($this->jsonLd()) as $node) {
            if (preg_grep('/Page$/', array_filter((array) ($node['@type'] ?? []), 'is_string'))
                && in_array($node['isAccessibleForFree'] ?? true, [false, 'False', 'false'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names of an `author`: one or several, each named there or in the
     * node its `@id` points to.
     *
     * @param  array<array<mixed>>  $nodes
     * @return string[]
     */
    protected function names(mixed $author, array $nodes): array
    {
        $names = [];
        foreach (is_array($author) && array_is_list($author) ? $author : [$author] as $person) {
            if (is_array($person) && empty($person['name']) && isset($person['@id'])) {
                foreach ($nodes as $node) {
                    if (($node['@id'] ?? null) === $person['@id'] && ! empty($node['name'])) {
                        $person = $node;
                        break;
                    }
                }
            }

            $names[] = is_array($person) ? ($person['name'] ?? '') : $person;
        }

        return $this->strings($names);
    }

    /**
     * @return string[]
     */
    protected function strings(mixed $values): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $value) => is_string($value) ? Format::text($value) : '',
            (array) $values,
        )));
    }

    /**
     * Each other language's markdown version, keyed by its hreflang, from the
     * page's `<link rel="alternate" hreflang>` tags: Polylang's own in `page`
     * mode, the same printed by the sources in `content` mode. A JSON object
     * is a YAML flow mapping, so it stays one line like the other fields.
     *
     * @return array<string, string>
     */
    protected function translations(string $language): array
    {
        $translations = [];

        foreach ($this->doc->querySelectorAll('link[rel="alternate"][hreflang]') as $link) {
            $hreflang = (string) $link->getAttribute('hreflang');
            $url = Endpoint::url((string) $link->getAttribute('href'));

            if ($hreflang !== 'x-default' && strcasecmp($hreflang, $language) !== 0 && $url !== '') {
                $translations[$hreflang] = $url;
            }
        }

        return $translations;
    }

    /**
     * What puts the product in the cart, from the WooCommerce integration's
     * `gds-llms:add-to-cart` tags: each option keyed by what tells it apart
     * (a variation's attributes; '' for a simple product), with its URL,
     * price, availability and how many can be bought where that is limited.
     *
     * @return array<string, array<string, string|int>>
     */
    protected function cartOptions(): array
    {
        $options = [];
        foreach ($this->doc->querySelectorAll('meta[name="gds-llms:add-to-cart"][content]') as $meta) {
            $options[(string) $meta->getAttribute('data-label')] = array_filter([
                'url' => (string) $meta->getAttribute('content'),
                'item_id' => (string) $meta->getAttribute('data-item-id'),
                'price' => (string) $meta->getAttribute('data-price'),
                'availability' => (string) $meta->getAttribute('data-availability'),
                'max_quantity' => (int) $meta->getAttribute('data-max-quantity'),
            ]);
        }

        return $options;
    }

    /**
     * The one URL of a simple product, whose price and availability are the
     * page's own; else each option as a one-line mapping like the
     * translations.
     *
     * @param  array<string, array<string, string|int>>  $options
     * @return string|array<string, array<string, string|int>>
     */
    protected function addToCart(array $options): string|array
    {
        return array_keys($options) === [''] ? (string) ($options['']['url'] ?? '') : $options;
    }

    /**
     * The content of every `<meta>` named by `name`, in page order.
     *
     * @return string[]
     */
    protected function metas(string $name): array
    {
        $values = [];
        foreach ($this->doc->querySelectorAll('meta[content]') as $meta) {
            if ($meta->getAttribute('name') === $name) {
                $values[] = Format::text($meta->getAttribute('content'));
            }
        }

        return array_values(array_filter($values));
    }

    /**
     * The content of a `<meta>` named by `name` or `property`.
     */
    protected function meta(string $name): string
    {
        foreach ($this->doc->querySelectorAll('meta[content]') as $meta) {
            if ($meta->getAttribute('name') === $name || $meta->getAttribute('property') === $name) {
                return Format::text($meta->getAttribute('content'));
            }
        }

        return '';
    }

    /**
     * Price, currency, availability and SKU of the first schema.org Product on
     * the page, as WooCommerce and Yoast describe a product page.
     *
     * @return array{price: string, priceCurrency: string, availability: string, sku: string}
     */
    protected function offer(): array
    {
        $offer = ['price' => '', 'priceCurrency' => '', 'availability' => '', 'sku' => ''];

        foreach ($this->doc->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $data = json_decode(trim($script->textContent), true);
            $nodes = is_array($data) ? ($data['@graph'] ?? (array_is_list($data) ? $data : [$data])) : [];

            foreach ($nodes as $node) {
                if (! is_array($node) || ! in_array('Product', (array) ($node['@type'] ?? []), true)) {
                    continue;
                }

                $offers = $node['offers'] ?? [];
                $first = array_is_list($offers) ? ($offers[0] ?? []) : $offers;
                // A price range (variable product) lists its bounds instead.
                $price = $first['price'] ?? $first['lowPrice'] ?? $first['priceSpecification'][0]['price'] ?? '';

                return [
                    'price' => is_scalar($price) ? (string) $price : '',
                    'priceCurrency' => (string) ($first['priceCurrency'] ?? $first['priceSpecification'][0]['priceCurrency'] ?? ''),
                    // `https://schema.org/InStock` reads better as `InStock`.
                    'availability' => basename((string) ($first['availability'] ?? '')),
                    'sku' => (string) ($node['sku'] ?? ''),
                ];
            }
        }

        return $offer;
    }
}

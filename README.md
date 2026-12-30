# gds-llms

Serves `/llms.txt`, a markdown version of every page and a site search for language models. A plugin with no settings: activate it and all three are live.

## What it serves

**`/llms.txt`** follows the [llms.txt proposal](https://llmstxt.org/): the site name, a one-line summary, and a short orientation, then the site's own menus as sections. Every menu assigned to a location is listed once, the primary navigation first. Menu items that link to `#` become headings with everything beneath them as links; the primary menu's other top-level links go in the header, other menus' under the menu's name. A webshop's top-level product categories follow, then a link to the sitemap. When WooCommerce's Universal Commerce Protocol (UCP) feature is enabled, the orientation links agents to the store's `/.well-known/ucp` profile and makes clear that the shopper completes checkout on the store. With Polylang or WPML each language has its own file (`/fi/llms.txt`, or per domain) built from that language's menus. The body is cached in a transient and rebuilt when posts, terms, menus or the UCP feature setting change.

**Markdown pages** are served at the page URL followed by `md/` (`/about/` → `/about/md/`, the front page at `/md/`, `/sv/om-oss/md/`, `/blog/page/2/md/`), or `/md` where permalinks have no trailing slash. Extensionless rather than the proposal's `index.html.md`, because edge caches treat any URL with a file extension as a static file: on Kinsta, tested on generogrowth.com, the edge cache skips them whatever the content type, and extensionless markdown is cached like a page. A page whose own slug is `md` is shadowed by its parent's markdown. HTML pages advertise their markdown version with a `<link rel="alternate" type="text/markdown">` tag and a matching `Link` header. Two modes, set with `gds/llms/markdown_mode`:

- **`content`** (default): the post content of a singular page, about two thirds the cost of rendering the page. Anything a template draws itself -- recipe ingredients from post meta -- is missing, except a WooCommerce product's price, stock, SKU, gallery images, add-to-cart links and how many can be bought (in the frontmatter) and its categories and visible attributes (after the content). A listing (blog, category or tag, post type archive, shop) is built from its query: title and introduction, a category's non-empty subcategories (on its first page), result count, each post as a link with its date (for an article), description and a product's price, then the previous and next pages' markdown. WooCommerce's cart, checkout and account pages have none. So is a page that declares a listing through `gds/llms/markdown_listing` -- sage-archive-pages does for the pages it maps to a post type -- unless its content already links the posts it would list (a FacetWP or Query Loop block).

Either way a markdown listing of up to 100 results comes whole. An archive's main query (blog, category, shop), which pages by path (`/page/2/`), otherwise keeps the HTML page size, and does from page 2 on: each HTML page advertises its markdown at that path plus `md/`, so page N is the same results either way. Listings that page by query string -- FacetWP listings, and Query Loop blocks that have a pager -- come in pages of up to 100 (a Query Loop without a pager is a fixed selection and keeps its size).
- **`page`**: the whole page rendered as a visitor sees it, its `<main>` converted. Costs what the page costs, and includes template content and archives.

Either way the markdown is answered after every `template_redirect` hook, so a login wall that redirects there stops it as it stops the page. Conversion follows screen-reader semantics: `aria-hidden` content and `alt=""` images are dropped, accordion questions and tab names kept, forms described by their field labels, iframes, videos and audio turned into links. To omit interactive UI chrome (share buttons, print/copy controls, widgets) from markdown without hiding it from screen readers on HTML pages, add `data-llms-ignore` to any HTML element (use `data-llms-ignore="false"` to keep an element included), declare `"supports": { "llms": false }` in a block's `block.json`, or list third-party block names in `gds/llms/excluded_blocks` (excluded blocks short-circuit `pre_render_block` on markdown requests and skip their render callbacks and queries altogether).

The output follows Cloudflare's [Markdown for Agents](https://developers.cloudflare.com/fundamentals/reference/markdown-for-agents/) layout: YAML frontmatter (`title`, `description`, `image`, `url`, `language`, `translations`, `breadcrumb` (from the page's schema.org BreadcrumbList), `published`, `modified`, for an article `author`, `categories`, `tags` and `paywalled` (from the page's schema.org Article, else WordPress), and for a product `images`, `price`, `currency`, `availability`, `sku`, `add_to_cart`, `max_quantity` -- only those the page has; `translations` maps each other language's hreflang to its markdown URL, from Polylang or WPML), then the content, then the page's JSON-LD in a fenced `json` block, with an `X-Markdown-Tokens` estimate header. `gds/llms/markdown_json_ld` turns that block off or trims it further. In `content` mode the metadata and schema come from Yoast where it is active.

The JSON-LD block keeps the page's own entities (Recipe, Product, Event, Article, …) as they are and drops what every page repeats: `WebSite`, `SearchAction`, `ImageObject` and `WebPage` nodes (one that is also something else, such as an `FAQPage`, stays), the `BreadcrumbList` (now the `breadcrumb` field) and the site's `Organization`, which llms.txt prints once, in a `json` block before its first section. That Organization comes from Yoast's home page schema; without one, pages keep theirs.

**`robots.txt`** states the site's AI usage policy in both emerging vocabularies, in a `User-agent: *` group of its own at the end (crawlers merge it with the site's own `*` group): Cloudflare's [Content Signals](https://blog.cloudflare.com/content-signals-policy/) (`Content-Signal: search=yes, ai-input=yes, ai-train=yes`) and the IETF [aipref](https://datatracker.ietf.org/wg/aipref/about/) draft (`Content-Usage: train-ai=y, ai-use=y, search=y`), with Cloudflare's policy notice, which makes a declined use an express reservation of rights under EU copyright law. No crawler honours either yet, so a declined use also gets a `Disallow: /` group for the crawlers known to do it. Everything is allowed by default, and everything declined on a site that discourages search engines (Settings → Reading). Only WordPress' virtual robots.txt is changed; a physical `robots.txt` in the web root is served as is.

A post or term archive an active SEO plugin (Yoast SEO, Rank Math, The SEO Framework, or a custom `Seo\Provider` via `gds/llms/seo_providers`) sets to noindex is left out of llms.txt (menu links and catalogue terms alike) and its HTML page doesn't advertise markdown; its `md/` URL still answers when asked for, unless `gds/llms/markdown_noindex` returns `false`.

Both responses carry `X-Robots-Tag: noindex`, and the same policy as `Content-Signal` and `Content-Usage` headers. With [sage-cachetags](https://github.com/generoi/sage-cachetags) installed they also carry surrogate keys, so the CDN is purged when the content changes; without it they are cached like any other page.

Content that a block draws with JavaScript (maps, HubSpot forms, API-fed carousels) has no HTML to convert, so it is missing from the markdown.

**Search for agents** follows Cloudflare's [Search for Agents](https://developers.cloudflare.com/ai-search/how-to/search-for-agents/): `GET /.well-known/search?q={query}` answers with matching pages as `text/markdown`, under a `# Search results for: "<query>"` heading and with an `Accept-Query` header, which is how agents and Cloudflare's [agent-readiness scanner](https://isitagentready.com/) tell search results from an ordinary page. Transport and Markdown formatting are separated from retrieval through `Search\Provider`:

- **Providers**: uses **Relevanssi** (`Search\RelevanssiProvider`, registered by `Integrations\Relevanssi`) automatically when Relevanssi is active -- preserving the site's index, stemming, synonyms, ACF/PDF fields and query-matched snippets -- and otherwise falls back to **WordPress** (`Search\WordPressProvider`). Stores that want a product-only search endpoint can opt into `Search\WooCommerceProvider` (which also uses Relevanssi when active and matches exact SKUs on `q`). Sites using **FacetWP** can wire `Search\FacetWPProvider` to expose selected facets with live refinement counts; sites that mix engines per content type can compose them with `Search\RouterProvider`; sites using external engines (AddSearch, Cloudflare AI Search, Typesense, UCP) can register their own `Search\Provider` via `gds/llms/search_provider` or disable the endpoint with `gds/llms/search_enabled`.
- **Filters & browsing**: accepts `type`, `category`, `tag`, `after`, `before`, `sort` (`relevance`, `date`), `page`, `lang` (when Polylang is active), and -- via `Integrations\WooCommerce` on both `WordPressProvider` and `RelevanssiProvider` -- `product_cat`, `product_tag`, `product_brand`, global product attributes (`pa_*`), `sku`, `min_price`, `max_price`, `in_stock`, `on_sale`, `featured`, `min_rating`, plus `price_asc`/`price_desc`/`popularity`/`rating` sorting and WooCommerce's catalog visibility & hide-out-of-stock rules. Filter-only requests without `q` (`/.well-known/search?type=product&max_price=2000`) are supported; requests with neither `q` nor any filter, or with an invalid or contradictory parameter, return `400` with a Markdown parameter reference (including post-type scope and example top-level taxonomy slugs). Custom filters can use `Search\Filter` factories (with optional `postTypes` scoping) or implement `Search\FilterContract` / `Search\QueryFilter`.
- **Results**: 10 per page by default (`gds/llms/search_per_page`), with `X-Markdown-Tokens` header, total count, pagination links, each item's page and markdown links, article date, product price/availability/SKU, and snippet (Relevanssi's matched excerpt, else the post's hand-written excerpt or Yoast/Rank Math meta description -- `the_content` is never rendered). An HTTP `QUERY` request with a plain-text query or JSON body (`{"q": "...", "type": "product"}`) is answered the same. Like the markdown it is answered last on `template_redirect`, so a login wall stops it too.
- **WP-CLI diagnostics**: `wp gds-llms search --info` prints the active provider, filters, sorts, cache state and `agent:instructions`; `wp gds-llms search "query" --filter=type=product,in_stock=true --sort=price_asc` runs a query through the endpoint pipeline directly.
- **Languages**: only at the site's root, and with Polylang it searches every language by default (decided: an agent reads the endpoint off any page and should not have to swap a prefix), unless `lang` names one (`/.well-known/search?q=pumps&lang=fi`); a language the site does not have is a 400. Each result's URL carries its language. `/fi/.well-known/search` is not served.
- **Advertised** in every HTML page's `<head>` as `agent:instructions`, `agent:endpoint`, `agent:method` and `agent:documentation` meta tags, and in the markdown's frontmatter as an `agent:` block with the same entries -- derived from the active provider's capabilities and filters. llms.txt says so in its intro (`search`), with the `lang` parameter where there are several languages.
- **Caching**: `public, max-age=0, s-maxage=300` (`gds/llms/search_cache_control`), with `X-Robots-Tag: noindex`: a CDN caches each URL -- each query -- for five minutes. With sage-cachetags the response carries the listed posts' surrogate keys and one for any change to a searchable post type, so a CDN purging by tag drops it on an edit. Its URL is not stored in sage-cachetags' table, where one row per query would grow without limit, so a cache that only purges by URL, Kinsta's page cache, serves it at most five minutes stale. When a persistent external object cache (Redis/Memcached) is active, anonymous responses are also cached in memory for five minutes (`gds/llms/search_object_cache_ttl`) under a normalized canonical key (case-insensitive query, sorted filters, tracking parameters dropped, shared across `GET` and `QUERY`), invalidated in O(1) via a generation counter when viewable posts change.
- Nothing is logged; the web server's access log records the URL, query included, as it does for the site's own search page.

Web servers that deny dot-paths need `/.well-known/` let through to WordPress; WordPress' own nginx and Apache rules do.

## Filters

| Filter | Default | Use |
|---|---|---|
| `gds/llms_txt/menus` | every location with a menu assigned, `primary_navigation` first | Drop a location that should not be listed, such as an intranet menu. The first entry is treated as the primary navigation. |
| `gds/llms_txt/menu_items` | the menu's `wp_get_nav_menu_items()` | Replace an item a menu plugin renders itself, such as a mega menu panel, with the items it stands for. Gets the menu location. Polylang and WPML language switchers are skipped either way. |
| `gds/llms_txt/taxonomies` | `['product_cat']` | Add a site's own product taxonomy. |
| `gds/llms_txt/document` | the built document | Everything else: `title`, `summary`, `intro` (sentences keyed `language`, `translations`, `markdown`, `search`, `commerce`, `catalogue`, `network`), `links` (header links) and `sections` (`heading`, `lines`). |
| `gds/llms_txt/network` | `false` | On a multisite, return `true` to link the network's other sites ("Related sites: …"), for sister sites a reader should know about. |
| `gds/llms/ai_policy` | `true` for each of `search`, `ai-input`, `ai-train`; `false` when the site discourages search engines | Decline a use: `ai-train` for model training, `ai-input` for AI search and answers to users' questions. |
| `gds/llms/markdown_mode` | `content` | `page` for sites whose templates draw content from post meta, or gate content behind a login form in the template. |
| `gds/llms/markdown_content` | the rendered post content | In `content` mode, add what the template renders outside the content, such as a recipe's ingredients. The WooCommerce integration appends a product's visible attributes here; `remove_filter('gds/llms/markdown_content', [GeneroWP\Llms\Integrations\WooCommerce::class, 'productDetails'])` drops them. |
| `gds/llms/markdown_dom` (action) | -- | The page's main content as a `Dom\Element`, before conversion: remove markup hidden by CSS alone, or turn a custom element into the element it stands for. The Gravity Forms, WooCommerce, genero-cmp and Cookiebot integrations use it. |
| `gds/llms/excluded_blocks` | `[]` | Block names (e.g. `['gds/share']`) skipped before rendering on markdown requests (`pre_render_block` returns `""`), leaving HTML pages untouched. Use for third-party or shared blocks whose `block.json` cannot declare `"supports": { "llms": false }`. |
| `gds/llms/frontmatter` | the page's fields | Add, change or drop frontmatter fields. Gets the page as a `Dom\HTMLDocument` and its URL. |
| `gds/llms/json_ld_dropped_types` | `WebSite`, `SearchAction`, `ImageObject`, `WebPage`, `BreadcrumbList` | The schema.org types left out of a page's JSON-LD. Return `[]` to keep them all. |
| `gds/llms/json_ld_nodes` | one block's nodes, after the trim above | Return the nodes to keep, e.g. drop `Recipe` nodes by `@type` where the markdown already has the recipe. |
| `gds/llms/breadcrumb` | the BreadcrumbList's `name` and `url` per crumb | Change the frontmatter's `breadcrumb`, or return `[]` to leave it out. Gets the page's URL. |
| `gds/llms_txt/organization` | the Organization in Yoast's home page schema | The Organization printed once in llms.txt and left out of pages. Return `[]` to print none and leave the pages' as they are. |
| `gds/llms/markdown_json_ld` | the page's JSON-LD blocks, decoded and trimmed | The JSON-LD appended to the markdown. Return `false` to leave it out (`add_filter('gds/llms/markdown_json_ld', '__return_false')`), or only the blocks or nodes to keep. Gets the page's URL. |
| `gds/llms/markdown_listing` | `null` | In `content` mode, the `WP_Query` arguments of what a page lists beneath its content when its template renders the listing (`['post_type' => 'case']`). Gets the page's `WP_Post`. |
| `gds/llms/markdown_listing_item` | link, article date, product price, description | In a listing this package builds (archives in `content` mode, search results), one post's line as HTML: add its author or a field. Gets the `WP_Post`. |
| `gds/llms/markdown_per_page` | 100, or the listing's own size where larger or unlimited | Results per markdown page of a listing; for an archive, how many it may have to come whole on its first page. Gets the listing's `WP_Query`, or the Query Loop block. Return the size it has on the HTML page to leave it as it is. |
| `gds/llms/markdown_available` | not a 404, feed or embed, nor WooCommerce's cart, checkout or account page; in `content` mode only singular, not password-protected | Return `false` for content a template hides behind a login, in `content` mode. |
| `gds/llms/markdown_noindex` | `true` | Return `false` to serve no markdown at all for a post or term archive set to noindex. Gets the `WP_Post` or `WP_Term`. |
| `gds/llms/cache_control` | `public, max-age=0, s-maxage=3600` | `Cache-Control` for llms.txt and markdown responses that have none yet (a theme's own, or WordPress' no-cache headers, are left alone); never sent to logged-in users or previews. Return `''` to send none. |
| `gds/llms/language_providers` | `PolylangProvider`, `WpmlProvider` | Add a custom `Languages\Provider` (extending `Languages\AbstractProvider`) for another multilingual plugin or reorder the built-in ones. |
| `gds/llms/seo_providers` | `YoastProvider`, `RankMathProvider`, `TheSeoFrameworkProvider` | Add a custom `Seo\Provider` (extending `Seo\AbstractProvider`) for another SEO plugin (SEOPress, All in One SEO, etc.) or reorder the built-in ones. |
| `gds/llms/search_enabled` | `true` | Return `false` to answer no `/.well-known/search` and advertise none. |
| `gds/llms/search_provider` | `RelevanssiProvider` when Relevanssi is active, else `WordPressProvider` | Return a `Search\Provider` (`WooCommerceProvider`, `FacetWPProvider`, or a custom provider for AddSearch, Cloudflare AI Search, etc.). |
| `gds/llms/search_post_types` | public, viewable types not excluded from search (excluding `attachment`) | Restrict or reorder searchable post types (e.g. drop `product` when WooCommerce UCP handles product discovery). |
| `gds/llms/search_filters` | `type`, `category`, `tag`, `after`, `before`, plus Polylang `lang` and WooCommerce filters where active | Add custom `Search\FilterContract` / `Search\QueryFilter` definitions or remove defaults. Gets the `Search\Provider`. |
| `gds/llms/search_sorts` | `relevance`, `date`, plus WooCommerce sorts where active | Add or remove supported `sort` keys. Gets the `Search\Provider`. |
| `gds/llms/search_query_args` | built `WP_Query` args | Adjust `WP_Query` arguments before execution (gets `Search\Request` and `Search\Provider`). |
| `gds/llms/search_woocommerce_attributes` | `[]` | Opt in to global WooCommerce `pa_*` attribute taxonomies as search filters (`['pa_brand' => 'Brand']`). |
| `gds/llms/woocommerce_sells` | `true` when WooCommerce has published Cart and Checkout pages | Return `false` on WooCommerce product catalogues that do not sell online (omits commerce intro, price/availability/add-to-cart/UCP metadata, and shop-only search filters and sorts while keeping catalog taxonomies, SKU and attributes). |
| `gds/llms/search_result` | `Search\Result` built from a `WP_Post` | Enrich a result's snippet, language or display `$meta` badges. Gets the `WP_Post`. |
| `gds/llms/search_result_description` | the post's excerpt, else Yoast/Rank Math meta description | Override or supply a fallback snippet for a post-backed result. Gets the `WP_Post`. |
| `gds/llms/search_post_visible` | not set to noindex by Yoast or Rank Math | Return `false` to exclude a post from search results. Gets the `WP_Post`. |
| `gds/llms/search_facets` | the provider's `Search\Facet[]` | Add refinement facets rendered under `## Refine search` for any provider (not only FacetWP). |
| `gds/llms/search_supports_natural_language` | `$provider->supportsNaturalLanguage()` | Return `true` when semantic / natural-language query handling is layered onto any provider. |
| `gds/llms/search_advertisement` | `instructions`, `endpoint`, `method`, `documentation` | Customize the `agent:*` HTML meta tags and markdown frontmatter block. |
| `gds/llms/search_per_page` | 10 | How many results a search page answers with, at most 100. |
| `gds/llms/search_max_page` | 20 | Maximum `page` number accepted (prevents deep SQL offset scans). |
| `gds/llms/search_facet_limit` | 20 | Maximum refinement choices rendered per facet under `## Refine search`. |
| `gds/llms/search_object_cache_ttl` | 300 | External object-cache (Redis/Memcached) TTL in seconds for anonymous search responses; return `0` to disable. Never writes to `wp_options`. |
| `gds/llms/search_cache_control` | `public, max-age=0, s-maxage=300` | `Cache-Control` for search results, never sent to logged-in users. Short because a cache purging by URL can only let them expire. Return `''` to send none. |

## Actions

| Action | Arguments | Purpose |
|---|---|---|
| `gds/llms/search_handled` | `$result`, `$provider`, `$params` | Fires after `/.well-known/search` handles a request (200 or 400, fresh or object-cached). `$result` includes `status`, `request` (validated `q`, filters, `sort`, `page`), `total`, `result_count` and `cached` for telemetry or logging without coupling into `gds-llms`. |

```php
// What the business does, which nothing on the site states in one sentence.
add_filter('gds/llms_txt/document', function (array $document) {
    $document['intro'] = ['about' => 'Acme makes industrial pumps for the Nordic market.'] + $document['intro'];

    return $document;
});

// Sister magazines on one network, worth pointing a reader at.
add_filter('gds/llms_txt/network', '__return_true');

// Product price and short description, which the theme's template renders.
add_filter('gds/llms/markdown_content', function (string $html, WP_Post $post) {
    if ($post->post_type !== 'product' || ! $product = wc_get_product($post)) {
        return $html;
    }

    return sprintf('<p>Price: %s</p>%s', $product->get_price_html(), wpautop($product->get_short_description())).$html;
}, 10, 2);

// Or render the whole page instead, template content included.
add_filter('gds/llms/markdown_mode', fn () => 'page');

// Or, staying in content mode: intranet pages are gated by their template.
add_filter('gds/llms/markdown_available', fn (bool $available, mixed $object) => $available
    && ! ($object instanceof WP_Post && get_page_template_slug($object) === 'template-intra.php'), 10, 2);

// Exclude third-party or UI-chrome blocks from markdown without touching HTML pages.
add_filter('gds/llms/excluded_blocks', fn (array $blocks) => [...$blocks, 'gds/share']);

// Add a custom brand taxonomy filter to /.well-known/search.
add_filter('gds/llms/search_filters', function (array $filters): array {
    $filters[] = GeneroWP\Llms\Search\Filter::taxonomy('product_brand', 'brand', 'Brand');

    return $filters;
});

// Or use a product-only WooCommerce search provider (with Relevanssi + SKU support).
add_filter('gds/llms/search_provider', fn () => new GeneroWP\Llms\Search\WooCommerceProvider);

// Or back /.well-known/search with FacetWP facets and live refinement counts.
add_filter('gds/llms/search_provider', fn () => GeneroWP\Llms\Search\FacetWPProvider::make(
    facets: ['product_cat', 'brand', 'price'],
    searchFacet: 'search',
    queryArgs: ['post_type' => 'product'],
));

// Or compose providers per post type (e.g. FacetWP for cases, WooCommerce for products).
add_filter('gds/llms/search_provider', fn () => new GeneroWP\Llms\Search\RouterProvider(
    default: new GeneroWP\Llms\Search\RelevanssiProvider,
    byType: [
        'product' => new GeneroWP\Llms\Search\WooCommerceProvider,
        'case' => GeneroWP\Llms\Search\FacetWPProvider::make(facets: ['industry'], queryArgs: ['post_type' => 'case']),
    ],
));
```

## Coexistence

- **Yoast SEO**: its own llms.txt is switched off, since a physical file it writes would shadow the rewrite rule.
- **Rank Math**: where its llms.txt module is enabled, this package's llms.txt stands down entirely.
- **WooCommerce UCP**: UCP checkout handoff sends shoppers to `/checkout/order-pay/<id>/?pay_for_order=true&key=...`, which does not tell the agent about WooCommerce's 10-minute guest email verification gate. Because `order-pay` shows only line items, totals and payment methods (no customer PII) and is already gated by the order key while pending, stores using UCP can skip email verification for `order-pay` while keeping `order-received` protected:

```php
add_filter('woocommerce_order_email_verification_required', function (bool $required, $order, string $context): bool {
    return $context === 'order-pay' ? false : $required;
}, 10, 3);
```

## Translations

Finnish and Swedish ship in `resources/lang/` (text domain `gds-llms`); a site's own `languages/plugins/gds-llms-{locale}.mo` takes precedence. Each language's llms.txt is built in that language's locale, markdown in the page's. Where core already has the string -- `Pages`, `Page not found`, list separators -- core's translation is used. The `Optional` heading and robots.txt stay English: their wording is part of the format.

After changing a string:

```bash
pnpm exec wp-env run cli wp i18n make-pot wp-content/plugins/gds-llms wp-content/plugins/gds-llms/resources/lang/gds-llms.pot --domain=gds-llms --include=src
# update the .po files, then
pnpm exec wp-env run cli wp i18n make-mo wp-content/plugins/gds-llms/resources/lang
pnpm exec wp-env run cli wp i18n make-php wp-content/plugins/gds-llms/resources/lang
```

## Installation

Requires PHP 8.4 (the `Dom\HTMLDocument` parser).

```bash
composer require generoi/gds-llms
wp plugin activate gds-llms
```

Published on [Packagist](https://packagist.org/packages/generoi/gds-llms). Installs into `plugins/` (Composer type `wordpress-plugin`).

**On Kinsta, exclude `txt` from the CDN** (MyKinsta → the site → CDN → exclude file extensions), then purge it (`wp kinsta cache purge --cdn`). Kinsta's CDN treats the extension as a static file and caches it for a year (`max-age=31536000`) whatever the response says, so `llms.txt` would keep serving its first version through edits and deploys. Excluded, it is served from Kinsta's page cache; its edge cache skips URLs with a file extension, so llms.txt (whose name the format fixes) never reaches it. The extensionless markdown pages need no exclusion and are edge-cached through the `Cache-Control` this package sends -- the policy Kinsta itself gives HTML pages, which it does not add to `text/markdown`. Kinsta's own purge on save covers a page's `md/` URL, which sits under the page; `llms.txt` it never purges, so this package purges it from Kinsta's page cache, through the same endpoint, whenever the document is flushed. That is skipped in `local` and `development` environments, where the mu-plugin loads without the endpoint, and when Kinsta's autopurge is off.

**Deactivating** removes the `/llms.txt` rewrite rule and purges the cached document; uninstalling through wp-admin also deletes its option and cached bodies. A Composer removal runs neither, so deactivate before removing the package.

## Development

```bash
composer install
pnpm install
pnpm run env:start  # wp-env, needs Docker
pnpm run test:php   # PHPUnit integration suite
composer lint
composer stan
```

A site can run the same tests against the versions of WordPress and the plugins
that it has installed, see `tests/bootstrap-site.php`.

## Releasing

```bash
gh release create vX.Y.Z --title "vX.Y.Z" --notes "..."
```

Packagist picks up the new tag through its GitHub hook.

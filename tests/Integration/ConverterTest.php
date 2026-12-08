<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Converter;
use WP_UnitTestCase;

class ConverterTest extends WP_UnitTestCase
{
    /**
     * These assert the page's own fields up to the closing `---`; the
     * `agent:` block that follows them is SearchTest's.
     */
    public function set_up(): void
    {
        parent::set_up();

        add_filter('gds/llms/search_enabled', '__return_false');
    }

    protected function page(string $main, string $head = '<title>Page title</title>', string $lang = ''): string
    {
        return (new Converter('https://example.com/page/'))->page(
            "<!doctype html><html lang=\"$lang\"><head>$head</head><body><header><a href=\"/\">Logo</a></header><main>$main</main><footer>Footer text</footer></body></html>"
        );
    }

    /**
     * The converted body, without the frontmatter.
     */
    protected function convert(string $main, string $head = '<title>Page title</title>'): string
    {
        return (string) preg_replace('/\A---\n.*?\n---\n\n?/s', '', $this->page($main, $head));
    }

    /**
     * FacetWP prints an empty placeholder per facet and fills it with
     * JavaScript; a list of them is a list of bullets with nothing to say.
     */
    public function test_empty_list_items_are_dropped(): void
    {
        $markdown = $this->convert('<ul class="filters"><li class="filter"><div class="facetwp-facet facetwp-type-dropdown"></div></li><li class="filter"> </li></ul><ul><li>Pumps</li><li><img src="/a.jpg" alt="Valve"></li><li><select><option>Any</option></select></li></ul>');

        $this->assertDoesNotMatchRegularExpression('/^[-*]\s*$/m', $markdown);
        $this->assertStringContainsString("- Pumps\n- ![Valve](https://example.com/a.jpg)", $markdown);
    }

    /**
     * A post-template card holds blocks, which blank lines keep apart.
     */
    public function test_a_list_with_a_blank_line_in_an_item_separates_all_its_items(): void
    {
        $card = fn (string $n) => "<li>\n  <div>Kicker $n</div>\n  <h3><a href=\"/$n/\">Title $n</a></h3>\n  <p>Excerpt $n.</p>\n</li>";
        $markdown = $this->convert('<h1>News</h1><ul>'.$card('one')."\n".$card('two')."\n<li>Archive</li></ul><p>After</p>");

        $this->assertStringContainsString(implode("\n", [
            '- Kicker one',
            '',
            '    ### [Title one](https://example.com/one/)',
            '',
            '    Excerpt one.',
            '',
            '- Kicker two',
            '',
            '    ### [Title two](https://example.com/two/)',
            '',
            '    Excerpt two.',
            '',
            '- Archive',
            '',
            'After',
        ]), $markdown);
    }

    public function test_a_list_of_one_line_items_stays_tight(): void
    {
        $markdown = $this->convert(
            '<ol><li><p>One</p></li><li><div>Two</div><p>&nbsp;</p></li><li>Three<ul><li>Nested</li><li>Items</li></ul></li><li>Four</li></ol>'
        );

        $this->assertStringContainsString("1. One\n2. Two\n3. Three\n    - Nested\n    - Items\n4. Four", $markdown);
    }

    /**
     * Polylang's hreflang links, as page mode finds them and content mode's
     * sources print them: each other language's markdown URL, not itself, not
     * x-default.
     */
    public function test_frontmatter_links_the_translations_markdown(): void
    {
        $markdown = $this->page(
            '<p>Hei</p>',
            '<title>Meistä</title>'
            .'<link rel="alternate" hreflang="fi" href="https://example.com/fi/meista/">'
            .'<link rel="alternate" hreflang="sv-SE" href="https://example.com/sv/om-oss/">'
            .'<link rel="alternate" hreflang="en-GB" href="https://example.com/about/">'
            .'<link rel="alternate" hreflang="x-default" href="https://example.com/about/">',
            'fi',
        );

        $this->assertStringContainsString(
            'translations: {"sv-SE":"https://example.com/sv/om-oss/md/","en-GB":"https://example.com/about/md/"}',
            $markdown,
        );
    }

    public function test_frontmatter_carries_the_page_metadata(): void
    {
        $markdown = $this->page(
            '<h1>Hello</h1>',
            '<title>Pumps: the guide</title><meta name="description" content="All about &quot;pumps&quot;."><meta property="og:image" content="https://example.com/a.jpg"><link rel="canonical" href="https://example.com/pumps/"><meta property="article:modified_time" content="2026-10-01T10:00:00+00:00">',
            'fi'
        );

        $this->assertStringStartsWith(implode("\n", [
            '---',
            'title: "Pumps: the guide"',
            'description: "All about \"pumps\"."',
            'image: "https://example.com/a.jpg"',
            'url: "https://example.com/pumps/"',
            'language: "fi"',
            'modified: "2026-10-01T10:00:00+00:00"',
            '---',
            '',
            '# Hello',
        ]), $markdown);
    }

    public function test_frontmatter_has_only_the_fields_the_page_has(): void
    {
        $markdown = $this->page('<h1>Hello</h1>');

        $this->assertStringStartsWith("---\ntitle: \"Page title\"\nurl: \"https://example.com/page/\"\n---\n", $markdown);
    }

    public function test_frontmatter_has_product_fields_from_open_graph(): void
    {
        $markdown = $this->page('<h1>Pump</h1>', '<title>Pump</title><meta property="product:price:amount" content="129.00"><meta property="product:price:currency" content="EUR"><meta property="product:availability" content="in stock"><meta property="product:retailer_item_id" content="P-1">');

        $this->assertStringContainsString("price: \"129.00\"\ncurrency: \"EUR\"\navailability: \"in stock\"\nsku: \"P-1\"\n---", $markdown);
    }

    public function test_frontmatter_has_the_add_to_cart_links(): void
    {
        $simple = $this->page('<h1>Pump</h1>', '<title>Pump</title><meta name="gds-llms:add-to-cart" content="https://example.com/pump/?add-to-cart=1" data-label="">');
        $variable = $this->page('<h1>Ring</h1>', '<title>Ring</title><meta name="gds-llms:add-to-cart" content="https://example.com/ring/?add-to-cart=2" data-label="Size: 52" data-price="100.00" data-availability="in stock"><meta name="gds-llms:add-to-cart" content="https://example.com/ring/?add-to-cart=3" data-label="Size: 54" data-price="120.00" data-availability="available for order">');

        $this->assertStringContainsString("add_to_cart: \"https://example.com/pump/?add-to-cart=1\"\n", $simple);
        $this->assertStringContainsString('add_to_cart: {"Size: 52":{"url":"https://example.com/ring/?add-to-cart=2","price":"100.00","availability":"in stock"},"Size: 54":{"url":"https://example.com/ring/?add-to-cart=3","price":"120.00","availability":"available for order"}}'."\n", $variable);
        $this->assertStringNotContainsString('max_quantity', $simple.$variable);
    }

    /**
     * A one-off item says it can be bought once; a variation carries its own limit.
     */
    public function test_frontmatter_has_the_purchase_limit(): void
    {
        $simple = $this->page('<h1>Ring</h1>', '<title>Ring</title><meta name="gds-llms:add-to-cart" content="https://example.com/ring/?add-to-cart=1" data-label="" data-max-quantity="1">');
        $variable = $this->page('<h1>Ring</h1>', '<title>Ring</title><meta name="gds-llms:add-to-cart" content="https://example.com/ring/?add-to-cart=2" data-label="Size: 52" data-max-quantity="3"><meta name="gds-llms:add-to-cart" content="https://example.com/ring/?add-to-cart=3" data-label="Size: 54" data-max-quantity="">');

        $this->assertStringContainsString("add_to_cart: \"https://example.com/ring/?add-to-cart=1\"\nmax_quantity: 1\n", $simple);
        $this->assertStringContainsString('add_to_cart: {"Size: 52":{"url":"https://example.com/ring/?add-to-cart=2","max_quantity":3},"Size: 54":{"url":"https://example.com/ring/?add-to-cart=3"}}'."\n", $variable);
    }

    /**
     * When WooCommerce UCP is enabled, product frontmatter advertises the UCP
     * discovery profile and each buyable option's numeric `item_id`.
     */
    public function test_frontmatter_exposes_ucp_profile_and_item_ids(): void
    {
        $ucpTag = '<meta name="gds-llms:ucp" content="https://example.com/.well-known/ucp">';
        $simple = $this->page('<h1>Pump</h1>', '<title>Pump</title>'.$ucpTag.'<meta name="gds-llms:add-to-cart" content="https://example.com/pump/?add-to-cart=42" data-label="" data-item-id="42">');
        $variable = $this->page('<h1>Ring</h1>', '<title>Ring</title>'.$ucpTag.'<meta name="gds-llms:add-to-cart" content="https://example.com/ring/?add-to-cart=101" data-label="Size: 52" data-item-id="101" data-price="100.00">');

        $this->assertStringContainsString("ucp: \"https://example.com/.well-known/ucp\"\nadd_to_cart: \"https://example.com/pump/?add-to-cart=42\"\nitem_id: \"42\"\n", $simple);
        $this->assertStringContainsString("ucp: \"https://example.com/.well-known/ucp\"\n".'add_to_cart: {"Size: 52":{"url":"https://example.com/ring/?add-to-cart=101","item_id":"101","price":"100.00"}}'."\n", $variable);
        $this->assertStringNotContainsString("\nitem_id:", $variable);
    }

    public function test_frontmatter_lists_the_gallery_images(): void
    {
        $markdown = $this->page('<h1>Ring</h1>', '<title>Ring</title><meta property="og:image" content="https://example.com/a.jpg"><meta name="gds-llms:image" content="https://example.com/b.jpg"><meta name="gds-llms:image" content="https://example.com/c.jpg">');

        $this->assertStringContainsString("image: \"https://example.com/a.jpg\"\nimages: [\"https://example.com/b.jpg\",\"https://example.com/c.jpg\"]\n", $markdown);
    }

    /**
     * WooCommerce's own structured data, as Yoast merges it into one graph.
     */
    public function test_frontmatter_falls_back_to_the_schema_org_offer(): void
    {
        $graph = wp_json_encode(['@context' => 'https://schema.org', '@graph' => [
            ['@type' => 'WebPage', 'name' => 'Pump'],
            ['@type' => 'Product', 'sku' => 'P-1', 'offers' => [[
                '@type' => 'Offer', 'price' => '129.00', 'priceCurrency' => 'EUR', 'availability' => 'https://schema.org/InStock',
            ]]],
        ]]);
        $markdown = $this->page('<h1>Pump</h1>', '<title>Pump</title><script type="application/ld+json">'.$graph.'</script>');

        $this->assertStringContainsString("price: \"129.00\"\ncurrency: \"EUR\"\navailability: \"InStock\"\nsku: \"P-1\"\n---", $markdown);
    }

    public function test_a_product_without_a_price_has_no_price_fields(): void
    {
        $graph = wp_json_encode(['@type' => 'Product', 'name' => 'Window', 'offers' => []]);
        $markdown = $this->page('<h1>Window</h1>', '<title>Window</title><script type="application/ld+json">'.$graph.'</script>');

        $this->assertStringNotContainsString('price:', $markdown);
    }

    public function test_json_ld_is_appended_in_a_fenced_block_unless_turned_off(): void
    {
        $body = '<p>Body</p><script type="application/ld+json">{"@type": "Event", "name": "Fair"}</script>';
        $head = '<title>T</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"Organization"}</script><script type="application/ld+json">not json</script>';

        $this->assertStringEndsWith("Body\n\n```json\n{\"@context\":\"https://schema.org\",\"@type\":\"Organization\"}\n{\"@type\":\"Event\",\"name\":\"Fair\"}\n```\n", $this->page($body, $head));

        add_filter('gds/llms/markdown_json_ld', '__return_false');

        $this->assertStringEndsWith("Body\n", $this->page($body, $head));
    }

    public function test_only_the_main_content_is_converted(): void
    {
        $markdown = $this->convert('<h1>Hello</h1><p>Some <strong>bold</strong> text and a <a href="https://example.com/x">link</a>.</p><ul><li>One</li></ul>');

        $this->assertStringStartsWith("# Hello\n\n", $markdown);
        $this->assertStringContainsString('**bold**', $markdown);
        $this->assertStringContainsString('[link](https://example.com/x)', $markdown);
        $this->assertStringContainsString('- One', $markdown);
        $this->assertStringNotContainsString('Logo', $markdown);
        $this->assertStringNotContainsString('Footer text', $markdown);
    }

    public function test_the_document_title_stands_in_for_a_missing_h1(): void
    {
        $this->assertStringStartsWith("# Page title\n\n## Section", $this->convert('<h2>Section</h2>'));
    }

    public function test_role_main_and_then_the_body_are_fallbacks(): void
    {
        $converter = new Converter('https://example.com/');

        $roleMain = $converter->page('<body><div role="main"><p>Inside</p></div><p>Outside</p></body>');
        $this->assertStringContainsString('Inside', $roleMain);
        $this->assertStringNotContainsString('Outside', $roleMain);
        $this->assertStringContainsString('Outside', $converter->page('<body><p>Outside</p></body>'));
    }

    /**
     * The converter throws on a fragment that is only a comment, and leaks its
     * XML prologue for one that is only a script.
     */
    public function test_content_without_text_converts_to_nothing(): void
    {
        $this->assertSame("# Page title\n", $this->convert('<!-- just a comment -->'));
        $this->assertSame("# Page title\n", $this->convert('<script>var x;</script>'));
    }

    public function test_navigation_scripts_and_hidden_decoration_are_dropped(): void
    {
        $markdown = $this->convert('<nav aria-label="Breadcrumb"><a href="/">Home</a></nav><p>Body<span aria-hidden="true">→</span></p><script>alert(1)</script>');

        $this->assertStringContainsString('Body', $markdown);
        $this->assertStringNotContainsString('Home', $markdown);
        $this->assertStringNotContainsString('→', $markdown);
        $this->assertStringNotContainsString('alert', $markdown);
    }

    /**
     * A selector list returns an element once per part it matches; `svg` and
     * `[aria-hidden]` both match WordPress's social-link icons.
     */
    public function test_an_element_matching_two_parts_of_a_selector_list_is_removed_once(): void
    {
        $markdown = $this->convert('<p>Body</p><ul><li><a href="https://example.org/"><svg aria-hidden="true"><path d="M0 0"/></svg>Follow</a></li></ul>');

        $this->assertStringContainsString('Body', $markdown);
        $this->assertStringContainsString('Follow', $markdown);
        $this->assertStringNotContainsString('<svg', $markdown);
    }

    public function test_a_table_nested_in_a_cell_keeps_each_line_break_once(): void
    {
        $markdown = $this->convert('<table><tr><td><table><tr><th>A<br>B<br></th><th><p>1</p><p>2</p></th></tr></table></td></tr></table>');

        $this->assertStringContainsString('<br>', $markdown);
        $this->assertStringNotContainsString('<br><br>', $markdown);
    }

    /**
     * core/accordion: the question is the toggle button inside the heading.
     */
    public function test_accordion_questions_are_kept(): void
    {
        $markdown = $this->convert(
            '<h3><button aria-expanded="false" aria-controls="p1">What is it?<span aria-hidden="true">+</span></button></h3>'
            .'<div id="p1" role="region" hidden><p>The answer.</p></div>'
            .'<div><button aria-expanded="false" aria-controls="p2">Not in a heading?</button><div id="p2"><p>Second answer.</p></div></div>'
        );

        $this->assertStringContainsString("### What is it?\n\nThe answer.", $markdown);
        $this->assertStringContainsString("**Not in a heading?**\n\nSecond answer.", $markdown);
    }

    public function test_buttons_that_disclose_nothing_are_dropped(): void
    {
        $markdown = $this->convert('<p>Body</p><button>Previous slide</button><button aria-controls="qr">Share</button><div id="qr"><canvas></canvas></div>');

        $this->assertStringNotContainsString('Previous slide', $markdown);
        $this->assertStringNotContainsString('Share', $markdown);
    }

    public function test_tab_panels_are_named_after_their_tabs(): void
    {
        $markdown = $this->convert(
            '<div role="tablist"><button role="tab" id="t1" aria-controls="a">Model A</button><button role="tab" id="t2" aria-controls="b">Model B</button></div>'
            .'<div role="tabpanel" id="a" aria-labelledby="t1"><p>U-value 1.0</p></div>'
            .'<div role="tabpanel" id="b" aria-labelledby="t2" hidden><p>U-value 0.8</p></div>'
        );

        $this->assertStringContainsString("**Model A**\n\nU-value 1.0", $markdown);
        $this->assertStringContainsString("**Model B**\n\nU-value 0.8", $markdown);
        $this->assertSame(1, substr_count($markdown, 'Model A'));
    }

    public function test_forms_are_described_by_their_fields(): void
    {
        $markdown = $this->convert(
            '<form aria-label="Contact us"><label for="n">Name (Required)</label><input id="n">'
            .'<fieldset><legend>Topic</legend><label><input type="radio">Sales</label></fieldset>'
            .'<div class="gform_validation_container"><label>Comments</label><input></div>'
            .'<div class="gfield gfield_visibility_hidden"><label>Website</label><input></div>'
            .'<button type="submit">Send</button></form>'
        );

        $this->assertStringContainsString('**Form: Contact us** (fill it in on [the web page](https://example.com/page/)). Fields:', $markdown);
        $this->assertStringContainsString("- Name (Required)\n- Topic\n- Sales", $markdown);
        $this->assertStringNotContainsString('Comments', $markdown);
        $this->assertStringNotContainsString('Website', $markdown);
        $this->assertStringNotContainsString('Send', $markdown);
    }

    /**
     * A calculator built of buttons and inputs outside a <form>, named as one
     * for screen readers, reads as a form rather than as loose labels.
     */
    public function test_a_role_form_widget_is_described_like_a_form(): void
    {
        $markdown = $this->convert(
            '<div role="form" aria-label="Sensor calculator"><label for="s">Sensor</label><button id="s"></button>'
            .'<div aria-hidden="true">▼</div><label for="v">Input</label><input id="v"><div id="out">--</div></div><p>After</p>'
        );

        $this->assertStringContainsString("**Form: Sensor calculator** (fill it in on [the web page](https://example.com/page/)). Fields:\n\n- Sensor\n- Input", $markdown);
        $this->assertStringNotContainsString('--', $markdown);
        $this->assertStringContainsString('After', $markdown);
    }

    /**
     * WooCommerce's product grid: the card link wraps the image and title in
     * <div>s, and the price is a <div> after it.
     */
    public function test_a_card_link_stays_one_link_and_its_price_apart(): void
    {
        $markdown = $this->convert(
            '<ul><li><a href="/product/ring/"> <div><img src="/ring.jpg" alt="Gold ring"></div> <div>Ring</div> </a> <div class="price">120 €</div></li></ul>'
        );

        $this->assertStringContainsString("- [![Gold ring](https://example.com/ring.jpg) Ring](https://example.com/product/ring/)\n\n    120 €", $markdown);
    }

    public function test_divs_of_text_stay_apart_except_in_table_cells(): void
    {
        $markdown = $this->convert('<div><div>Opening hours</div><div>Mon 10–17</div></div><table><tr><th>Day</th></tr><tr><td><div>Mon</div></td></tr></table>');

        $this->assertStringContainsString("Opening hours\n\nMon 10–17", $markdown);
        $this->assertStringContainsString('| Mon |', $markdown);
    }

    public function test_bold_inside_bold_is_one_bold(): void
    {
        $this->assertStringContainsString('**What is 925 silver?**', $this->convert('<p><strong class="schema-faq-question">What is <strong>925</strong> silver?</strong></p>'));
    }

    public function test_add_to_cart_links_are_dropped(): void
    {
        $markdown = $this->convert(
            '<li><a href="/product/ring/">Ring</a> 120 €'
            .'<a href="/shop/?add-to-cart=12" rel="nofollow" class="wp-block-button__link add_to_cart_button ajax_add_to_cart">Add to cart</a></li>'
        );

        $this->assertStringContainsString('[Ring](https://example.com/product/ring/)', $markdown);
        $this->assertStringNotContainsString('add-to-cart', $markdown);
        $this->assertStringNotContainsString('Add to cart', $markdown);
    }

    public function test_search_forms_are_dropped(): void
    {
        $this->assertStringNotContainsString('Form', $this->convert('<p>Body</p><form role="search"><label>Search</label><input></form>'));
    }

    public function test_iframes_become_links(): void
    {
        $markdown = $this->convert('<iframe title="Office location" src="https://maps.example.com/embed?q=1"></iframe><iframe src="/app/uploads/model/"></iframe><iframe></iframe>');

        $this->assertStringContainsString('[Embedded: Office location](https://maps.example.com/embed?q=1)', $markdown);
        $this->assertStringContainsString('[Embedded content](https://example.com/app/uploads/model/)', $markdown);
    }

    public function test_wordpress_post_embed_iframe_is_dropped_when_fallback_blockquote_precedes_it(): void
    {
        $markdown = $this->convert(
            '<blockquote class="wp-embedded-content" data-secret="Lxz8nhxXka"><a href="https://example.com/recycling-points/">Recycling points</a></blockquote>'."\n"
            .'<iframe class="wp-embedded-content" sandbox="allow-scripts" src="https://example.com/recycling-points/embed/#?secret=Lxz8nhxXka" title="“Recycling points” — Example"></iframe>'
            .'<blockquote class="wp-embedded-content" data-secret="Abc123"><p><a href="https://example.com/news/">News</a></p></blockquote>'
            .'<p><iframe class="wp-embedded-content" sandbox="allow-scripts" src="https://example.com/news/embed/#?secret=Abc123" title="“News” — Example"></iframe></p>'
        );

        $this->assertStringContainsString('> [Recycling points](https://example.com/recycling-points/)', $markdown);
        $this->assertStringNotContainsString('/recycling-points/embed/', $markdown);
        $this->assertStringContainsString('> [News](https://example.com/news/)', $markdown);
        $this->assertStringNotContainsString('/news/embed/', $markdown);

        $standalone = $this->convert(
            '<iframe class="wp-embedded-content" sandbox="allow-scripts" src="https://example.com/standalone/embed/#?secret=Solo" title="“Standalone” — Example"></iframe>'
        );
        $this->assertStringContainsString('[Embedded: “Standalone” — Example](https://example.com/standalone/embed/#?secret=Solo)', $standalone);
    }

    public function test_iframes_held_back_for_consent_become_links(): void
    {
        $markdown = $this->convert('<gds-cmp-embed as="iframe" consent="marketing" title="Company video" src="https://www.youtube.com/embed/abc"></gds-cmp-embed>');

        $this->assertStringContainsString('[Embedded: Company video](https://www.youtube.com/embed/abc)', $markdown);
    }

    public function test_cookiebot_optout_notices_are_dropped_and_blocked_iframes_become_links(): void
    {
        $markdown = $this->convert(
            '<iframe src="https://www.youtube.com/embed/7aPVLzxxNls" title="Video"></iframe>'
            .'<div class="cookieconsent-optout"><p>Accept cookies to view.</p></div>'
            .'<div class="cookieconsent-optout-marketing">Please <a href="javascript:Cookiebot.renew()">accept marketing-cookies</a> to watch this video.</div>'
            .'<div class="cookieconsent-optout-preferences"><p>Accept preferences cookies.</p></div>'
            .'<div class="cookieconsent-optout-statistics"><p>Accept statistics cookies.</p></div>'
            .'<iframe data-cookieblock-src="https://www.youtube.com/embed/blocked123" data-cookieconsent="marketing" title="Blocked video"></iframe>'
            .'<iframe src="about:blank" data-cookieblock-src="https://maps.example.com/embed" title="Map"></iframe>'
            .'<div class="cookieconsent-optin-marketing"><p>Visible content</p></div>'
        );

        $this->assertStringContainsString('[Embedded: Video](https://www.youtube.com/embed/7aPVLzxxNls)', $markdown);
        $this->assertStringContainsString('[Embedded: Blocked video](https://www.youtube.com/embed/blocked123)', $markdown);
        $this->assertStringContainsString('[Embedded: Map](https://maps.example.com/embed)', $markdown);
        $this->assertStringContainsString('Visible content', $markdown);
        $this->assertStringNotContainsString('Accept cookies to view', $markdown);
        $this->assertStringNotContainsString('accept marketing-cookies', $markdown);
        $this->assertStringNotContainsString('Accept preferences cookies', $markdown);
        $this->assertStringNotContainsString('Accept statistics cookies', $markdown);
    }

    public function test_videos_become_links(): void
    {
        $markdown = $this->convert(
            '<figure class="wp-block-video"><video controls poster="https://example.com/app/uploads/intro.png" src="https://example.com/app/uploads/intro.mp4"></video></figure>'
            .'<figure class="wp-block-video"><video loading="lazy" controls data-src="/app/uploads/later.mp4"></video><figcaption>Interview</figcaption></figure>'
            .'<video aria-label="Product demo" src="/app/uploads/demo.mp4"></video>'
            .'<video title="Office tour"><source src="/app/uploads/tour.mp4" type="video/mp4"><source src="/app/uploads/tour.webm" type="video/webm"></video>'
            .'<h2 id="v-heading">Keynote</h2><video aria-labelledby="v-heading"><source data-src="/app/uploads/keynote%202026.mp4"></video>'
            .'<video src="https://example.com/app/uploads/my%20clip.mp4?v=2#t=10"></video>'
            .'<video src="https://example.com/stream/?id=1"></video>'
            .'<video controls><p>Fallback text</p></video>'
            .'<video src="blob:https://example.com/abc"></video>'
            .'<video src="javascript:alert(1)"></video>'
            .'<video aria-hidden="true" autoplay muted loop src="/app/uploads/bg.mp4"></video>'
            .'<div class="wp-block-cover"><video class="wp-block-cover__video-background" autoplay="" muted="" loop="" playsinline="" src="/app/uploads/cover-bg.mp4"></video><div class="wp-block-cover__inner-container"><p>Hero</p></div></div>'
            .'<video autoplay muted aria-label="Assembly animation" src="/app/uploads/assembly.mp4"></video>'
            .'<video autoplay muted controls src="/app/uploads/promo.mp4"></video>'
        );

        $this->assertStringContainsString('[Video: intro.mp4](https://example.com/app/uploads/intro.mp4)', $markdown);
        $this->assertStringContainsString("[Video: later.mp4](https://example.com/app/uploads/later.mp4)\n\n*Interview*", $markdown);
        $this->assertStringContainsString('[Video: Product demo](https://example.com/app/uploads/demo.mp4)', $markdown);
        $this->assertStringContainsString('[Video: Office tour](https://example.com/app/uploads/tour.mp4)', $markdown);
        $this->assertStringContainsString('[Video: Keynote](https://example.com/app/uploads/keynote%202026.mp4)', $markdown);
        $this->assertStringContainsString('[Video: my clip.mp4](https://example.com/app/uploads/my%20clip.mp4?v=2#t=10)', $markdown);
        $this->assertStringContainsString('[Video](https://example.com/stream/?id=1)', $markdown);
        $this->assertStringContainsString('[Video: Assembly animation](https://example.com/app/uploads/assembly.mp4)', $markdown);
        $this->assertStringContainsString('[Video: promo.mp4](https://example.com/app/uploads/promo.mp4)', $markdown);
        $this->assertStringContainsString('Hero', $markdown);
        $this->assertStringNotContainsString('tour.webm', $markdown);
        $this->assertStringNotContainsString('Fallback text', $markdown);
        $this->assertStringNotContainsString('blob:', $markdown);
        $this->assertStringNotContainsString('javascript:', $markdown);
        $this->assertStringNotContainsString('bg.mp4', $markdown);
        $this->assertStringNotContainsString('cover-bg.mp4', $markdown);
    }

    public function test_audio_becomes_links(): void
    {
        $markdown = $this->convert(
            '<figure class="wp-block-audio"><audio controls src="https://example.com/app/uploads/episode.mp3"></audio><figcaption>Episode 1</figcaption></figure>'
            .'<audio controls><source src="/app/uploads/podcast.mp3" type="audio/mpeg"><source src="/app/uploads/podcast.ogg" type="audio/ogg"></audio>'
            .'<audio aria-label="Pronunciation" data-src="/app/uploads/word.mp3"></audio>'
            .'<audio title="Interview clip"><source data-src="/app/uploads/clip%201.mp3"></audio>'
            .'<h2 id="a-heading">Podcast</h2><audio aria-labelledby="a-heading" src="/app/uploads/ep.mp3"></audio>'
            .'<audio src="https://example.com/stream/?id=1"></audio>'
            .'<audio controls><p>Fallback audio text</p></audio>'
            .'<audio src="blob:https://example.com/abc"></audio>'
            .'<audio aria-hidden="true" src="/app/uploads/ambient.mp3"></audio>'
        );

        $this->assertStringContainsString("[Audio: episode.mp3](https://example.com/app/uploads/episode.mp3)\n\n*Episode 1*", $markdown);
        $this->assertStringContainsString('[Audio: podcast.mp3](https://example.com/app/uploads/podcast.mp3)', $markdown);
        $this->assertStringContainsString('[Audio: Pronunciation](https://example.com/app/uploads/word.mp3)', $markdown);
        $this->assertStringContainsString('[Audio: Interview clip](https://example.com/app/uploads/clip%201.mp3)', $markdown);
        $this->assertStringContainsString('[Audio: Podcast](https://example.com/app/uploads/ep.mp3)', $markdown);
        $this->assertStringContainsString('[Audio](https://example.com/stream/?id=1)', $markdown);
        $this->assertStringNotContainsString('podcast.ogg', $markdown);
        $this->assertStringNotContainsString('Fallback audio text', $markdown);
        $this->assertStringNotContainsString('blob:', $markdown);
        $this->assertStringNotContainsString('ambient.mp3', $markdown);
    }

    public function test_decorative_and_unnamed_images_are_dropped(): void
    {
        $markdown = $this->convert(
            '<img src="/a.jpg" alt=""><img src="/b.jpg"><img src="/c.jpg" alt="Pump">'
            .'<img src="data:image/gif;base64,R0lGOD" data-src="/d.jpg" alt="Lazy">'
        );

        $this->assertStringContainsString('![Pump](https://example.com/c.jpg)', $markdown);
        $this->assertStringContainsString('![Lazy](https://example.com/d.jpg)', $markdown);
        $this->assertStringNotContainsString('a.jpg', $markdown);
        $this->assertStringNotContainsString('b.jpg', $markdown);
    }

    public function test_links_are_made_absolute_and_dead_ones_dropped(): void
    {
        $markdown = $this->convert(
            '<p><a href="/contact/">Contact</a> <a href="#comments">Comments</a> <a href="/empty/"></a> <a href="/labelled/" aria-label="Read the story"></a></p>'
        );

        $this->assertStringContainsString('[Contact](https://example.com/contact/)', $markdown);
        $this->assertStringContainsString('Comments', $markdown);
        $this->assertStringNotContainsString('#comments', $markdown);
        $this->assertStringNotContainsString('/empty/', $markdown);
        $this->assertStringContainsString('[Read the story](https://example.com/labelled/)', $markdown);
    }

    public function test_template_whitespace_inside_a_link_is_moved_outside_it(): void
    {
        $markdown = $this->convert("<p>Brochure<a href=\"/brochure.pdf\">\n   Download\n </a>today</p>");

        $this->assertStringContainsString('Brochure [Download](https://example.com/brochure.pdf) today', $markdown);
        $this->assertStringContainsString("\n### [Ring](https://example.com/ring/)\n", $this->convert("<h3>\n  <a href=\"/ring/\"> Ring </a>\n</h3>"));
    }

    public function test_edge_line_breaks_inside_a_link_are_kept_outside_it(): void
    {
        $markdown = $this->convert(
            '<p><a href="tel:040 123 4567">040 123 4567<br></a><a href="mailto:user@example.com">user@example.com</a></p>'
            .'<p><a href="mailto:user@example.com">user@example.com<br></a><a href="tel:040 123 4567">040 123 4567</a></p>'
            .'<p>Phone:<a href="tel:040 123 4567"><br>040 123 4567</a></p>'
            .'<p><a href="/a/"><span>Line 1<br></span></a><a href="/b/">Line 2</a></p>'
            .'<p><a href="/c/">First<br>Second</a></p>'
            .'<table><tr><th>Contact</th><th>Single</th></tr><tr><td><a href="tel:040 123 4567">040 123 4567<br></a><a href="mailto:user@example.com">user@example.com</a></td><td><a href="tel:040 123 4567">040 123 4567<br></a></td></tr></table>'
        );

        $this->assertStringContainsString("[040 123 4567](tel:040%20123%204567)\n<user@example.com>", $markdown);
        $this->assertStringContainsString("<user@example.com>\n[040 123 4567](tel:040%20123%204567)", $markdown);
        $this->assertStringContainsString("Phone:\n[040 123 4567](tel:040%20123%204567)", $markdown);
        $this->assertStringContainsString("[Line 1](https://example.com/a/)\n[Line 2](https://example.com/b/)", $markdown);
        $this->assertStringContainsString('[First Second](https://example.com/c/)', $markdown);
        $this->assertStringContainsString('| [040 123 4567](tel:040%20123%204567)<br><user@example.com> | [040 123 4567](tel:040%20123%204567) |', $markdown);
    }

    public function test_template_indentation_does_not_indent_lines(): void
    {
        $markdown = $this->convert(
            "<div>\n  <div class=\"price\">\n    <span>4450,00&nbsp;€</span>\n  </div>\n  <div>\n    <a href=\"/tank/\">\n      Katso tuote\n    </a>\n  </div>\n</div>"
            ."<p>\n  First line<br>\n  Second line</p>"
            .'<ul><li>Watches<ul><li>Cartier</li></ul></li></ul>'
            ."<pre>  indented\n    code</pre>"
        );

        $this->assertStringContainsString("\n4450,00\u{00A0}€\n\n[Katso tuote](https://example.com/tank/)\n", $markdown);
        $this->assertStringContainsString("\nFirst line\nSecond line\n", $markdown);
        $this->assertStringContainsString("- Watches\n    - Cartier", $markdown);
        $this->assertStringContainsString("  indented\n    code", $markdown);
    }

    public function test_a_heading_inside_a_link_links_the_heading_text(): void
    {
        $markdown = $this->convert('<a href="https://youtube.com/watch?v=1"><h2>Calibration day</h2></a>');

        $this->assertStringContainsString('## [Calibration day](https://youtube.com/watch?v=1)', $markdown);
    }

    public function test_a_line_break_in_a_heading_is_a_space(): void
    {
        $markdown = $this->convert(
            '<h2 class="wp-block-heading">Order our <br>monthly letter</h2>'
            ."<h3><a href=\"/x/\">Spring<br>\n  <span>offers<br></span></a></h3>"
            .'<h4><button aria-controls="panel">Opening<br>hours</button></h4><div id="panel">Daily</div>'
            .'<p>First<br>Second</p>'
        );

        $this->assertStringContainsString("## Order our monthly letter\n", $markdown);
        $this->assertStringContainsString("### [Spring offers](https://example.com/x/)\n", $markdown);
        $this->assertStringContainsString("#### Opening hours\n", $markdown);
        $this->assertStringContainsString("First\nSecond", $markdown);
    }

    public function test_aria_headings_become_markdown_headings(): void
    {
        $markdown = $this->convert(
            '<div role="heading" aria-level="3">Grilled pork fillet</div>'
            .'<custom-heading size="l" role="heading" aria-level="3">Promo title</custom-heading>'
            .'<div role="heading">Default level</div>'
            .'<div role="heading" aria-level="large">Invalid level</div>'
            .'<div role="heading" aria-level="0">Zero level</div>'
            .'<div role="heading" aria-level="-2">Negative level</div>'
            .'<div role="heading" aria-level="7">Clamped high</div>'
            .'<h4 role="heading">Native h4</h4>'
            .'<h4 role="heading" aria-level="0">Native invalid level</h4>'
            .'<h4 role="heading" aria-level="2">Overridden</h4>'
            .'<div role="heading" aria-level="2"><span role="heading" aria-level="4">Nested heading</span></div>'
            .'<a href="/recipe/x/"><div role="heading" aria-level="3">Linked dish</div></a>'
            .'<div role="heading" aria-level="3">Line<br>break</div>'
            .'<div id="vid-title" role="heading" aria-level="2">Keynote</div>'
            .'<video aria-labelledby="vid-title" src="/app/uploads/keynote.mp4"></video>'
        );

        $this->assertStringContainsString("### Grilled pork fillet\n", $markdown);
        $this->assertStringContainsString("### Promo title\n", $markdown);
        $this->assertStringContainsString("## Default level\n", $markdown);
        $this->assertStringContainsString("## Invalid level\n", $markdown);
        $this->assertStringContainsString("## Zero level\n", $markdown);
        $this->assertStringContainsString("## Negative level\n", $markdown);
        $this->assertStringContainsString("###### Clamped high\n", $markdown);
        $this->assertStringContainsString("#### Native h4\n", $markdown);
        $this->assertStringContainsString("#### Native invalid level\n", $markdown);
        $this->assertStringContainsString("## Overridden\n", $markdown);
        $this->assertStringContainsString("## Nested heading\n", $markdown);
        $this->assertStringContainsString("### [Linked dish](https://example.com/recipe/x/)\n", $markdown);
        $this->assertStringContainsString("### Line break\n", $markdown);
        $this->assertStringContainsString("## Keynote\n", $markdown);
        $this->assertStringContainsString('[Video: Keynote](https://example.com/app/uploads/keynote.mp4)', $markdown);

        $pageWithAriaH1 = $this->convert('<p>News</p><div role="heading" aria-level="1">Page title</div>');
        $this->assertSame("News\n\n# Page title\n", $pageWithAriaH1);
    }

    public function test_tables_are_converted(): void
    {
        $markdown = $this->convert('<table><thead><tr><th>Size</th><th>Price</th></tr></thead><tbody><tr><td>S</td><td>10</td></tr></tbody></table>');

        $this->assertStringContainsString('| Size | Price |', $markdown);
        $this->assertStringContainsString('| S | 10 |', $markdown);
    }

    public function test_a_table_cell_keeps_its_line_breaks(): void
    {
        $markdown = $this->convert("<table><tr><th>Unit</th><th>Range</th></tr><tr><td>kPa<br>\n bar<br></td><td>0 … 10<br>0 … 0.1</td></tr></table>");

        $this->assertStringContainsString('| kPa<br>bar | 0 … 10<br>0 … 0.1 |', $markdown);
        $this->assertStringContainsString('| kPa<br>mbar |', $this->convert('<table><tr><th>Unit</th></tr><tr><td><p>kPa</p><p>mbar</p></td></tr></table>'));
    }

    public function test_sortable_table_headers_keep_their_text_and_filter_rows_are_dropped(): void
    {
        $markdown = $this->convert(
            '<table>'
            .'<thead>'
            .'<tr>'
            .'<th aria-sort="none"><button type="button">ID <span aria-hidden="true"></span></button></th>'
            .'<th aria-sort="none"><button type="button">kVA <span aria-hidden="true"></span></button></th>'
            .'<th>Notes <button type="button">Info</button></th>'
            .'</tr>'
            .'<tr><td><input type="text" aria-label="Filter by ID"></td><td></td><td></td></tr>'
            .'</thead>'
            .'<tbody><tr><td><a href="/products/x/">X-1</a></td><td>250</td><td>Stock</td></tr></tbody>'
            .'</table>'
        );

        $this->assertStringContainsString(implode("\n", [
            '| ID | kVA | Notes |',
            '|---|---|---|',
            '| [X-1](https://example.com/products/x/) | 250 | Stock |',
        ]), $markdown);
        $this->assertStringNotContainsString('Info', $markdown);
    }

    public function test_spanning_table_cells_keep_their_columns(): void
    {
        $markdown = $this->convert(
            '<table>'
            .'<thead><tr><th colspan="2">Overview</th></tr></thead>'
            .'<tbody><tr><td>Voltage</td><td>10 kV</td></tr></tbody>'
            .'<thead><tr><th colspan="2">Mechanical</th></tr></thead>'
            .'<tbody><tr><td>Weight</td><td>500 kg</td></tr></tbody>'
            .'</table>'
        );

        $this->assertStringContainsString(implode("\n", [
            '| Overview |  |',
            '|---|---|',
            '| Voltage | 10 kV |',
            '| Mechanical |  |',
            '| Weight | 500 kg |',
        ]), $markdown);
    }

    public function test_soft_hyphens_are_dropped(): void
    {
        $this->assertStringContainsString('calibration certificates', $this->convert("<p>calibration cer\u{00AD}ti\u{00AD}fic\u{00AD}ates</p>"));
        $this->assertStringContainsString('certificates', $this->convert('<p>cer&shy;tificates</p>'));
    }

    public function test_bold_inside_a_heading_is_not_repeated(): void
    {
        $markdown = $this->convert('<h2><strong>Your partner</strong></h2><h3><a href="/x/"><b>Linked</b></a></h3><p>Some <strong>bold</strong> text</p>');

        $this->assertStringContainsString("## Your partner\n", $markdown);
        $this->assertStringContainsString('### [Linked](https://example.com/x/)', $markdown);
        $this->assertStringContainsString('Some **bold** text', $markdown);
    }

    public function test_entities_are_decoded_and_spacer_lines_dropped(): void
    {
        $markdown = $this->convert("<p>Tech &amp; design</p>\n<p>&nbsp;</p>\n<p>Co-founder &amp; CGO</p>");

        $this->assertStringContainsString("Tech & design\n\nCo-founder & CGO", $markdown);
    }

    public function test_invalid_utf8_does_not_blank_the_page(): void
    {
        $markdown = $this->convert("<p>Body</p><p>Bad \xC3 byte</p>");

        $this->assertStringContainsString('Body', $markdown);
        $this->assertStringContainsString('byte', $markdown);
    }

    public function test_elements_with_data_llms_ignore_are_dropped_unless_false(): void
    {
        $markdown = $this->convert(
            '<article>'
            .'<h1>Article</h1>'
            .'<div data-llms-ignore><a href="/share/">Share</a></div>'
            .'<div data-llms-ignore="">Copy link</div>'
            .'<div data-llms-ignore="true">Print page</div>'
            .'<p>Body<span data-llms-ignore> toolbar</span></p>'
            .'<p data-llms-ignore="false">Kept lowercase</p>'
            .'<p data-llms-ignore="FALSE">Kept uppercase</p>'
            .'</article>'
        );

        $this->assertStringContainsString('# Article', $markdown);
        $this->assertStringContainsString('Body', $markdown);
        $this->assertStringContainsString('Kept lowercase', $markdown);
        $this->assertStringContainsString('Kept uppercase', $markdown);
        $this->assertStringNotContainsString('Share', $markdown);
        $this->assertStringNotContainsString('Copy link', $markdown);
        $this->assertStringNotContainsString('Print page', $markdown);
        $this->assertStringNotContainsString('toolbar', $markdown);
    }

    public function test_huge_colspan_is_capped_without_oom(): void
    {
        $markdown = $this->convert('<table><tr><th colspan="10000000">Header</th></tr><tr><td>Cell</td></tr></table>');

        $this->assertMatchesRegularExpression('/^\| Header \|.*$/m', $markdown);
        preg_match('/^\| Header \|.*$/m', $markdown, $match);
        $this->assertSame(Converter::MAX_COLSPAN + 1, substr_count($match[0], '|'));
    }

    public function test_gravity_forms_hidden_and_administrative_fields_are_stripped(): void
    {
        $markdown = $this->convert(
            '<form aria-label="Lead">'
            .'<label>Email</label><input>'
            .'<div class="gfield_visibility_administrative"><label>CRM Token</label><input></div>'
            .'<div class="gform_hidden"><label>Internal ID</label><input></div>'
            .'<div class="gfield--type-hidden"><label>Hidden Source</label><input></div>'
            .'<div class="gf_invisible"><label>Invisible Note</label><input></div>'
            .'</form>'
        );

        $this->assertStringContainsString('- Email', $markdown);
        foreach (['CRM Token', 'Internal ID', 'Hidden Source', 'Invisible Note'] as $secret) {
            $this->assertStringNotContainsString($secret, $markdown);
        }
    }

    public function test_code_blocks_and_spans_are_not_double_decoded(): void
    {
        $markdown = $this->convert(
            '<p>Use &amp;amp; in prose and <code>&lt;span&gt; &amp;amp;</code> inline.</p>'
            .'<pre><code>&lt;div&gt;'."\n".'&amp;amp; &amp;lt;script&amp;gt;</code></pre>'
        );

        $this->assertStringContainsString('Use &amp; in prose', $markdown);
        $this->assertStringContainsString('`<span> &amp;`', $markdown);
        $this->assertStringContainsString('&amp; &lt;script&gt;', $markdown);
    }
}

<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Languages\PolylangProvider;
use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Search\Filter;
use GeneroWP\Llms\Search\RelevanssiProvider;
use GeneroWP\Llms\Search\Request;
use GeneroWP\Llms\Search\WooCommerceProvider;
use GeneroWP\Llms\Search\WordPressProvider;
use PLL_Language;
use WP_UnitTestCase;

/**
 * Against a fake Polylang (tests/stubs/polylang.php), in processes of its own:
 * defining pll_languages_list() makes Polylang look active to every later test.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class PolylangTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        require_once dirname(__DIR__).'/stubs/polylang.php';

        $GLOBALS['pll_languages'] = [
            new PLL_Language('fi', 'fi', true),
            new PLL_Language('en', 'en_US', false),
            new PLL_Language('sv', 'sv_SE', true),
        ];
        $GLOBALS['pll_default_language'] = 'fi';
        $GLOBALS['pll_current_language'] = 'fi';
        $GLOBALS['pll_translation_urls'] = [
            'fi' => 'https://example.com/sivu/',
            'sv' => 'https://example.com/sv/sida/',
            'en' => 'https://example.com/en/page/',
        ];
    }

    public function test_slugs_and_languages_exclude_inactive_languages(): void
    {
        $this->assertSame(['fi', 'en', 'sv'], pll_languages_list());
        $this->assertSame(['fi', 'sv'], Languages::slugs());
        $this->assertSame(['fi', 'sv'], Languages::languages());
    }

    public function test_llms_txt_translations_sentence_excludes_inactive_languages(): void
    {
        $body = (new Document)->build('fi');

        $this->assertStringContainsString('/sv/llms.txt', $body);
        $this->assertStringNotContainsString('/en/llms.txt', $body);
    }

    public function test_alternate_links_exclude_inactive_languages(): void
    {
        $html = Languages::alternateLinks();

        $this->assertStringContainsString('hreflang="sv-SE"', $html);
        $this->assertStringContainsString('https://example.com/sv/sida/', $html);
        $this->assertStringNotContainsString('hreflang="en-US"', $html);
        $this->assertStringNotContainsString('https://example.com/en/page/', $html);
    }

    public function test_search_filter_and_advertisement_exclude_inactive_languages(): void
    {
        $provider = new PolylangProvider;
        $filters = $provider->searchFilters([], new WordPressProvider);
        $this->assertCount(1, $filters);
        $this->assertInstanceOf(Filter::class, $filters[0]);
        $this->assertSame(['fi', 'sv'], $filters[0]->values);

        $ad = $provider->searchAdvertisement([
            'instructions' => 'Search.',
            'endpoint' => '/.well-known/search',
            'method' => 'GET',
            'documentation' => '',
        ]);
        $this->assertSame(
            'Search. It searches every language; add &lang=fi to search one (fi, sv).',
            $ad['instructions'],
        );
    }

    public function test_search_query_args_exclude_inactive_languages_when_unfiltered(): void
    {
        $provider = new PolylangProvider;
        $request = new Request(query: 'test', filters: []);

        $args = $provider->searchQueryArgs(['post_type' => ['post', 'page']], $request);

        $this->assertSame('', $args['lang']);
        $this->assertSame([[
            'taxonomy' => 'language',
            'field' => 'slug',
            'terms' => ['en'],
            'operator' => 'NOT IN',
        ]], $args['tax_query']);
    }

    public function test_search_query_args_preserve_or_tax_query_when_excluding_inactive_languages(): void
    {
        $provider = new PolylangProvider;
        $request = new Request(query: 'test', filters: []);
        $existing = [
            'relation' => 'OR',
            ['taxonomy' => 'category', 'field' => 'slug', 'terms' => ['news']],
            ['taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => ['featured']],
        ];

        $args = $provider->searchQueryArgs(['tax_query' => $existing], $request);

        $this->assertSame('AND', $args['tax_query']['relation']);
        $this->assertSame('NOT IN', $args['tax_query'][0]['operator']);
        $this->assertSame(['en'], $args['tax_query'][0]['terms']);
        $this->assertSame($existing, $args['tax_query'][1]);
    }

    public function test_search_query_args_skip_exclusion_when_specific_language_requested(): void
    {
        $provider = new PolylangProvider;
        $request = new Request(query: 'test', filters: ['lang' => 'fi']);

        $args = $provider->searchQueryArgs(['post_type' => ['post']], $request);

        $this->assertSame('fi', $args['lang']);
        $this->assertArrayNotHasKey('tax_query', $args);
    }

    public function test_search_query_args_detect_inactive_languages_from_language_taxonomy(): void
    {
        register_taxonomy('language', 'post');
        wp_insert_term('Suomi', 'language', ['slug' => 'fi']);
        wp_insert_term('Svenska', 'language', ['slug' => 'sv']);

        // Simulate Polylang Pro's Languages_Proxy stripping `sv` for anonymous visitors.
        $GLOBALS['pll_languages'] = [
            new PLL_Language('fi', 'fi', true),
        ];

        $provider = new PolylangProvider;
        $args = $provider->searchQueryArgs([], new Request(query: 'test', filters: []));

        $this->assertSame('', $args['lang']);
        $this->assertSame([[
            'taxonomy' => 'language',
            'field' => 'slug',
            'terms' => ['sv'],
            'operator' => 'NOT IN',
        ]], $args['tax_query']);
    }

    public function test_search_post_visible_rejects_inactive_language_and_allows_active_or_untranslated(): void
    {
        $fiPostId = self::factory()->post->create(['post_title' => 'Finnish']);
        $enPostId = self::factory()->post->create(['post_title' => 'Inactive English']);
        $untranslatedPostId = self::factory()->post->create(['post_title' => 'Untranslated']);

        $GLOBALS['pll_post_languages'] = [
            $fiPostId => 'fi',
            $enPostId => 'en',
        ];

        $provider = new PolylangProvider;

        $this->assertTrue($provider->searchPostVisible(true, get_post($fiPostId)));
        $this->assertFalse($provider->searchPostVisible(true, get_post($enPostId)));
        $this->assertTrue($provider->searchPostVisible(true, get_post($untranslatedPostId)));
        $this->assertFalse($provider->searchPostVisible(false, get_post($fiPostId)));
    }

    public function test_search_post_visible_rejects_inactive_language_for_anonymous_visitors(): void
    {
        register_taxonomy('language', 'post');
        wp_insert_term('Suomi', 'language', ['slug' => 'fi']);
        wp_insert_term('Svenska', 'language', ['slug' => 'sv']);

        // Simulate Polylang Pro's Languages_Proxy stripping `sv` for anonymous visitors,
        // which causes pll_get_post_language() to return false for the Swedish post.
        $GLOBALS['pll_languages'] = [
            new PLL_Language('fi', 'fi', true),
        ];

        $fiPostId = self::factory()->post->create(['post_title' => 'Finnish']);
        $svPostId = self::factory()->post->create(['post_title' => 'Inactive Swedish']);
        $untranslatedPostId = self::factory()->post->create(['post_title' => 'Untranslated']);
        wp_set_object_terms($fiPostId, 'fi', 'language');
        wp_set_object_terms($svPostId, 'sv', 'language');

        $GLOBALS['pll_post_languages'] = [
            $fiPostId => 'fi',
            $svPostId => false,
        ];

        $provider = new PolylangProvider;

        $this->assertTrue($provider->searchPostVisible(true, get_post($fiPostId)));
        $this->assertFalse($provider->searchPostVisible(true, get_post($svPostId)));
        $this->assertTrue($provider->searchPostVisible(true, get_post($untranslatedPostId)));
    }

    public function test_search_query_args_rewrite_default_lang_for_untranslated_post_types(): void
    {
        register_taxonomy('language', ['post', 'page', 'event']);
        $GLOBALS['pll_translated_post_types'] = ['page'];

        $provider = new PolylangProvider;
        $request = new Request(query: '', filters: ['lang' => 'fi']);
        $args = $provider->searchQueryArgs(['post_type' => ['page', 'event']], $request, new WordPressProvider);

        $this->assertSame('', $args['lang']);
        $this->assertSame([[
            'relation' => 'OR',
            [
                'taxonomy' => 'language',
                'field' => 'slug',
                'terms' => ['fi'],
            ],
            [
                'taxonomy' => 'language',
                'operator' => 'NOT EXISTS',
            ],
        ]], $args['tax_query']);
    }

    public function test_search_query_args_rewrite_non_default_lang_for_untranslated_post_types(): void
    {
        register_taxonomy('language', ['post', 'page', 'event']);
        $GLOBALS['pll_translated_post_types'] = ['page'];

        $provider = new PolylangProvider;
        $request = new Request(query: '', filters: ['lang' => 'sv']);
        $args = $provider->searchQueryArgs(['post_type' => ['event']], $request, new WordPressProvider);

        $this->assertSame('', $args['lang']);
        $this->assertSame([[
            'taxonomy' => 'language',
            'field' => 'slug',
            'terms' => ['sv'],
        ]], $args['tax_query']);
    }

    public function test_search_query_args_keep_lang_when_all_post_types_are_translated(): void
    {
        register_taxonomy('language', ['page']);
        $GLOBALS['pll_translated_post_types'] = ['page'];

        $provider = new PolylangProvider;
        $request = new Request(query: '', filters: ['lang' => 'sv']);
        $args = $provider->searchQueryArgs(['post_type' => ['page']], $request, new WordPressProvider);

        $this->assertSame('sv', $args['lang']);
        $this->assertArrayNotHasKey('tax_query', $args);
    }

    public function test_search_query_args_rewrite_lang_for_relevanssi_keyword_search(): void
    {
        require_once dirname(__DIR__).'/stubs/relevanssi.php';
        register_taxonomy('language', ['page']);
        $GLOBALS['pll_translated_post_types'] = ['page'];

        $provider = new PolylangProvider;
        $request = new Request(query: 'sense', filters: ['lang' => 'en']);
        $args = $provider->searchQueryArgs(['post_type' => ['page']], $request, new RelevanssiProvider);

        $this->assertSame('', $args['lang']);
        $this->assertSame([[
            'taxonomy' => 'language',
            'field' => 'slug',
            'terms' => ['en'],
        ]], $args['tax_query']);
    }

    public function test_with_language_switches_and_restores_polylang_curlang(): void
    {
        $seenDuring = null;
        Languages::withLanguage('sv', static function () use (&$seenDuring): void {
            $seenDuring = pll_current_language();
        });

        $this->assertSame('sv', $seenDuring);
        $this->assertSame('fi', pll_current_language());
        $this->assertNull(PLL()->curlang);
    }

    public function test_search_query_args_rewrite_lang_for_woocommerce_provider_with_relevanssi(): void
    {
        require_once dirname(__DIR__).'/stubs/relevanssi.php';
        register_taxonomy('language', ['product']);
        $GLOBALS['pll_translated_post_types'] = ['product'];

        $provider = new PolylangProvider;
        $request = new Request(query: 'pump', filters: ['lang' => 'sv']);
        $args = $provider->searchQueryArgs(
            ['post_type' => ['product']],
            $request,
            new WooCommerceProvider(useRelevanssi: true),
        );

        $this->assertSame('', $args['lang']);
        $this->assertSame([[
            'taxonomy' => 'language',
            'field' => 'slug',
            'terms' => ['sv'],
        ]], $args['tax_query']);
    }
}

<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Languages\PolylangProvider;
use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Search\Filter;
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
}

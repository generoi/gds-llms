<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Languages\WpmlProvider;
use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\LlmsTxt\Endpoint;
use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Converter;
use GeneroWP\Llms\Search\Result;
use WP_Locale_Switcher;
use WP_UnitTestCase;

/**
 * Against a fake WPML (tests/stubs/wpml.php), in processes of its own:
 * defining ICL_SITEPRESS_VERSION makes WPML look active to every later test.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class WpmlTest extends WP_UnitTestCase
{
    protected WP_Locale_Switcher $originalSwitcher;

    public function set_up(): void
    {
        parent::set_up();

        require_once dirname(__DIR__).'/stubs/wpml.php';

        global $wp_locale_switcher;
        $this->originalSwitcher = $wp_locale_switcher;

        // Only fi and sv_SE are installed (no sv_FI core pack on WordPress.org).
        add_filter('get_available_languages', fn (array $languages) => [...$languages, 'fi', 'sv_SE']);
        $wp_locale_switcher = new WP_Locale_Switcher;
        $wp_locale_switcher->init();

        // Mirrors a 3-domain WPML site: fi, sv (sv_FI), se (sv_SE) plus a hidden language.
        $GLOBALS['wpml_languages'] = [
            'fi' => [
                'code' => 'fi',
                'default_locale' => 'fi',
                'tag' => 'fi',
                'url' => 'https://example.fi/sivu/',
                'missing' => 0,
            ],
            'sv' => [
                'code' => 'sv',
                'default_locale' => 'sv_FI',
                'tag' => 'sv-FI',
                'url' => 'https://example-sv.fi/sida/',
                'missing' => 0,
            ],
            'se' => [
                'code' => 'se',
                'default_locale' => 'sv_SE',
                'tag' => 'sv-SE',
                'url' => 'https://example.se/sida/',
                'missing' => 0,
            ],
            'de' => [
                'code' => 'de',
                'default_locale' => 'de_DE',
                'tag' => 'de-DE',
                'url' => 'https://example.de/seite/',
                'missing' => 0,
            ],
        ];
        $GLOBALS['wpml_hidden_languages'] = ['de'];
        $GLOBALS['wpml_default_language'] = 'fi';
        $GLOBALS['wpml_current_language'] = 'fi';
        $GLOBALS['wpml_home_urls'] = [
            'fi' => 'https://example.fi/',
            'sv' => 'https://example-sv.fi/',
            'se' => 'https://example.se/',
            'de' => 'https://example.de/',
        ];
        $GLOBALS['wpml_object_translations'] = [];
        $GLOBALS['wpml_post_languages'] = [];
        $GLOBALS['wpml_language_switch_stack'] = [];
    }

    public function tear_down(): void
    {
        restore_current_locale();

        global $wp_locale_switcher;
        $wp_locale_switcher = $this->originalSwitcher;

        parent::tear_down();
    }

    public function test_slugs_and_languages_exclude_hidden_languages(): void
    {
        $this->assertTrue(Languages::isActive());
        $this->assertInstanceOf(WpmlProvider::class, Languages::active());
        $this->assertSame(['fi', 'sv', 'se'], Languages::slugs());
        $this->assertSame(['fi', 'sv', 'se'], Languages::languages());
        $this->assertSame('fi', Languages::current());
        $this->assertSame('sv_FI', Languages::locale('sv'));
        $this->assertSame('sv_SE', Languages::locale('se'));
    }

    public function test_current_falls_back_to_default_when_wpml_reports_all(): void
    {
        $GLOBALS['wpml_current_language'] = 'all';

        $this->assertSame('fi', Languages::current());
    }

    public function test_endpoint_caches_each_wpml_language_separately(): void
    {
        $endpoint = new Endpoint;

        $fi = $endpoint->body('fi');
        $sv = $endpoint->body('sv');
        $se = $endpoint->body('se');

        $this->assertStringContainsString('Kieli: ', $fi);
        $this->assertStringContainsString('https://example-sv.fi/llms.txt', $fi);
        $this->assertStringContainsString('https://example.se/llms.txt', $fi);
        $this->assertStringNotContainsString('https://example.fi/llms.txt', $fi);
        $this->assertStringNotContainsString('https://example.de/llms.txt', $fi);

        // sv (sv_FI) falls back to the bundled sv_SE translation while keeping sv_FI as its own locale.
        $this->assertStringContainsString('Språk: ', $sv);
        $this->assertStringNotContainsString('Written in', $sv);
        $this->assertStringContainsString('https://example.fi/llms.txt', $sv);
        $this->assertStringContainsString('https://example.se/llms.txt', $sv);
        $this->assertStringNotContainsString('https://example-sv.fi/llms.txt', $sv);

        $this->assertStringContainsString('Språk: ', $se);
        $this->assertStringContainsString('https://example.fi/llms.txt', $se);
        $this->assertStringContainsString('https://example-sv.fi/llms.txt', $se);
        $this->assertStringNotContainsString('https://example.se/llms.txt', $se);

        // Building other languages restores both the WPML language (popping its stack) and the WP locale.
        $this->assertSame('fi', Languages::current());
        $this->assertSame([], $GLOBALS['wpml_language_switch_stack']);
        $this->assertSame('en_US', get_locale());
    }

    public function test_with_language_switches_from_all_and_pops_wpml_stack(): void
    {
        $GLOBALS['wpml_current_language'] = 'all';
        $seenDuringBuild = null;

        $capture = static function (array $doc) use (&$seenDuringBuild): array {
            $seenDuringBuild = apply_filters('wpml_current_language', null);

            return $doc;
        };
        add_filter('gds/llms_txt/document', $capture);

        try {
            (new Document)->build('fi');
        } finally {
            remove_filter('gds/llms_txt/document', $capture);
        }

        $this->assertSame('fi', $seenDuringBuild);
        $this->assertSame('all', $GLOBALS['wpml_current_language']);
        $this->assertSame([], $GLOBALS['wpml_language_switch_stack']);
    }

    public function test_language_name_uses_determine_locale_when_get_locale_is_pinned(): void
    {
        if (! function_exists('locale_get_display_name')) {
            $this->markTestSkipped('ext-intl is not installed.');
        }

        // Simulate WPML's SitePress::locale_filter pinning get_locale() to the initial request locale.
        $pin = static fn (): string => 'fi';
        $seenGetLocale = null;
        $seenDetermineLocale = null;
        $capture = static function (array $doc) use (&$seenGetLocale, &$seenDetermineLocale): array {
            $seenGetLocale = get_locale();
            $seenDetermineLocale = determine_locale();

            return $doc;
        };

        add_filter('locale', $pin, 999);
        add_filter('gds/llms_txt/document', $capture);

        try {
            $body = (new Document)->build('sv');
        } finally {
            remove_filter('gds/llms_txt/document', $capture);
            remove_filter('locale', $pin, 999);
        }

        $this->assertSame('fi', $seenGetLocale);
        $this->assertSame('sv_SE', $seenDetermineLocale);

        $svName = (string) locale_get_display_name('sv_FI', 'sv_SE');
        $fiName = (string) locale_get_display_name('sv_FI', 'fi');
        $this->assertStringContainsString('Språk: '.$svName, $body);
        if ($fiName !== $svName) {
            $this->assertStringNotContainsString($fiName, $body);
        }
    }

    public function test_menus_resolve_translated_wpml_nav_menu_id(): void
    {
        register_nav_menu('primary_navigation', 'Primary');
        $fiMenuId = wp_create_nav_menu('Primary FI');
        $svMenuId = wp_create_nav_menu('Primary SV');

        $fiPage = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Yhteystiedot']);
        $svPage = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Kontakt']);

        wp_update_nav_menu_item($fiMenuId, 0, [
            'menu-item-title' => 'Yhteystiedot',
            'menu-item-object' => 'page',
            'menu-item-object-id' => $fiPage,
            'menu-item-type' => 'post_type',
            'menu-item-status' => 'publish',
        ]);
        wp_update_nav_menu_item($svMenuId, 0, [
            'menu-item-title' => 'Kontakt',
            'menu-item-object' => 'page',
            'menu-item-object-id' => $svPage,
            'menu-item-type' => 'post_type',
            'menu-item-status' => 'publish',
        ]);

        // Only the default language's menu ID is stored in theme_mods (as when auto_adjust_ids is off).
        set_theme_mod('nav_menu_locations', ['primary_navigation' => $fiMenuId]);
        $GLOBALS['wpml_object_translations']['nav_menu'][$fiMenuId] = [
            'fi' => $fiMenuId,
            'sv' => $svMenuId,
        ];

        $svBody = (new Document)->build('sv');
        $this->assertStringContainsString('[Kontakt]', $svBody);
        $this->assertStringNotContainsString('[Yhteystiedot]', $svBody);
    }

    public function test_endpoint_url_handles_query_parameter_languages(): void
    {
        $GLOBALS['wpml_home_urls']['sv'] = 'https://example.fi/?lang=sv';

        $this->assertSame('https://example.fi/llms.txt?lang=sv', Endpoint::url('sv'));
    }

    public function test_alternate_links_and_content_mode_frontmatter_translations(): void
    {
        $post = self::factory()->post->create_and_get([
            'post_type' => 'page',
            'post_title' => 'Etusivu',
            'post_content' => '<p>Sisältö.</p>',
        ]);

        // Mark `se` as missing on this page so only `sv` is emitted.
        $GLOBALS['wpml_languages']['se']['missing'] = 1;

        $source = new ContentSource($post);
        $html = $source->html();

        $this->assertStringContainsString('hreflang="sv-FI"', $html);
        $this->assertStringContainsString('https://example-sv.fi/sida/', $html);
        $this->assertStringNotContainsString('hreflang="se"', $html);
        $this->assertStringNotContainsString('hreflang="sv-SE"', $html);
        $this->assertStringNotContainsString('hreflang="de-DE"', $html);

        $markdown = (new Converter('https://example.fi/sivu/'))->page($html);
        $this->assertStringContainsString('translations: {"sv-FI":"https://example-sv.fi/sida/md/"}', $markdown);
    }

    public function test_translated_front_page_uses_site_title_in_content_mode(): void
    {
        $fiFront = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Front FI']);
        $svFront = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'Front SV']);

        update_option('show_on_front', 'page');
        update_option('page_on_front', $fiFront);
        update_option('blogname', 'Acme Houses');

        $GLOBALS['wpml_object_translations']['page'][$fiFront] = [
            'fi' => $fiFront,
            'sv' => $svFront->ID,
        ];

        $html = (new ContentSource($svFront))->html();
        $this->assertStringContainsString('<title>Acme Houses</title>', $html);
    }

    public function test_wpml_menu_language_switcher_items_are_skipped(): void
    {
        register_nav_menu('primary_navigation', 'Primary');
        $menuId = wp_create_nav_menu('Primary');
        $pageId = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'About']);

        wp_update_nav_menu_item($menuId, 0, [
            'menu-item-title' => 'About',
            'menu-item-object' => 'page',
            'menu-item-object-id' => $pageId,
            'menu-item-type' => 'post_type',
            'menu-item-status' => 'publish',
        ]);
        wp_update_nav_menu_item($menuId, 0, [
            'menu-item-title' => 'Svenska',
            'menu-item-url' => 'https://example-sv.fi/',
            'menu-item-type' => 'custom',
            'menu-item-classes' => 'wpml-ls-item wpml-ls-menu-item',
            'menu-item-status' => 'publish',
        ]);

        set_theme_mod('nav_menu_locations', ['primary_navigation' => $menuId]);

        $body = (new Document)->build('fi');
        $this->assertStringContainsString('[About]', $body);
        $this->assertStringNotContainsString('[Svenska](https://example-sv.fi/)', $body);
    }

    public function test_search_result_is_enriched_with_wpml_post_language(): void
    {
        $post = self::factory()->post->create_and_get(['post_title' => 'Talomalli']);
        $GLOBALS['wpml_post_languages'][$post->ID] = 'sv';

        $result = Languages::searchResult(
            new Result(title: 'Talomalli', url: 'https://example-sv.fi/talomalli/', type: 'post', postId: $post->ID),
            $post,
        );

        $this->assertSame('sv', $result->language);
    }

    public function test_term_translations_resolve_across_active_wpml_languages(): void
    {
        $registered = taxonomy_exists('product_cat');
        if (! $registered) {
            register_taxonomy('product_cat', 'post', ['public' => true, 'label' => 'Product categories']);
        }

        $fiTerm = self::factory()->term->create(['taxonomy' => 'product_cat', 'name' => 'Luokittelematon']);
        $svTerm = self::factory()->term->create(['taxonomy' => 'product_cat', 'name' => 'Okategoriserad']);
        $GLOBALS['wpml_object_translations']['product_cat'][$fiTerm] = [
            'fi' => $fiTerm,
            'sv' => $svTerm,
        ];

        try {
            $this->assertSame([$fiTerm, $svTerm], Languages::termTranslations($fiTerm, 'product_cat'));
        } finally {
            if (! $registered) {
                unregister_taxonomy('product_cat');
            }
        }
    }

    public function test_with_language_reloads_bundled_sv_fi_when_wpml_updates_locale_directly(): void
    {
        // Simulate real WPML updating the locale filter to the switched language's
        // default_locale (sv_FI, which has no WP.org core pack) after fi is loaded.
        $wpmlLocale = static fn (): string => match ($GLOBALS['wpml_current_language'] ?? 'fi') {
            'sv' => 'sv_FI',
            'se' => 'sv_SE',
            default => 'fi',
        };
        add_filter('locale', $wpmlLocale, 999);

        try {
            // Prime gds-llms textdomain in Finnish first.
            $this->assertStringContainsString('Kieli: ', (new Document)->build('fi'));

            // Switching to sv sets determine_locale() to sv_FI; gds-llms must unload
            // Finnish and load the bundled gds-llms-sv_FI translation.
            $svBody = (new Document)->build('sv');
            $this->assertStringContainsString('Språk: ', $svBody);
            $this->assertStringNotContainsString('Kieli: ', $svBody);
            $this->assertStringNotContainsString('Written in', $svBody);

            // Subsequent Finnish translation reloads Finnish after unwinding.
            $this->assertStringContainsString('Kieli: ', (new Document)->build('fi'));
        } finally {
            remove_filter('locale', $wpmlLocale, 999);
            unload_textdomain('gds-llms', true);
        }
    }

    public function test_with_language_restores_wpml_stack_and_locale_on_exception(): void
    {
        try {
            Languages::withLanguage('se', static function (): never {
                throw new \RuntimeException('boom');
            });
            $this->fail('Expected exception to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('fi', Languages::current());
        $this->assertSame([], $GLOBALS['wpml_language_switch_stack']);
        $this->assertSame('en_US', get_locale());
    }
}

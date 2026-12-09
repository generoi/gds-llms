<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\Languages\PolylangProvider;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use GeneroWP\Llms\Search\Endpoint as Search;

class PolylangPluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            function_exists('PLL') && function_exists('pll_languages_list'),
            'Polylang',
        );

        if (getenv('GDS_LLMS_REQUIRE_COMMERCIAL_PLUGINS')) {
            $this->assertTrue(
                defined('POLYLANG_PRO') && POLYLANG_PRO,
                'Expected Polylang Pro when commercial plugins are enabled.',
            );
        }

        $this->set_permalink_structure('/%postname%/');
        gds_llms_seed_polylang_languages();
    }

    public function test_real_polylang_languages_search_and_canonical_redirect(): void
    {
        $this->assertTrue(Languages::isActive());
        $this->assertInstanceOf(PolylangProvider::class, Languages::active());
        $slugs = Languages::slugs();
        $this->assertContains('en', $slugs);
        $this->assertContains('fi', $slugs);
        $this->assertSame('fi', Languages::locale('fi'));
        $this->assertSame('en_US', Languages::locale('en'));
        $this->assertNotSame('', Languages::homeUrl('fi'));

        $enPost = self::factory()->post->create_and_get([
            'post_title' => 'Water Pump Guide',
            'post_content' => '<p>Pump guide in English.</p>',
        ]);
        $fiPost = self::factory()->post->create_and_get([
            'post_title' => 'Vesipumppu Opas',
            'post_content' => '<p>Pump guide in Finnish.</p>',
        ]);

        pll_set_post_language($enPost->ID, 'en');
        pll_set_post_language($fiPost->ID, 'fi');
        pll_save_post_translations(['en' => $enPost->ID, 'fi' => $fiPost->ID]);

        // Search across all languages and filtered to Finnish.
        $all = (new Search)->response('Pump guide');
        $allIds = wp_list_pluck($all['posts'], 'ID');
        $this->assertContains($enPost->ID, $allIds);
        $this->assertContains($fiPost->ID, $allIds);

        $fiOnly = (new Search)->response('Pump guide', '', ['lang' => 'fi']);
        $this->assertSame([$fiPost->ID], wp_list_pluck($fiOnly['posts'], 'ID'));
        $this->assertSame('fi', $fiOnly['response']->results[0]->language);

        // Canonical redirect filter on a static front page with query string stays in markdown.
        $frontEn = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Home']);
        pll_set_post_language($frontEn, 'en');
        update_option('show_on_front', 'page');
        update_option('page_on_front', $frontEn);

        $url = home_url('/?x=1');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/md/?x=1';

        $markdown = new Markdown;
        $markdown->register();
        $this->go_to($url);

        $this->assertNull(redirect_canonical($url, false));
        $this->assertTrue($markdown->isAvailable());
    }
}

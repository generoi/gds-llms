<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Languages\AbstractProvider;
use GeneroWP\Llms\Languages\Languages;
use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\LlmsTxt\Endpoint as LlmsTxt;
use GeneroWP\Llms\Search\Result;
use WP_Post;
use WP_UnitTestCase;

class LanguageProviderTest extends WP_UnitTestCase
{
    public function test_custom_language_provider_integrates_with_llms_txt_menus_search_and_cache_flushing(): void
    {
        $provider = new class extends AbstractProvider
        {
            public string $current = 'en';

            /** @var string[] */
            public array $switched = [];

            /** @var array<int, int> */
            public array $menuMap = [];

            public function isActive(): bool
            {
                return true;
            }

            public function slugs(): array
            {
                return ['en', 'fi'];
            }

            public function current(): string
            {
                return $this->current;
            }

            public function homeUrl(string $language): string
            {
                return $language === 'fi' ? 'https://example.fi/' : 'https://example.com/';
            }

            public function locale(string $language): string
            {
                return $language === 'fi' ? 'fi' : 'en_US';
            }

            public function postLanguage(WP_Post $post): string
            {
                return 'fi';
            }

            public function navMenuId(int $menuId): int
            {
                return $this->menuMap[$menuId] ?? $menuId;
            }

            public function menuSwitcherClasses(): array
            {
                return ['custom-lang-switcher'];
            }

            public function withLanguage(string $language, callable $callback): mixed
            {
                $previous = $this->current;
                $this->current = $language;
                $this->switched[] = $language;

                try {
                    return $callback();
                } finally {
                    $this->current = $previous;
                }
            }

            public function watchedOptions(): array
            {
                return ['custom_multilingual_settings'];
            }
        };

        $filter = fn (array $providers) => [...$providers, $provider];
        add_filter('gds/llms/language_providers', $filter);

        try {
            $this->assertTrue(Languages::isActive());
            $this->assertSame($provider, Languages::active());
            $this->assertSame(['en', 'fi'], Languages::slugs());
            $this->assertSame('https://example.fi/llms.txt', LlmsTxt::url('fi'));

            register_nav_menu('primary_navigation', 'Primary');
            $enMenu = wp_create_nav_menu('Primary EN');
            $fiMenu = wp_create_nav_menu('Primary FI');
            $fiPage = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'Yhteystiedot']);

            wp_update_nav_menu_item($fiMenu, 0, [
                'menu-item-title' => 'Yhteystiedot',
                'menu-item-object' => 'page',
                'menu-item-object-id' => $fiPage->ID,
                'menu-item-type' => 'post_type',
                'menu-item-status' => 'publish',
            ]);
            wp_update_nav_menu_item($fiMenu, 0, [
                'menu-item-title' => 'English',
                'menu-item-url' => 'https://example.com/',
                'menu-item-type' => 'custom',
                'menu-item-classes' => 'custom-lang-switcher',
                'menu-item-status' => 'publish',
            ]);

            set_theme_mod('nav_menu_locations', ['primary_navigation' => $enMenu]);
            $provider->menuMap[$enMenu] = $fiMenu;

            $body = (new Document)->build('fi');
            $this->assertSame(['fi'], $provider->switched);
            $this->assertSame('en', $provider->current);
            $this->assertStringContainsString('[Yhteystiedot]', $body);
            $this->assertStringNotContainsString('[English](https://example.com/)', $body);
            $this->assertStringContainsString('https://example.com/llms.txt', $body);

            $result = Languages::searchResult(
                new Result(title: 'Yhteystiedot', url: 'https://example.fi/yhteystiedot/', type: 'page', postId: $fiPage->ID),
                $fiPage,
            );
            $this->assertSame('fi', $result->language);

            $this->assertTrue(Languages::watchesOption('custom_multilingual_settings'));
        } finally {
            remove_filter('gds/llms/language_providers', $filter);
        }
    }

    public function test_built_in_providers_declare_watched_options_and_switcher_classes(): void
    {
        $this->assertTrue(Languages::watchesOption('polylang'));
        $this->assertTrue(Languages::watchesOption('icl_sitepress_settings'));
        $this->assertFalse(Languages::watchesOption('posts_per_page'));

        $classes = Languages::menuSwitcherClasses();
        $this->assertContains('lang-item', $classes);
        $this->assertContains('pll-parent-menu-item', $classes);
        $this->assertContains('wpml-ls-item', $classes);
        $this->assertContains('wpml-ls-menu-item', $classes);
    }

    public function test_first_active_provider_takes_precedence(): void
    {
        $first = new class extends AbstractProvider
        {
            public function isActive(): bool
            {
                return true;
            }

            public function current(): string
            {
                return 'first';
            }
        };

        $second = new class extends AbstractProvider
        {
            public function isActive(): bool
            {
                return true;
            }

            public function current(): string
            {
                return 'second';
            }
        };

        $filter = fn () => [$first, $second];
        add_filter('gds/llms/language_providers', $filter);

        try {
            $this->assertSame($first, Languages::active());
            $this->assertSame('first', Languages::current());
        } finally {
            remove_filter('gds/llms/language_providers', $filter);
        }
    }
}

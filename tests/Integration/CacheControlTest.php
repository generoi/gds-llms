<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\CacheControl;
use WP_UnitTestCase;

class CacheControlTest extends WP_UnitTestCase
{
    public function test_anonymous_responses_get_the_edge_policy(): void
    {
        $this->assertSame('public, max-age=0, s-maxage=3600', CacheControl::value());
    }

    /**
     * A logged-in user's llms.txt can list items only they see; it must never
     * reach a shared cache.
     */
    public function test_logged_in_responses_get_none(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

        $this->assertSame('', CacheControl::value());
    }

    public function test_sites_can_change_or_drop_it(): void
    {
        add_filter('gds/llms/cache_control', fn () => 'public, max-age=60');
        $this->assertSame('public, max-age=60', CacheControl::value());

        add_filter('gds/llms/cache_control', '__return_empty_string', 20);
        $this->assertSame('', CacheControl::value());
    }

    public function test_search_responses_get_short_edge_policy(): void
    {
        $this->assertSame('public, max-age=0, s-maxage=300', CacheControl::searchValue());

        add_filter('gds/llms/search_cache_control', fn () => 'public, max-age=0, s-maxage=60');
        $this->assertSame('public, max-age=0, s-maxage=60', CacheControl::searchValue());
    }

    public function test_should_send_defers_to_existing_header_unless_replacing_public(): void
    {
        $publicWeek = ['Content-Type: text/markdown', 'Cache-Control: public, max-age=60, s-maxage=604800'];

        $this->assertTrue(CacheControl::shouldSend([]));
        $this->assertFalse(CacheControl::shouldSend($publicWeek));
        $this->assertTrue(CacheControl::shouldSend($publicWeek, replacePublic: true));
    }

    public function test_should_send_never_overrides_private_or_nocache_headers(): void
    {
        foreach ([
            ['Cache-Control: no-cache, must-revalidate, max-age=0'],
            ['cache-control: no-store'],
            ['Cache-Control: private, max-age=60'],
        ] as $headers) {
            $this->assertFalse(CacheControl::shouldSend($headers, replacePublic: true));
        }
    }

    public function test_postpass_cookie_and_password_protected_post_disable_shared_caching(): void
    {
        $cookieName = 'wp-postpass_'.COOKIEHASH;
        $_COOKIE[$cookieName] = 'hashed-secret';

        try {
            $this->assertTrue(CacheControl::isPrivateRequest());
            $this->assertSame('', CacheControl::value());
            $this->assertSame('', CacheControl::searchValue());
        } finally {
            unset($_COOKIE[$cookieName]);
        }

        $post = self::factory()->post->create(['post_password' => 'secret']);
        $this->go_to(get_permalink($post));

        $this->assertTrue(CacheControl::isPasswordProtectedPost());
        $this->assertSame('', CacheControl::value());
    }
}

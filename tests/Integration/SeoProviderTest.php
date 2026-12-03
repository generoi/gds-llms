<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\LlmsTxt\Endpoint as LlmsTxt;
use GeneroWP\Llms\Markdown\Endpoint;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Seo\AbstractProvider;
use GeneroWP\Llms\Seo\Seo;
use WP_Post;
use WP_Term;
use WP_UnitTestCase;

class SeoProviderTest extends WP_UnitTestCase
{
    public function test_custom_seo_provider_integrates_with_llms_txt_markdown_search_and_cache_flushing(): void
    {
        $this->set_permalink_structure('/%postname%/');

        $provider = new class extends AbstractProvider
        {
            /** @var int[] */
            public array $noindexed = [];

            public function isActive(): bool
            {
                return true;
            }

            public function isNoindex(WP_Post|WP_Term $object): bool
            {
                $id = $object instanceof WP_Post ? $object->ID : $object->term_id;

                return in_array($id, $this->noindexed, true);
            }

            public function description(int $postId): ?string
            {
                $post = get_post($postId);
                if (! $post || $this->isNoindex($post)) {
                    return null;
                }

                return $this->postDescription($post);
            }

            public function postDescription(WP_Post $post): string
            {
                return (string) get_post_meta($post->ID, '_custom_seo_desc', true);
            }

            public function sitemapUrl(): string
            {
                return home_url('/custom-sitemap.xml');
            }

            public function watchedOptions(): array
            {
                return ['custom_seo_settings'];
            }

            public function watchesPostMeta(string $key): bool
            {
                return $key === '_custom_seo_desc';
            }

            public function watchesTermMeta(string $key): bool
            {
                return $key === '_custom_seo_term_robots';
            }
        };

        $filter = fn (array $providers) => [...$providers, $provider];
        add_filter('gds/llms/seo_providers', $filter);

        try {
            $post = self::factory()->post->create_and_get(['post_type' => 'page', 'post_title' => 'About', 'post_excerpt' => '']);
            update_option('show_on_front', 'page');
            update_option('page_on_front', $post->ID);
            update_post_meta($post->ID, '_custom_seo_desc', 'Custom provider summary.');

            $body = (new Document)->build('');
            $this->assertStringContainsString('> Custom provider summary.', $body);
            $this->assertStringContainsString(home_url('/custom-sitemap.xml'), $body);
            $this->assertSame('Custom provider summary.', Search::description($post));

            $this->go_to(get_permalink($post));
            $this->assertNotSame('', (new Endpoint)->alternateUrl());

            $provider->noindexed[] = $post->ID;
            $this->assertSame('', (new Endpoint)->alternateUrl());
            $provider->noindexed = [];

            $this->assertTrue(Seo::watchesOption('custom_seo_settings'));
            $this->assertTrue(Seo::watchesPostMeta('_custom_seo_desc'));
            $this->assertTrue(Seo::watchesTermMeta('_custom_seo_term_robots'));

            $llmsTxt = new LlmsTxt;
            $llmsTxt->flushPending();
            $llmsTxt->body('');
            update_post_meta($post->ID, '_custom_seo_desc', 'Updated summary.');
            $llmsTxt->flushPending();
            $this->assertStringContainsString('> Updated summary.', $llmsTxt->body(''));
        } finally {
            remove_filter('gds/llms/seo_providers', $filter);
        }
    }

    public function test_built_in_providers_declare_watched_options_and_meta_keys(): void
    {
        $this->assertTrue(Seo::watchesOption('wpseo_titles'));
        $this->assertTrue(Seo::watchesOption('wpseo_taxonomy_meta'));
        $this->assertTrue(Seo::watchesOption('rank-math-options-titles'));
        $this->assertTrue(Seo::watchesOption('autodescription-site-settings'));
        $this->assertFalse(Seo::watchesOption('posts_per_page'));

        $this->assertTrue(Seo::watchesPostMeta('_yoast_wpseo_metadesc'));
        $this->assertTrue(Seo::watchesPostMeta('rank_math_robots'));
        $this->assertTrue(Seo::watchesPostMeta('rank_math_description'));
        $this->assertTrue(Seo::watchesPostMeta('_genesis_description'));
        $this->assertTrue(Seo::watchesPostMeta('_genesis_noindex'));
        $this->assertFalse(Seo::watchesPostMeta('_stock'));

        $this->assertTrue(Seo::watchesTermMeta('rank_math_robots'));
        $this->assertTrue(Seo::watchesTermMeta('autodescription-term-settings'));
        $this->assertFalse(Seo::watchesTermMeta('thumbnail_id'));
    }
}

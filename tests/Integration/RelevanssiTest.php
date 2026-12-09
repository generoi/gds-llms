<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Search\RelevanssiProvider;
use GeneroWP\Llms\Search\WooCommerceProvider;
use WP_Post;
use WP_Query;
use WP_UnitTestCase;

/**
 * Against a fake Relevanssi (tests/stubs/relevanssi.php), in processes of its
 * own: defining relevanssi_do_query() would make Relevanssi look active to
 * every later test.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class RelevanssiTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        require_once dirname(__DIR__).'/stubs/relevanssi.php';
        $this->set_permalink_structure('/%postname%/');
        unset($GLOBALS['relevanssi_do_query'], $GLOBALS['relevanssi_do_excerpt']);
    }

    public function test_endpoint_auto_selects_relevanssi_provider_when_active(): void
    {
        $this->assertInstanceOf(RelevanssiProvider::class, Search::provider());
    }

    public function test_keyword_search_runs_through_relevanssi_with_filters_and_excerpts(): void
    {
        $post = self::factory()->post->create_and_get([
            'post_title' => 'Silverstone Autonostin',
            'post_excerpt' => '',
            'post_content' => '<p>Body not rendered.</p>',
        ]);
        $cat = self::factory()->category->create(['slug' => 'lifts']);
        wp_set_post_categories($post->ID, [$cat]);

        $captured = null;
        $GLOBALS['relevanssi_do_query'] = function (WP_Query $query) use ($post, &$captured) {
            $captured = $query->query_vars;
            $matched = clone $post;
            $matched->relevanssi_excerpt = '<mark>Autonostin</mark> 4000 kg korjaamokäyttöön.';
            $matched->relevance_score = 42.5;
            $query->posts = [$matched];
            $query->found_posts = 1;
            $query->post_count = 1;

            return $query->posts;
        };

        $response = (new Search)->response('autonostin', '', ['category' => 'lifts']);

        $this->assertSame(200, $response['status']);
        $this->assertIsArray($captured);
        $this->assertSame('autonostin', $captured['s']);
        $this->assertSame('lifts', $captured['tax_query'][0]['terms'][0]);
        $this->assertStringContainsString('Autonostin 4000 kg korjaamokäyttöön.', $response['body']);
        $this->assertStringNotContainsString('<mark>', $response['body']);
        $this->assertSame(42.5, $response['response']->results[0]->score);
    }

    public function test_relevanssi_do_excerpt_is_used_when_post_has_no_inline_excerpt(): void
    {
        $post = self::factory()->post->create_and_get([
            'post_title' => 'Industrial Pump',
            'post_excerpt' => '',
            'post_content' => '<p>Full body.</p>',
        ]);

        $GLOBALS['relevanssi_do_query'] = function (WP_Query $query) use ($post) {
            $query->posts = [$post];
            $query->found_posts = 1;
            $query->post_count = 1;

            return $query->posts;
        };
        $GLOBALS['relevanssi_do_excerpt'] = fn (WP_Post $p, string $q) => "Matched <strong>{$q}</strong> from PDF index.";

        $response = (new Search)->response('pump');

        $this->assertStringContainsString('Matched pump from PDF index.', $response['body']);
    }

    public function test_filter_only_query_falls_back_to_wp_query_without_calling_relevanssi(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Contact']);
        $called = false;
        $GLOBALS['relevanssi_do_query'] = function () use (&$called) {
            $called = true;

            return [];
        };

        $response = (new Search)->response('', '', ['type' => 'page']);

        $this->assertFalse($called);
        $this->assertSame(200, $response['status']);
        $this->assertSame([$page], wp_list_pluck($response['posts'], 'ID'));
    }

    /**
     * Relevanssi's `relevanssi_populate_array()` caches rows from `$wpdb->get_results()`
     * as `stdClass` (with string IDs), and Relevanssi Premium can also emit synthetic
     * `stdClass` entries for users, terms and post type archives.
     */
    public function test_stdclass_post_rows_from_relevanssi_are_hydrated_and_synthetic_rows_skipped(): void
    {
        $post = self::factory()->post->create_and_get([
            'post_title' => 'Polpa',
            'post_excerpt' => '',
            'post_content' => '<p>Finely chopped Italian tomatoes.</p>',
        ]);

        $rawRow = (object) $post->to_array();
        $rawRow->ID = (string) $post->ID;
        $rawRow->relevanssi_excerpt = '<mark>Tomatoes</mark> from Parma.';
        $rawRow->relevance_score = 19.25;

        $syntheticTerm = (object) [
            'ID' => -1,
            'term_id' => 5,
            'post_type' => 'category',
            'post_title' => 'Tomatoes',
            'post_status' => 'publish',
        ];
        $syntheticUser = (object) [
            'ID' => 7,
            'user_id' => 7,
            'post_type' => 'user',
            'post_title' => 'Chef',
            'post_status' => 'publish',
        ];

        $GLOBALS['relevanssi_do_query'] = function (WP_Query $query) use ($rawRow, $syntheticTerm, $syntheticUser) {
            $query->posts = [$rawRow, $syntheticTerm, $syntheticUser];
            $query->found_posts = 3;
            $query->post_count = 3;

            return $query->posts;
        };

        $response = (new Search)->response('tomato');

        $this->assertSame(200, $response['status']);
        $this->assertSame([$post->ID], wp_list_pluck($response['posts'], 'ID'));
        $this->assertStringContainsString('[Polpa]('.get_permalink($post).')', $response['body']);
        $this->assertStringContainsString('1 result.', $response['body']);
        $this->assertStringContainsString('Tomatoes from Parma.', $response['body']);
        $this->assertSame(19.25, $response['response']->results[0]->score);
        $this->assertStringNotContainsString('Chef', $response['body']);
    }

    public function test_relevanssi_forces_polylang_all_languages_on_and_woocommerce_provider_hydrates_stdclass(): void
    {
        register_post_type('product', ['public' => true, 'exclude_from_search' => false, 'label' => 'Products']);
        $product = self::factory()->post->create_and_get([
            'post_type' => 'product',
            'post_title' => 'Hydraulic Lift',
            'post_excerpt' => '',
        ]);

        $rawRow = (object) $product->to_array();
        $rawRow->ID = (string) $product->ID;
        $rawRow->relevanssi_excerpt = 'Using &lt;strong&gt;steel&lt;/strong&gt; frame.';

        $seenOption = null;
        $GLOBALS['relevanssi_do_query'] = function (WP_Query $query) use ($rawRow, &$seenOption) {
            $seenOption = get_option('relevanssi_polylang_all_languages');
            $query->posts = [$rawRow];
            $query->found_posts = 1;
            $query->post_count = 1;

            return $query->posts;
        };

        update_option('relevanssi_polylang_all_languages', 'off');
        $provider = new WooCommerceProvider(useRelevanssi: true);
        $response = (new Search)->handle(['q' => 'lift'], $provider);

        $this->assertSame('on', $seenOption);
        $this->assertSame('off', get_option('relevanssi_polylang_all_languages'));
        $this->assertSame([$product->ID], wp_list_pluck($response['posts'], 'ID'));
        $this->assertStringContainsString('Using <strong>steel</strong> frame.', $response['body']);
    }
}

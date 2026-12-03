<?php

namespace GeneroWP\Llms\Tests\Plugins;

use GeneroWP\Llms\Integrations\Relevanssi;
use GeneroWP\Llms\Search\Endpoint as Search;
use GeneroWP\Llms\Search\RelevanssiProvider;

class RelevanssiPluginTest extends PluginTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        $this->requireRealPlugin(
            function_exists('relevanssi_do_query') && function_exists('relevanssi_index_doc'),
            'Relevanssi',
        );

        $this->set_permalink_structure('/%postname%/');
        update_option('relevanssi_index_post_types', ['post', 'page']);
        update_option('relevanssi_excerpts', 'on');
    }

    public function test_real_relevanssi_indexes_and_serves_search_results(): void
    {
        $this->assertTrue(Relevanssi::isActive());
        $this->assertInstanceOf(RelevanssiProvider::class, Search::provider());

        $matching = self::factory()->post->create_and_get([
            'post_title' => 'Hydraulic Lift',
            'post_content' => '<p>Heavy-duty hydraulic workshop lift rated for 4000 kg vehicles.</p>',
        ]);
        $other = self::factory()->post->create_and_get([
            'post_title' => 'Office Chair',
            'post_content' => '<p>Ergonomic mesh desk chair.</p>',
        ]);

        relevanssi_index_doc($matching->ID, true, '', true);
        relevanssi_index_doc($other->ID, true, '', true);

        $response = (new Search)->response('hydraulic');

        $this->assertSame(200, $response['status']);
        $this->assertSame([$matching->ID], wp_list_pluck($response['posts'], 'ID'));
        $this->assertStringContainsString('[Hydraulic Lift]('.get_permalink($matching).')', $response['body']);
        $this->assertStringNotContainsString('Office Chair', $response['body']);
    }
}

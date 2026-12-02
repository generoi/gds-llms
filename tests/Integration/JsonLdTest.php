<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\LlmsTxt\Document;
use GeneroWP\Llms\Markdown\Converter;
use WP_UnitTestCase;

/**
 * Run in their own process: the Yoast stub, once loaded, is there for good.
 *
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class JsonLdTest extends WP_UnitTestCase
{
    private const ORGANIZATION = ['@type' => 'Organization', '@id' => 'https://example.com/#organization', 'name' => 'Acme'];

    public function set_up(): void
    {
        parent::set_up();
        require_once dirname(__DIR__).'/stubs/yoast.php';
    }

    /**
     * @param  array<mixed>  $block
     */
    private function page(array $block): string
    {
        return (new Converter('https://example.com/a/'))->page('<html><head><title>T</title><script type="application/ld+json">'.wp_json_encode($block, JSON_UNESCAPED_SLASHES).'</script></head><body><main><p>Body</p></main></body></html>');
    }

    /**
     * @return array<mixed>
     */
    private function graph(): array
    {
        return ['@context' => 'https://schema.org', '@graph' => [
            ['@type' => 'WebPage', '@id' => 'https://example.com/a/'],
            ['@type' => 'ImageObject', '@id' => '#image'],
            ['@type' => 'BreadcrumbList', 'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Soup'],
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => 'https://example.com/'],
            ]],
            ['@type' => 'WebSite', 'potentialAction' => [['@type' => 'SearchAction']]],
            ['@type' => 'SearchAction'],
            self::ORGANIZATION,
            ['@type' => 'Organization', '@id' => 'https://example.com/#supplier', 'name' => 'Supplier'],
            ['@type' => 'Recipe', 'name' => 'Soup', 'image' => ['@type' => 'ImageObject', 'url' => 'https://example.com/soup.jpg']],
            ['@type' => ['WebPage', 'FAQPage'], 'name' => 'Questions'],
        ]];
    }

    public function test_a_page_keeps_only_its_own_entities(): void
    {
        $GLOBALS['yoast_home_schema'] = ['@graph' => [self::ORGANIZATION]];

        $markdown = $this->page($this->graph());

        $this->assertStringContainsString('breadcrumb: [{"name":"Home","url":"https://example.com/"},{"name":"Soup"}]', $markdown);
        $this->assertStringEndsWith('```json'."\n".'{"@context":"https://schema.org","@graph":[{"@type":"Organization","@id":"https://example.com/#supplier","name":"Supplier"},{"@type":"Recipe","name":"Soup","image":{"@type":"ImageObject","url":"https://example.com/soup.jpg"}},{"@type":["WebPage","FAQPage"],"name":"Questions"}]}'."\n```\n", $markdown);
    }

    public function test_pages_keep_their_organization_when_llms_txt_has_none(): void
    {
        $this->assertStringContainsString('"name":"Acme"', $this->page($this->graph()));
        $this->assertStringNotContainsString('```json', (new Document)->build(''));
    }

    public function test_llms_txt_carries_the_organization_once(): void
    {
        $GLOBALS['yoast_home_schema'] = ['@graph' => [['@type' => 'WebSite'], self::ORGANIZATION]];

        $text = (new Document)->build('');

        $this->assertSame(1, substr_count($text, '```json'."\n".'{"@context":"https://schema.org","@type":"Organization","@id":"https://example.com/#organization","name":"Acme"}'."\n```"));
    }

    public function test_a_wrapper_leaves_its_inline_main_entity(): void
    {
        $markdown = $this->page(['@context' => 'https://schema.org', '@type' => 'WebPage', 'mainEntity' => ['@type' => 'Event', 'name' => 'Fair']]);

        $this->assertStringEndsWith("```json\n{\"@context\":\"https://schema.org\",\"@type\":\"Event\",\"name\":\"Fair\"}\n```\n", $markdown);
    }

    public function test_a_page_of_wrappers_only_has_no_block(): void
    {
        $this->assertStringEndsWith("Body\n", $this->page(['@context' => 'https://schema.org', '@graph' => [['@type' => 'WebPage'], ['@type' => 'WebSite']]]));
    }

    public function test_a_site_drops_nodes_by_type(): void
    {
        add_filter('gds/llms/json_ld_nodes', fn (array $nodes) => array_filter(
            $nodes,
            fn (array $node) => ! in_array('Recipe', (array) ($node['@type'] ?? []), true),
        ));

        $markdown = $this->page($this->graph());

        $this->assertStringNotContainsString('"@type":"Recipe"', $markdown);
        $this->assertStringContainsString('"@graph":[{"@type":"Organization"', $markdown);
        $this->assertStringContainsString('"@type":["WebPage","FAQPage"]', $markdown);
        $this->assertStringEndsWith("Body\n", $this->page(['@context' => 'https://schema.org', '@type' => 'Recipe', 'name' => 'Soup']));
    }

    public function test_each_part_has_a_filter(): void
    {
        $GLOBALS['yoast_home_schema'] = ['@graph' => [self::ORGANIZATION]];
        add_filter('gds/llms/json_ld_dropped_types', '__return_empty_array');
        add_filter('gds/llms/breadcrumb', '__return_empty_array');
        add_filter('gds/llms_txt/organization', '__return_empty_array');

        $markdown = $this->page($this->graph());

        $this->assertStringNotContainsString('breadcrumb:', $markdown);
        $this->assertStringContainsString('"@type":"WebSite"', $markdown);
        $this->assertStringContainsString('"@type":"BreadcrumbList"', $markdown);
        $this->assertStringContainsString('"name":"Acme"', $markdown);
        $this->assertStringNotContainsString('```json', (new Document)->build(''));
    }
}

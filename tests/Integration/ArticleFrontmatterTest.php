<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Converter;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_UnitTestCase;

class ArticleFrontmatterTest extends WP_UnitTestCase
{
    public function test_the_facts_come_from_the_schema_article(): void
    {
        $graph = wp_json_encode(['@graph' => [
            [
                '@type' => ['Article', 'NewsArticle'],
                'datePublished' => '2026-10-01T08:00:00+00:00',
                'author' => [['@id' => '#jane'], ['@type' => 'Person', 'name' => 'John Doe']],
                'articleSection' => ['Pumps'],
                'keywords' => 'steel, water',
                'isAccessibleForFree' => false,
            ],
            ['@type' => 'Person', '@id' => '#jane', 'name' => 'Jane Doe'],
        ]]);
        add_filter('gds/llms/frontmatter', fn (array $fields) => $fields + ['publisher' => 'Acme']);

        $markdown = (new Converter('https://example.com/a/'))->page('<html><head><title>T</title><script type="application/ld+json">'.$graph.'</script></head><body><main><p>Body</p></main></body></html>');

        $this->assertStringContainsString(implode("\n", [
            'published: "2026-10-01T08:00:00+00:00"',
            'author: ["Jane Doe","John Doe"]',
            'categories: ["Pumps"]',
            'tags: ["steel","water"]',
            'paywalled: true',
            'publisher: "Acme"',
        ]), $markdown);
    }

    public function test_a_paywall_on_the_webpage_marks_it_paywalled(): void
    {
        $graph = wp_json_encode(['@graph' => [
            ['@type' => 'Article', 'headline' => 'T'],
            ['@type' => 'WebPage', '@id' => 'https://example.com/a/', 'isAccessibleForFree' => false],
        ]]);
        $free = wp_json_encode(['@graph' => [
            ['@type' => 'WebPage', '@id' => 'https://example.com/b/'],
        ]]);

        $markdown = (new Converter('https://example.com/a/'))->page('<html><head><title>T</title><script type="application/ld+json">'.$graph.'</script></head><body><main><p>Body</p></main></body></html>');
        $other = (new Converter('https://example.com/b/'))->page('<html><head><title>T</title><script type="application/ld+json">'.$free.'</script></head><body><main><p>Body</p></main></body></html>');

        $this->assertStringContainsString('paywalled: true', $markdown);
        $this->assertStringNotContainsString('paywalled', $other);
    }

    public function test_without_a_schema_article_the_facts_come_from_wordpress(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $author = self::factory()->user->create(['display_name' => 'Jane Doe']);
        $post = self::factory()->post->create(['post_author' => $author, 'post_date' => '2026-10-01 08:00:00']);
        wp_set_object_terms($post, [self::factory()->category->create(['name' => 'Pumps & valves'])], 'category');
        wp_set_object_terms($post, ['steel'], 'post_tag');
        $page = self::factory()->post->create(['post_type' => 'page', 'post_author' => $author]);
        $endpoint = new Markdown;

        $this->go_to(get_permalink($post));
        $markdown = $endpoint->markdown($endpoint->source());
        $this->go_to(get_permalink($page));
        $other = $endpoint->markdown($endpoint->source());

        $this->assertStringContainsString('published: "2026-10-01T08:00:00+00:00"', $markdown);
        $this->assertStringContainsString('author: ["Jane Doe"]', $markdown);
        $this->assertStringContainsString('categories: ["Pumps & valves"]', $markdown);
        $this->assertStringContainsString('tags: ["steel"]', $markdown);
        $this->assertStringNotContainsString('paywalled', $markdown);
        $this->assertStringNotContainsString('author:', $other);
        $this->assertStringNotContainsString('published:', $other);
    }
}

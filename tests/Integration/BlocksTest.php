<?php

namespace GeneroWP\Llms\Tests\Integration;

use GeneroWP\Llms\Markdown\Blocks;
use GeneroWP\Llms\Markdown\ContentSource;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

class BlocksTest extends WP_UnitTestCase
{
    /** @var array<string, mixed> */
    protected array $server;

    /** @var string[] */
    protected array $registeredBlocks = [];

    public function set_up(): void
    {
        parent::set_up();

        $this->server = $_SERVER;
        $this->set_permalink_structure('/%postname%/');
    }

    public function tear_down(): void
    {
        remove_filter('pre_render_block', [Blocks::class, 'skipExcluded'], Blocks::PRIORITY);

        $registry = WP_Block_Type_Registry::get_instance();
        foreach ($this->registeredBlocks as $name) {
            if ($registry->is_registered($name)) {
                $registry->unregister($name);
            }
        }
        $this->registeredBlocks = [];

        $_SERVER = $this->server;

        parent::tear_down();
    }

    /**
     * @param  array<string, mixed>  $args
     */
    protected function registerBlock(string $name, array $args): void
    {
        register_block_type($name, $args);
        $this->registeredBlocks[] = $name;
    }

    public function test_block_with_supports_llms_false_is_skipped_in_markdown_and_rendered_in_html(): void
    {
        $renders = 0;
        $this->registerBlock('test/share', [
            'supports' => ['llms' => false],
            'render_callback' => function () use (&$renders): string {
                $renders++;

                return '<div class="share"><a href="/share/">Share this</a></div>';
            },
        ]);
        $this->registerBlock('test/included', [
            'supports' => ['llms' => true],
            'render_callback' => fn (): string => '<p>Included block</p>',
        ]);
        $this->registerBlock('test/default', [
            'render_callback' => fn (): string => '<p>Default block</p>',
        ]);

        $content = '<!-- wp:test/share /--><!-- wp:test/included /--><!-- wp:test/default /-->';
        $post = self::factory()->post->create_and_get([
            'post_title' => 'Article',
            'post_content' => $content,
        ]);

        $markdown = (new Markdown)->markdown(new ContentSource($post));

        $this->assertSame(0, $renders, 'Excluded block render_callback must not run during markdown generation.');
        $this->assertStringNotContainsString('Share this', $markdown);
        $this->assertStringContainsString('Included block', $markdown);
        $this->assertStringContainsString('Default block', $markdown);

        // Normal HTML rendering after markdown generation is unaffected.
        $html = do_blocks($content);

        $this->assertSame(1, $renders);
        $this->assertStringContainsString('Share this', $html);
        $this->assertStringContainsString('Included block', $html);
        $this->assertStringContainsString('Default block', $html);
    }

    public function test_excluded_blocks_filter_skips_third_party_blocks_in_markdown_only(): void
    {
        $renders = 0;
        $this->registerBlock('vendor/newsletter', [
            'render_callback' => function () use (&$renders): string {
                $renders++;

                return '<div class="newsletter">Subscribe now</div>';
            },
        ]);

        $content = '<!-- wp:paragraph --><p>Body text</p><!-- /wp:paragraph --><!-- wp:vendor/newsletter /-->';
        $post = self::factory()->post->create_and_get([
            'post_title' => 'Article',
            'post_content' => $content,
        ]);

        $filter = fn (array $blocks): array => [...$blocks, 'vendor/newsletter'];
        add_filter('gds/llms/excluded_blocks', $filter);

        $markdown = (new Markdown)->markdown(new ContentSource($post));
        $html = do_blocks($content);

        remove_filter('gds/llms/excluded_blocks', $filter);

        $this->assertStringContainsString('Body text', $markdown);
        $this->assertStringNotContainsString('Subscribe now', $markdown);
        $this->assertSame(1, $renders, 'render_callback runs only for HTML, not markdown.');
        $this->assertStringContainsString('Subscribe now', $html);
    }

    /**
     * In page mode, Endpoint::register() hooks pre_render_block for markdown
     * requests so template blocks are skipped before rendering, while HTML
     * requests never register the hook.
     */
    public function test_endpoint_registers_block_exclusion_for_markdown_requests_only(): void
    {
        $renders = 0;
        $this->registerBlock('test/chrome', [
            'supports' => ['llms' => false],
            'render_callback' => function () use (&$renders): string {
                $renders++;

                return '<p>Interactive widget</p>';
            },
        ]);

        $content = '<!-- wp:test/chrome /--><!-- wp:paragraph --><p>Main text</p><!-- /wp:paragraph -->';

        // HTML request: hook is not registered, block renders normally.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/about/';
        (new Markdown)->register();

        $this->assertFalse(has_filter('pre_render_block', [Blocks::class, 'skipExcluded']));
        $html = do_blocks($content);
        $this->assertSame(1, $renders);
        $this->assertStringContainsString('Interactive widget', $html);

        // Markdown request: hook is registered, block is skipped before render_callback.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/about/md/';
        (new Markdown)->register();

        $this->assertNotFalse(has_filter('pre_render_block', [Blocks::class, 'skipExcluded']));
        $pageModeHtml = do_blocks($content);
        $this->assertSame(1, $renders, 'Excluded block must not render during a markdown request.');
        $this->assertStringNotContainsString('Interactive widget', $pageModeHtml);
        $this->assertStringContainsString('Main text', $pageModeHtml);
    }

    public function test_existing_pre_render_block_short_circuit_is_preserved(): void
    {
        $this->registerBlock('test/share', [
            'supports' => ['llms' => false],
            'render_callback' => fn (): string => '<p>Default</p>',
        ]);

        $override = fn (?string $preRender): string => '<p>Custom override</p>';
        add_filter('pre_render_block', $override);

        $rendered = Blocks::whileRendering(fn (): string => do_blocks('<!-- wp:test/share /-->'));

        remove_filter('pre_render_block', $override);

        $this->assertSame('<p>Custom override</p>', $rendered);
    }
}

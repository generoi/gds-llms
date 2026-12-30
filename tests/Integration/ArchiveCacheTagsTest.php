<?php

namespace GeneroWP\Llms\Tests\Integration;

use Genero\Sage\CacheTags\Tags\CoreTags;
use GeneroWP\Llms\Markdown\ArchiveSource;
use GeneroWP\Llms\Markdown\Endpoint as Markdown;
use WP_UnitTestCase;

class ArchiveCacheTagsTest extends WP_UnitTestCase
{
    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        // The real one, in a site that has it.
        if (! class_exists(CoreTags::class)) {
            require_once dirname(__DIR__).'/stubs/sage-cachetags.php';
        }
    }

    /**
     * @param  array<mixed>  $tags
     * @return string[]
     */
    protected function flatten(array $tags): array
    {
        $flat = [];
        array_walk_recursive($tags, static function ($tag) use (&$flat): void {
            if (is_string($tag) || $tag instanceof \Stringable) {
                $flat[] = (string) $tag;
            }
        });

        return $flat;
    }

    public function test_date_archive_tags_posts_and_archive_without_throwing(): void
    {
        $this->set_permalink_structure('/%postname%/');
        flush_rewrite_rules();
        update_option('posts_per_page', 1);

        $first = self::factory()->post->create(['post_date' => '2024-03-01 10:00:00']);
        $second = self::factory()->post->create(['post_date' => '2024-06-01 10:00:00']);

        $this->go_to(get_year_link(2024).'page/2/');

        $this->assertTrue(is_date());
        $this->assertNull(get_queried_object());

        $source = (new Markdown)->source();
        $this->assertInstanceOf(ArchiveSource::class, $source);

        $tags = $this->flatten($source->cacheTags());

        $this->assertContains('post:'.$first, $tags);
        $this->assertNotContains('post:'.$second, $tags);
        $this->assertContains('archive:post', $tags);
    }

    public function test_author_archive_tags_user_posts_and_archive_without_throwing(): void
    {
        $this->set_permalink_structure('/%postname%/');
        flush_rewrite_rules();

        $authorId = self::factory()->user->create(['role' => 'author']);
        $postId = self::factory()->post->create(['post_author' => $authorId]);

        $this->go_to(get_author_posts_url($authorId));

        $this->assertTrue(is_author());
        $this->assertInstanceOf(\WP_User::class, get_queried_object());

        $source = (new Markdown)->source();
        $this->assertInstanceOf(ArchiveSource::class, $source);

        $tags = $this->flatten($source->cacheTags());

        $this->assertContains('post:'.$postId, $tags);
        $this->assertContains('user:'.$authorId, $tags);
        $this->assertContains('archive:post', $tags);
    }

    public function test_home_archive_with_posts_on_front_tags_posts_and_archive(): void
    {
        $this->set_permalink_structure('/%postname%/');
        update_option('show_on_front', 'posts');
        update_option('page_for_posts', 0);

        $postId = self::factory()->post->create(['post_title' => 'Front listing post']);

        $this->go_to(home_url('/'));

        $this->assertTrue(is_home());
        $this->assertNull(get_queried_object());

        $source = (new Markdown)->source();
        $this->assertInstanceOf(ArchiveSource::class, $source);

        $tags = $this->flatten($source->cacheTags());

        $this->assertContains('post:'.$postId, $tags);
        $this->assertContains('archive:post', $tags);
    }

    public function test_static_posts_page_tags_page_posts_and_archive(): void
    {
        $this->set_permalink_structure('/%postname%/');
        $pageId = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'News']);
        $postId = self::factory()->post->create(['post_title' => 'Article']);
        update_option('show_on_front', 'page');
        update_option('page_for_posts', $pageId);

        $this->go_to(get_permalink($pageId));

        $this->assertTrue(is_home());
        $this->assertInstanceOf(\WP_Post::class, get_queried_object());

        $source = (new Markdown)->source();
        $this->assertInstanceOf(ArchiveSource::class, $source);

        $tags = $this->flatten($source->cacheTags());

        $this->assertContains('post:'.$pageId, $tags);
        $this->assertContains('post:'.$postId, $tags);
        $this->assertContains('archive:post', $tags);
    }

    public function test_term_archive_tags_posts_term_and_taxonomy(): void
    {
        $this->set_permalink_structure('/%postname%/');
        create_initial_taxonomies();
        flush_rewrite_rules();

        $categoryId = self::factory()->category->create(['name' => 'Updates']);
        $postId = self::factory()->post->create(['post_category' => [$categoryId]]);

        $this->go_to(get_category_link($categoryId));

        $this->assertTrue(is_category());
        $this->assertInstanceOf(\WP_Term::class, get_queried_object());

        $source = (new Markdown)->source();
        $this->assertInstanceOf(ArchiveSource::class, $source);

        $tags = $this->flatten($source->cacheTags());

        $this->assertContains('post:'.$postId, $tags);
        $this->assertContains('term:'.$categoryId, $tags);
        $this->assertContains('term:'.$categoryId.':full', $tags);
        $this->assertContains('taxonomy:category', $tags);
    }

    public function test_post_type_archive_tags_posts_and_post_type_archive(): void
    {
        $this->set_permalink_structure('/%postname%/');
        register_post_type('book', ['public' => true, 'has_archive' => true, 'label' => 'Books']);
        flush_rewrite_rules();

        try {
            $bookId = self::factory()->post->create(['post_type' => 'book', 'post_title' => 'Handbook']);

            $this->go_to((string) get_post_type_archive_link('book'));

            $this->assertTrue(is_post_type_archive('book'));
            $this->assertInstanceOf(\WP_Post_Type::class, get_queried_object());

            $source = (new Markdown)->source();
            $this->assertInstanceOf(ArchiveSource::class, $source);

            $tags = $this->flatten($source->cacheTags());

            $this->assertContains('post:'.$bookId, $tags);
            $this->assertContains('archive:book', $tags);
        } finally {
            unregister_post_type('book');
        }
    }
}

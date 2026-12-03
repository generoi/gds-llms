<?php

namespace GeneroWP\Llms\Seo;

use WP_Post;
use WP_Term;

class YoastProvider extends AbstractProvider
{
    public const META_PREFIX = '_yoast_wpseo_';

    public function isActive(): bool
    {
        return function_exists('YoastSEO');
    }

    public function register(): void
    {
        add_action('admin_init', [$this, 'disableLlmsTxt']);
    }

    /**
     * The meta description an editor set in Yoast, '' without one, or null when
     * Yoast keeps the post out of search -- content excluded from search should
     * not be advertised to models either.
     *
     * for_post() is false only without an indexable (an excluded type or
     * status); a noindexed post has one, and its indexable says so whether set
     * on the post or by its post type's default.
     */
    public function description(int $postId): ?string
    {
        if (! $this->isActive()) {
            return '';
        }

        $meta = YoastSEO()->meta->for_post($postId);

        if (! is_object($meta) || $this->isMetaNoindex($meta)) {
            return null;
        }

        return empty($meta->description) ? '' : (string) $meta->description;
    }

    /**
     * The meta description an editor wrote on the post itself, its variables
     * replaced; '' without one. Not the post type's template, which would
     * describe it from its content.
     */
    public function postDescription(WP_Post $post): string
    {
        if (! $this->isActive()) {
            return '';
        }

        $description = (string) get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);

        return $description !== '' ? (string) wpseo_replace_vars($description, $post) : '';
    }

    public function homeDescription(): string
    {
        return $this->head()['description'] ?? '';
    }

    public function sitemapUrl(): string
    {
        return $this->isActive() ? home_url('/sitemap_index.xml') : '';
    }

    /**
     * Whether a post or term is set to noindex, on itself or by the default
     * for its type or taxonomy.
     */
    public function isNoindex(WP_Post|WP_Term $object): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        $meta = $object instanceof WP_Post
            ? YoastSEO()->meta->for_post($object->ID)
            : YoastSEO()->meta->for_term($object->term_id);

        return is_object($meta) && $this->isMetaNoindex($meta);
    }

    /**
     * Whether an indexable is set to noindex on itself or by its post type or
     * taxonomy default, ignoring site-wide `blog_public = 0` (which Yoast
     * applies to `$meta->robots` via `wpseo_robots_array`).
     */
    protected function isMetaNoindex(object $meta): bool
    {
        // Read `$meta->indexable` directly rather than via `??` or `isset()`:
        // Yoast's Meta::__isset() only checks presentation properties, whereas
        // Meta::__get() falls back to context->indexable.
        $indexable = $meta->indexable;

        if (! $indexable) {
            return false;
        }

        if (! YoastSEO()->helpers->robots->is_indexable($indexable)) {
            return true;
        }

        return $indexable->is_robots_noindex === null
            && $indexable->object_type === 'post'
            && get_post_status((int) $indexable->object_id) === 'private';
    }

    /**
     * What Yoast would print in a post's `<head>`, or without a post in the
     * home page's, or null without Yoast: title, description, first Open Graph
     * image and schema graph.
     *
     * @return array{title: string, description: string, image: string, schema: array<mixed>}|null
     */
    public function head(?WP_Post $post = null): ?array
    {
        $meta = false;

        if ($this->isActive()) {
            $meta = $post ? YoastSEO()->meta->for_post($post->ID) : YoastSEO()->meta->for_home_page();
        }

        if (! $meta) {
            return null;
        }

        $images = $meta->open_graph_images;

        return [
            'title' => (string) ($meta->title ?: ''),
            'description' => (string) ($meta->description ?: ''),
            'image' => $images ? (string) (reset($images)['url'] ?? '') : '',
            'schema' => (array) $meta->schema,
        ];
    }

    /**
     * Yoast's description templates, noindex defaults and per-term settings.
     */
    public function watchedOptions(): array
    {
        return ['wpseo_titles', 'wpseo_taxonomy_meta'];
    }

    /**
     * Yoast's description, noindex and primary term meta all share this prefix.
     */
    public function watchesPostMeta(string $key): bool
    {
        return str_starts_with($key, self::META_PREFIX);
    }

    /**
     * Keep Yoast's own llms.txt switched off.
     *
     * Not just tidiness: nginx resolves `try_files $uri` before reaching
     * index.php, so a physical `web/llms.txt` would shadow the rewrite rule and
     * silently serve Yoast's version instead. Flipping the option also makes Yoast
     * unschedule its cron and delete its own file, since its option watcher
     * listens on `update_option_wpseo`. Admin only, where get_home_path()
     * resolves correctly and Yoast can therefore find the file it wrote.
     */
    public function disableLlmsTxt(): void
    {
        if (! $this->isActive() || Seo::handlesLlmsTxt()) {
            return;
        }

        $options = YoastSEO()->helpers->options;

        if ($options->get('enable_llms_txt') === true) {
            $options->set('enable_llms_txt', false);
        }
    }
}

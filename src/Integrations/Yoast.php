<?php

namespace GeneroWP\Llms\Integrations;

use WP_Post;
use WP_Term;

class Yoast
{
    public static function register(): void
    {
        add_filter('gds/llms/search_result_description', [self::class, 'searchDescription'], 10, 2);
    }

    public static function searchDescription(string $description, WP_Post $post): string
    {
        return $description !== '' ? $description : self::postDescription($post);
    }

    public static function isActive(): bool
    {
        return function_exists('YoastSEO');
    }

    /**
     * The meta description an editor set in Yoast, '' without one, or null when
     * Yoast keeps the post out of search -- content excluded from search should
     * not be advertised to models either.
     *
     * for_post() is false only without an indexable (an excluded type or
     * status); a noindexed post has one, and says so in its robots value,
     * whether set on the post or by its post type's default.
     */
    public static function description(int $postId): ?string
    {
        if (! self::isActive()) {
            return '';
        }

        $meta = YoastSEO()->meta->for_post($postId);

        if ($meta === false || ($meta->robots['index'] ?? '') === 'noindex') {
            return null;
        }

        return empty($meta->description) ? '' : (string) $meta->description;
    }

    /**
     * The meta description an editor wrote on the post itself, its variables
     * replaced; '' without one. Not the post type's template, which would
     * describe it from its content.
     */
    public static function postDescription(WP_Post $post): string
    {
        if (! self::isActive()) {
            return '';
        }

        $description = (string) get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);

        return $description !== '' && function_exists('wpseo_replace_vars') ? (string) wpseo_replace_vars($description, $post) : $description;
    }

    /**
     * Whether a post or term is set to noindex, on itself or by the default
     * for its type or taxonomy.
     */
    public static function isNoindex(WP_Post|WP_Term $object): bool
    {
        if (! self::isActive()) {
            return false;
        }

        $meta = $object instanceof WP_Post
            ? YoastSEO()->meta->for_post($object->ID)
            : YoastSEO()->meta->for_term($object->term_id);

        return $meta && ($meta->robots['index'] ?? '') === 'noindex';
    }

    /**
     * What Yoast would print in a post's `<head>`, or without a post in the
     * home page's, or null without Yoast: title, description, first Open Graph
     * image and schema graph.
     *
     * @return array{title: string, description: string, image: string, schema: array<mixed>}|null
     */
    public static function head(?WP_Post $post = null): ?array
    {
        $meta = false;

        if (self::isActive()) {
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
     * Keep Yoast's own llms.txt switched off.
     *
     * Not just tidiness: nginx resolves `try_files $uri` before reaching
     * index.php, so a physical `web/llms.txt` would shadow the rewrite rule and
     * silently serve Yoast's version instead. Flipping the option also makes Yoast
     * unschedule its cron and delete its own file, since its option watcher
     * listens on `update_option_wpseo`. Admin only, where get_home_path()
     * resolves correctly and Yoast can therefore find the file it wrote.
     */
    public static function disableLlmsTxt(): void
    {
        if (! self::isActive() || RankMath::handlesLlmsTxt()) {
            return;
        }

        $options = YoastSEO()->helpers->options;

        if ($options->get('enable_llms_txt') === true) {
            $options->set('enable_llms_txt', false);
        }
    }
}

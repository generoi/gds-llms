<?php

namespace GeneroWP\Llms\Seo;

use RankMath\Helper;
use WP_Post;
use WP_Term;

class RankMathProvider extends AbstractProvider
{
    public const POST_DESCRIPTION_KEY = 'rank_math_description';

    public const ROBOTS_META_KEY = 'rank_math_robots';

    protected static bool $variablesReady = false;

    public function isActive(): bool
    {
        return class_exists('RankMath', false);
    }

    public function description(int $postId): ?string
    {
        if (! $this->isActive()) {
            return '';
        }

        $post = get_post($postId);
        if (! $post || $this->isNoindex($post)) {
            return null;
        }

        return $this->postDescription($post);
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

        $description = (string) get_post_meta($post->ID, self::POST_DESCRIPTION_KEY, true);

        if ($description === '') {
            return '';
        }

        // Rank Math only sets up its variable replacer on `wp` / `admin_enqueue_scripts`,
        // which never fire on REST requests (like `/wp-json/gds/llms/v1/search`). Ensure
        // the manager is initialized before calling replace_vars(), and avoid crashing
        // when Rank Math's container has no variables manager (e.g. incomplete setup).
        if (function_exists('rank_math')) {
            $variables = rank_math()->variables ?? null;
            if (! is_object($variables)) {
                return $description;
            }
            if (! self::$variablesReady && method_exists($variables, 'setup')) {
                $variables->setup();
                self::$variablesReady = true;
            }
        }

        return (string) Helper::replace_vars($description, $post);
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

        // False: leaving a post out of the sitemap is not noindex.
        return $object instanceof WP_Post
            ? ! Helper::is_post_indexable($object->ID, false)
            : ! Helper::is_term_indexable($object);
    }

    /**
     * Rank Math instantiates RankMath\LLMS\LLMS_Txt only when its `llms-txt`
     * module is switched on, and registers the same `^llms\.txt$` rule. Where it
     * does, llms.txt stands down entirely rather than race it for the rule.
     */
    public function handlesLlmsTxt(): bool
    {
        return class_exists('RankMath\\LLMS\\LLMS_Txt', false);
    }

    public function watchedOptions(): array
    {
        return ['rank-math-options-titles'];
    }

    public function watchesPostMeta(string $key): bool
    {
        return in_array($key, [self::POST_DESCRIPTION_KEY, self::ROBOTS_META_KEY], true);
    }

    public function watchesTermMeta(string $key): bool
    {
        return $key === self::ROBOTS_META_KEY;
    }
}

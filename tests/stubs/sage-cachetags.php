<?php

namespace Genero\Sage\CacheTags\Tags;

use Exception;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_Term;
use WP_User;

/**
 * Minimal fake of generoi/sage-cachetags's CoreTags, matching its
 * queriedObject() exception contract and tag strings so integration tests can
 * exercise ArchiveSource::cacheTags() without pulling Acorn into dev.
 */
class CoreTags
{
    /**
     * @param  int|WP_Post|array<int|WP_Post>|null  $posts
     * @return string[]
     */
    public static function posts(mixed $posts = null): array
    {
        if (is_numeric($posts) || $posts instanceof WP_Post) {
            $posts = [$posts];
        }

        if (! is_array($posts)) {
            return [];
        }

        return array_map(
            static fn ($post): string => 'post:'.($post instanceof WP_Post ? $post->ID : (int) $post),
            $posts,
        );
    }

    /**
     * @param  int|WP_Term|array<int|WP_Term>|null  $terms
     * @return string[]
     */
    public static function terms(mixed $terms = null): array
    {
        if (is_numeric($terms) || $terms instanceof WP_Term) {
            $terms = [$terms];
        }

        if (! is_array($terms)) {
            return [];
        }

        return array_map(
            static fn ($term): string => 'term:'.($term instanceof WP_Term ? $term->term_id : (int) $term),
            $terms,
        );
    }

    /**
     * @param  int|WP_Term|array<int|WP_Term>|null  $terms
     * @return string[]
     */
    public static function termPages(mixed $terms = null): array
    {
        return array_map(static fn (string $tag): string => $tag.':full', self::terms($terms));
    }

    /**
     * @param  int|WP_User|array<int|WP_User>|null  $users
     * @return string[]
     */
    public static function users(mixed $users = null): array
    {
        if (is_numeric($users) || $users instanceof WP_User) {
            $users = [$users];
        }

        if (! is_array($users)) {
            return [];
        }

        return array_map(
            static fn ($user): string => 'user:'.($user instanceof WP_User ? $user->ID : (int) $user),
            $users,
        );
    }

    /**
     * @param  WP_Post|WP_Term|WP_Post_Type|null  $object
     * @return string[]
     */
    public static function queriedObject(mixed $object = null): array
    {
        if ($object === null) {
            $object = \get_queried_object();
        }

        if ($object instanceof WP_Post) {
            return self::posts($object);
        }

        if ($object instanceof WP_Term) {
            return [
                ...self::terms($object),
                ...self::termPages($object),
            ];
        }

        if ($object instanceof WP_Post_Type) {
            return self::archive($object->name);
        }

        throw new Exception('CoreTags::queriedObject received an unexpected object: '.get_debug_type($object));
    }

    /**
     * @return string[]
     */
    public static function query(WP_Query $query): array
    {
        $posts = array_filter($query->posts, static fn ($post): bool => $post instanceof WP_Post);

        return self::posts(array_values($posts));
    }

    /**
     * @param  string|WP_Post_Type|array<string|WP_Post_Type>  $postTypes
     * @return string[]
     */
    public static function archive(mixed $postTypes): array
    {
        if (is_string($postTypes) || is_object($postTypes)) {
            $postTypes = [$postTypes];
        }

        if (! is_array($postTypes)) {
            return [];
        }

        return array_map(
            static fn ($postType): string => 'archive:'.(is_object($postType) ? $postType->name : (string) $postType),
            $postTypes,
        );
    }

    /**
     * @param  string|object|array<string|object>  $taxonomies
     * @return string[]
     */
    public static function taxonomy(mixed $taxonomies): array
    {
        if (is_string($taxonomies) || is_object($taxonomies)) {
            $taxonomies = [$taxonomies];
        }

        if (! is_array($taxonomies)) {
            return [];
        }

        return array_map(
            static fn ($taxonomy): string => 'taxonomy:'.(is_object($taxonomy) ? $taxonomy->name : (string) $taxonomy),
            $taxonomies,
        );
    }
}

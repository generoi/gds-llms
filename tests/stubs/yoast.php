<?php

/**
 * The slice of Yoast SEO's meta and helpers surface that YoastProvider reads:
 * a home page described in Yoast's settings, per-object indexables, and a
 * `robots` array that mirrors Yoast's `Indexing_Controls` forcing `noindex`
 * whenever `blog_public` is `0`.
 */
function YoastSEO(): object
{
    $robotsHelper = new class
    {
        public function is_indexable(object $indexable): bool
        {
            if ($indexable->is_robots_noindex === null) {
                return match ($indexable->object_type) {
                    'post' => ! in_array($indexable->object_sub_type, $GLOBALS['yoast_noindex_post_types'] ?? [], true),
                    'term' => ! in_array($indexable->object_sub_type, $GLOBALS['yoast_noindex_taxonomies'] ?? [], true),
                    default => true,
                };
            }

            return $indexable->is_robots_noindex === false;
        }
    };

    $optionsHelper = new class
    {
        public function get(string $key, mixed $default = null): mixed
        {
            return array_key_exists($key, $GLOBALS['yoast_options'] ?? [])
                ? $GLOBALS['yoast_options'][$key]
                : $default;
        }
    };

    return (object) [
        'helpers' => (object) ['robots' => $robotsHelper, 'options' => $optionsHelper],
        'meta' => new class($robotsHelper)
        {
            public function __construct(private object $robotsHelper) {}

            public function for_home_page(): object
            {
                $meta = $this->meta('Acme, from the homepage settings.');
                $meta->schema = $GLOBALS['yoast_home_schema'] ?? [];

                return $meta;
            }

            public function for_post(int $id): object
            {
                $noindex = in_array($id, $GLOBALS['yoast_noindex'] ?? [], true)
                    ? true
                    : (in_array($id, $GLOBALS['yoast_force_index'] ?? [], true) ? false : null);

                $indexable = (object) [
                    'object_type' => 'post',
                    'object_id' => $id,
                    'object_sub_type' => (string) (get_post_type($id) ?: 'post'),
                    'is_robots_noindex' => $noindex,
                ];

                $description = (string) ($GLOBALS['yoast_post_descriptions'][$id] ?? '');

                return $this->meta($description, $indexable);
            }

            public function for_term(int $id): object
            {
                $noindex = in_array($id, $GLOBALS['yoast_noindex_terms'] ?? [], true)
                    ? true
                    : (in_array($id, $GLOBALS['yoast_force_index_terms'] ?? [], true) ? false : null);

                $term = get_term($id);
                $indexable = (object) [
                    'object_type' => 'term',
                    'object_id' => $id,
                    'object_sub_type' => $term instanceof WP_Term ? $term->taxonomy : '',
                    'is_robots_noindex' => $noindex,
                ];

                return $this->meta('', $indexable);
            }

            private function meta(string $description, ?object $indexable = null): object
            {
                $indexableRobots = $indexable === null || $this->robotsHelper->is_indexable($indexable);
                $sitePublic = (string) get_option('blog_public') !== '0';

                return (object) [
                    'title' => '',
                    'description' => $description,
                    'robots' => ['index' => ($indexableRobots && $sitePublic) ? 'index' : 'noindex'],
                    'open_graph_images' => [],
                    'schema' => [],
                    'indexable' => $indexable,
                ];
            }
        },
    ];
}

function wpseo_replace_vars(string $string, mixed $args): string
{
    return $string;
}

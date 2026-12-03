<?php

/**
 * The slice of Yoast SEO's meta and helper surface that Seo\YoastProvider
 * reads: a home page described in Yoast's settings, per-post descriptions in
 * $GLOBALS['yoast_descriptions'], and posts/terms in $GLOBALS['yoast_noindex']
 * / $GLOBALS['yoast_noindex_terms']. Mirrors Yoast's Indexing_Controls forcing
 * $meta->robots['index'] = 'noindex' when blog_public is 0 while
 * helpers->robots->is_indexable() reflects only per-object/type settings.
 */
function YoastSEO(): object
{
    return (object) [
        'meta' => new class
        {
            public function for_home_page(): object
            {
                $meta = $this->meta('Acme, from the homepage settings.');
                $meta->schema = $GLOBALS['yoast_home_schema'] ?? [];

                return $meta;
            }

            public function for_post(int $id): object
            {
                $noindex = in_array($id, $GLOBALS['yoast_noindex'] ?? [], true);
                $description = (string) ($GLOBALS['yoast_descriptions'][$id] ?? '');

                return $this->meta($description, $noindex, 'post');
            }

            public function for_term(int $id): object
            {
                $noindex = in_array($id, $GLOBALS['yoast_noindex_terms'] ?? [], true);

                return $this->meta('', $noindex, 'term');
            }

            private function meta(string $description, bool $noindex = false, string $objectType = 'home-page'): object
            {
                $siteNoindex = function_exists('get_option') && (string) get_option('blog_public') === '0';

                return (object) [
                    'title' => '',
                    'description' => $description,
                    'indexable' => (object) [
                        'object_type' => $objectType,
                        'is_robots_noindex' => $noindex,
                    ],
                    'robots' => ['index' => ($noindex || $siteNoindex) ? 'noindex' : 'index'],
                    'open_graph_images' => [],
                    'schema' => [],
                ];
            }
        },
        'helpers' => (object) [
            'robots' => new class
            {
                public function is_indexable(object $indexable): bool
                {
                    return $indexable->is_robots_noindex === false;
                }
            },
        ],
    ];
}

function wpseo_replace_vars(string $string, mixed $args): string
{
    return $string;
}

<?php

/**
 * The slice of Yoast SEO's meta surface that Integrations\Yoast reads: a home
 * page described in Yoast's settings, and posts it knows nothing special of
 * but for those in $GLOBALS['yoast_noindex'].
 */
function YoastSEO(): object
{
    return (object) ['meta' => new class
    {
        public function for_home_page(): object
        {
            $meta = $this->meta('Acme, from the homepage settings.');
            $meta->schema = $GLOBALS['yoast_home_schema'] ?? [];

            return $meta;
        }

        public function for_post(int $id): object
        {
            return $this->meta('', in_array($id, $GLOBALS['yoast_noindex'] ?? [], true) ? 'noindex' : 'index');
        }

        public function for_term(int $id): object
        {
            return $this->meta('', in_array($id, $GLOBALS['yoast_noindex_terms'] ?? [], true) ? 'noindex' : 'index');
        }

        private function meta(string $description, string $index = 'index'): object
        {
            return (object) ['title' => '', 'description' => $description, 'robots' => ['index' => $index], 'open_graph_images' => [], 'schema' => []];
        }
    }];
}

function wpseo_replace_vars(string $string, mixed $args): string
{
    return $string;
}

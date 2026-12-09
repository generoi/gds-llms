<?php

/**
 * The slice of FacetWP 4.5 that Integrations\FacetWP calls, with the same
 * shapes: scanned by phpstan, and loaded by FacetWPTest as a fake whose
 * render() output the test sets.
 */
class FacetWP_Display
{
    /** @var array<string, string> */
    public $active_facets = [];

    /** @var array<string, bool> */
    public $active_extras = [];

    /** @var array<string, mixed> */
    public $json = [];
}

class FacetWP_Request
{
    /** @var array<string, mixed> */
    public $url_vars = [];

    /** @var array<string, mixed>|null */
    public $query_vars = null;

    /**
     * FacetWP's real check also takes the main query of an archive; the fake
     * only honours the `facetwp` flag a listing block sets.
     *
     * @param  WP_Query  $query
     * @return bool
     */
    public function is_main_query($query)
    {
        return $query->get('facetwp') === true;
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    public function process_preload_overrides($items)
    {
        return ['facets' => array_values($items['facets'])];
    }

    /**
     * @param  string|false  $template_name
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function process_preload_data($template_name = false, $overrides = [])
    {
        return $overrides;
    }
}

class FacetWP_Renderer
{
    /** @var array<string, mixed> */
    public $output = [];

    /** @var WP_Query|null */
    public $query = null;

    /** @var array<string, mixed>|null */
    public $query_args = null;

    /** @var array<int|string, mixed>|null */
    public $facets = null;

    /** @var array<string, mixed>|null */
    public $http_params = null;

    /** @var array<string, mixed>|null */
    public $template = null;

    /** @var array<string, mixed>|null */
    public $pager_args = null;

    /** @var array<string, mixed>|null */
    public $ajax_params = null;

    /** @var array<string, mixed>|null */
    public $lastParams = null;

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function render($params)
    {
        if (function_exists('apply_filters')) {
            /** @var array<string, mixed> $params */
            $params = apply_filters('facetwp_render_params', $params);
        }

        $this->lastParams = $params;
        $output = $this->output;

        if (function_exists('apply_filters') && isset($output['facets']) && is_array($output['facets'])) {
            foreach ($output['facets'] as $name => $html) {
                $output['facets'][$name] = apply_filters('facetwp_facet_html', $html, ['facet' => ['name' => $name]]);
            }
        }

        return $output;
    }
}

class FacetWP_Helper
{
    /** @var array<string, array<string, mixed>> */
    public $facets = [];

    /**
     * @return mixed
     */
    public function get_setting(string $name, mixed $default = '')
    {
        return $name === 'prefix' ? '_' : $default;
    }

    /**
     * @return array<string, mixed>|false
     */
    public function get_facet_by_name(string $name)
    {
        return $this->facets[$name] ?? false;
    }
}

class FacetWP
{
    public FacetWP_Display $display;

    public FacetWP_Request $request;

    public FacetWP_Renderer $facet;

    public FacetWP_Helper $helper;

    public bool $is_filtered = false;

    public bool $is_modified = false;

    public function __construct()
    {
        $this->display = new FacetWP_Display;
        $this->request = new FacetWP_Request;
        $this->facet = new FacetWP_Renderer;
        $this->helper = new FacetWP_Helper;
    }
}

function FWP(): FacetWP
{
    static $fwp;

    return $fwp ??= new FacetWP;
}

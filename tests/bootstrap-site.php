<?php

/**
 * Runs the tests in a site, against the versions of WordPress and the plugins
 * that it has installed. From the site's root, with its own PHPUnit config:
 *
 *   dir=web/app/plugins/gds-llms/tests
 *   vendor/bin/phpunit --bootstrap $dir/bootstrap-site.php $dir/Integration
 *
 * The tests in tests/Plugins for the plugins the site has are run first, each
 * in a process of its own as in run-plugins.sh. The ones in tests/Isolated use
 * fakes of other plugins, which says nothing about the site's.
 */
$site = dirname(__DIR__, 5);
$vendor = $site.'/vendor';

// Bedrock's config reads these: the tests expect the test domain over plain http.
foreach (['WP_HOME' => 'http://example.org', 'WP_SITEURL' => 'http://example.org/wp'] as $name => $url) {
    putenv($name.'='.$url);
    $_ENV[$name] = $_SERVER[$name] = $url;
}

if (getenv('GDS_LLMS_REAL_PLUGIN') === false) {
    foreach ([
        'yoast' => ['wordpress-seo', 'Yoast'],
        'rank-math' => ['seo-by-rank-math', 'RankMath'],
        'the-seo-framework' => ['autodescription', 'TheSeoFramework'],
        'relevanssi' => ['relevanssi', 'Relevanssi'],
        'woocommerce' => ['woocommerce', 'WooCommerce'],
        'polylang' => ['polylang{,-pro}', 'Polylang'],
        'gravityforms' => ['gravityforms', 'GravityForms'],
        'facetwp' => ['facetwp', 'FacetWP'],
    ] as $plugin => [$dir, $test]) {
        if (! glob($site.'/web/app/plugins/'.$dir, GLOB_BRACE)) {
            continue;
        }
        echo "==> {$plugin}\n";
        passthru(implode(' ', [
            'GDS_LLMS_REAL_PLUGIN='.$plugin,
            escapeshellarg(PHP_BINARY),
            '-d memory_limit=1024M',
            escapeshellarg($vendor.'/bin/phpunit'),
            '--bootstrap '.escapeshellarg(__FILE__),
            escapeshellarg(__DIR__."/Plugins/{$test}PluginTest.php"),
        ]), $exit);
        if ($exit !== 0) {
            exit($exit);
        }
    }
    echo "==> without other plugins\n";
}

(require $vendor.'/autoload.php')->addPsr4('GeneroWP\\Llms\\Tests\\', __DIR__);
require_once $vendor.'/wp-phpunit/wp-phpunit/includes/functions.php';

// Only this plugin and what it needs: not the site's mu-plugins, page-cache
// drop-in (e.g. WP Super Cache defining DONOTCACHEPAGE), nor its theme.
define('WPMU_PLUGIN_DIR', __DIR__.'/no-mu-plugins');
tests_add_filter('enable_loading_advanced_cache_dropin', fn () => false);
tests_add_filter('pre_option_template', fn () => 'none');
tests_add_filter('pre_option_stylesheet', fn () => 'none');

require __DIR__.'/bootstrap.php';

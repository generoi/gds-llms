<?php

/**
 * Integration only: both documents are built from menus, permalinks, the_content
 * and rewrite rules, none of which mean anything against mocks.
 *
 * When GDS_LLMS_REAL_PLUGIN is set (used by tests/run-plugins.sh for
 * tests/Plugins/), the matching real third-party plugin installed in
 * wp-content/plugins/ is loaded into this isolated PHPUnit process before
 * gds-llms boots, so integration tests exercise real plugin internals rather
 * than stubs.
 */
// bootstrap-site.php points this to a site's own.
$vendor ??= dirname(__DIR__).'/vendor';
$autoload = $vendor.'/autoload.php';

if (! file_exists($autoload)) {
    exit("Run `composer install` first.\n");
}

require_once $autoload;

$wpPhpunit = getenv('WP_PHPUNIT__DIR') ?: $vendor.'/wp-phpunit/wp-phpunit';

require_once $wpPhpunit.'/includes/functions.php';

$realPlugin = (string) (getenv('GDS_LLMS_REAL_PLUGIN') ?: '');

// Polylang needs PLL_ADMIN defined to initialize without pre-existing languages.
if ($realPlugin === 'polylang' && ! defined('PLL_ADMIN')) {
    define('PLL_ADMIN', true);
}

// Rank Math skips initializing its modules and variable replacer on a fresh DB
// unless site registration is skipped.
if ($realPlugin === 'rank-math' && ! defined('RANK_MATH_REGISTRATION_SKIP')) {
    define('RANK_MATH_REGISTRATION_SKIP', true);
}

/**
 * Locate an installed plugin file by its `slug/file.php` name.
 *
 * `wp-env` installs plugins listed by `.org` download URL into a directory
 * named after the zip (`wordpress-seo.latest-stable` rather than
 * `wordpress-seo`), while Composer/local mounts use the plain slug.
 */
function gds_llms_plugin_file(string $plugin): ?string
{
    $pluginsDir = dirname(__DIR__, 2);
    [$slug, $file] = explode('/', $plugin, 2);

    foreach ([$slug, $slug.'.latest-stable'] as $dir) {
        $path = $pluginsDir.'/'.$dir.'/'.$file;
        if (file_exists($path)) {
            return $path;
        }
    }

    return null;
}

// wp-env's /var/www/html/wp-config.php ends with `require_once ABSPATH . 'wp-settings.php'`,
// which boots WordPress BEFORE wp-phpunit runs install.php and loads every
// plugin activated in the tests-wordpress DB. Prefer wp-env's dedicated
// wp-tests-config.php (which omits wp-settings.php), and also guard
// active_plugins during bootstrap so each PHPUnit run loads ONLY gds-llms
// (plus the single plugin requested via GDS_LLMS_REAL_PLUGIN).
if (
    ! defined('WP_TESTS_CONFIG_FILE_PATH')
    && getenv('WP_PHPUNIT__TESTS_CONFIG') === '/var/www/html/wp-config.php'
    && file_exists('/wordpress-phpunit/wp-tests-config.php')
) {
    define('WP_TESTS_CONFIG_FILE_PATH', '/wordpress-phpunit/wp-tests-config.php');
}

$suppressActivePlugins = static fn (): array => [];
tests_add_filter('pre_option_active_plugins', $suppressActivePlugins, 1);
tests_add_filter('pre_site_option_active_sitewide_plugins', $suppressActivePlugins, 1);
tests_add_filter('plugins_loaded', static function () use ($suppressActivePlugins): void {
    remove_filter('pre_option_active_plugins', $suppressActivePlugins, 1);
    remove_filter('pre_site_option_active_sitewide_plugins', $suppressActivePlugins, 1);
}, 1);

tests_add_filter('muplugins_loaded', function () use ($realPlugin): void {
    $pluginMap = [
        'yoast' => ['wordpress-seo/wp-seo.php'],
        'rank-math' => ['seo-by-rank-math/rank-math.php'],
        'the-seo-framework' => ['autodescription/autodescription.php'],
        'relevanssi' => ['relevanssi/relevanssi.php'],
        'woocommerce' => ['woocommerce/woocommerce.php'],
        'polylang' => ['polylang-pro/polylang.php', 'polylang/polylang.php'],
        'gravityforms' => ['gravityforms/gravityforms.php'],
        'facetwp' => ['facetwp/index.php'],
    ];

    if ($realPlugin !== '' && isset($pluginMap[$realPlugin])) {
        foreach ($pluginMap[$realPlugin] as $candidate) {
            $path = gds_llms_plugin_file($candidate);
            if ($path !== null) {
                require_once $path;

                break;
            }
        }
    }

    require dirname(__DIR__).'/gds-llms.php';
});

// wp-env's config defines constants that wp-phpunit's bootstrap defines again.
// In a test run in its own process those warnings are output, which fails it.
set_error_handler(
    fn (int $level, string $message) => (bool) preg_match('/^Constant WP_(LANG_DIR|MEMORY_LIMIT|MAX_MEMORY_LIMIT) already defined/', $message),
    E_WARNING,
);

require $wpPhpunit.'/includes/bootstrap.php';

restore_error_handler();

// Per-plugin database/table initialization in the fresh wp-phpunit database.
if ($realPlugin === 'yoast' && function_exists('YoastSEO')) {
    if (class_exists('Yoast\\WP\\SEO\\Initializers\\Migration_Runner')) {
        YoastSEO()->classes->get('Yoast\\WP\\SEO\\Initializers\\Migration_Runner')->run_free_migrations();
    }
}

/**
 * Seed English, Finnish and Swedish into Polylang.
 *
 * Called at bootstrap and again in PolylangPluginTest::set_up() because
 * wp-phpunit 7.2+ resets terms in set_up_before_class().
 */
function gds_llms_seed_polylang_languages(): void
{
    if (! function_exists('PLL') || ! PLL() || ! isset(PLL()->model)) {
        return;
    }

    $model = PLL()->model;

    $languagesFile = null;
    foreach ([
        'polylang-pro/vendor/wpsyntex/polylang/settings/languages.php',
        'polylang/settings/languages.php',
    ] as $path) {
        $languagesFile = gds_llms_plugin_file($path);
        if ($languagesFile !== null) {
            break;
        }
    }
    $knownLanguages = $languagesFile ? include $languagesFile : [];

    foreach ([
        ['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'term_group' => 0],
        ['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'term_group' => 1],
        ['name' => 'Swedish', 'slug' => 'sv', 'locale' => 'sv_SE', 'term_group' => 2],
    ] as $lang) {
        if ($model->get_language($lang['slug'])) {
            continue;
        }
        $defaults = $knownLanguages[$lang['locale']] ?? [];
        $model->add_language(array_merge($defaults, $lang));
    }

    $model->update_default_lang('en');
    $model->clean_languages_cache();
}

if ($realPlugin === 'polylang') {
    gds_llms_seed_polylang_languages();
}

if ($realPlugin === 'relevanssi' && function_exists('relevanssi_create_database_tables')) {
    relevanssi_create_database_tables(0);
    if (function_exists('relevanssi_install')) {
        relevanssi_install();
    }
}

if ($realPlugin === 'woocommerce' && class_exists('WC_Install')) {
    WC_Install::install();
    if (function_exists('WC') && WC()) {
        WC()->init();
    }
}

if ($realPlugin === 'gravityforms' && function_exists('gf_upgrade') && class_exists('GFForms')) {
    gf_upgrade()->install();
    add_filter('pre_option_gf_db_version', fn () => GFForms::$version);
    gf_upgrade()->flush_versions();
}

if ($realPlugin === 'facetwp' && class_exists('FacetWP_Upgrade')) {
    new FacetWP_Upgrade;
}

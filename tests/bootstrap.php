<?php

/**
 * Integration only: both documents are built from menus, permalinks, the_content
 * and rewrite rules, none of which mean anything against mocks.
 */
$autoload = dirname(__DIR__).'/vendor/autoload.php';

if (! file_exists($autoload)) {
    exit("Run `composer install` first.\n");
}

require_once $autoload;

$wpPhpunit = getenv('WP_PHPUNIT__DIR') ?: dirname(__DIR__).'/vendor/wp-phpunit/wp-phpunit';

require_once $wpPhpunit.'/includes/functions.php';

tests_add_filter('muplugins_loaded', function (): void {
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

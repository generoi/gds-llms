<?php

/**
 * Minimal WP-CLI stub for PHPStan analysis of src/Cli.php.
 */
if (! class_exists('WP_CLI')) {
    class WP_CLI
    {
        /**
         * @param  array<string, mixed>  $args
         */
        public static function add_command(string $name, callable|object|string $callable, array $args = []): bool
        {
            return true;
        }

        public static function line(string $message = ''): void {}

        public static function error(string $message, bool|int $exit = true): void {}
    }
}

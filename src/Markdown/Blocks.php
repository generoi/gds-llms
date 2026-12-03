<?php

namespace GeneroWP\Llms\Markdown;

use WP_Block_Type_Registry;

/**
 * Drops opted-out blocks before WordPress renders them during markdown
 * generation, skipping their render callbacks and any queries they run.
 *
 * A block opts out in its `block.json` with `"supports": { "llms": false }`,
 * or a site excludes third-party blocks with `gds/llms/excluded_blocks`.
 * Normal HTML requests never register this hook.
 */
class Blocks
{
    /**
     * After core's priority-10 `_wp_add_block_level_preset_styles` (which
     * returns `null` rather than `$pre_render`) and default priority-10
     * overrides, so prior `pre_render_block` short-circuits stay intact.
     */
    public const PRIORITY = 20;

    public static function register(): void
    {
        add_filter('pre_render_block', [self::class, 'skipExcluded'], self::PRIORITY, 2);
    }

    /**
     * Run a callback with excluded blocks skipped, then restore the previous
     * filter state so HTML rendering in the same process stays untouched.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function whileRendering(callable $callback): mixed
    {
        $registered = has_filter('pre_render_block', [self::class, 'skipExcluded']) !== false;
        if (! $registered) {
            self::register();
        }

        try {
            return $callback();
        } finally {
            if (! $registered) {
                remove_filter('pre_render_block', [self::class, 'skipExcluded'], self::PRIORITY);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $parsedBlock
     */
    public static function skipExcluded(?string $preRender, array $parsedBlock): ?string
    {
        if ($preRender !== null) {
            return $preRender;
        }

        $name = $parsedBlock['blockName'] ?? null;
        if (! is_string($name) || $name === '') {
            return null;
        }

        return self::isExcluded($name) ? '' : null;
    }

    public static function isExcluded(string $blockName): bool
    {
        $type = WP_Block_Type_Registry::get_instance()->get_registered($blockName);
        if ($type && is_array($type->supports) && ($type->supports['llms'] ?? true) === false) {
            return true;
        }

        /**
         * Block names skipped when rendering a page's markdown (`pre_render_block`
         * returns `""`), e.g. `['gds/share']`.
         *
         * @param  string[]  $blocks
         */
        $excluded = (array) apply_filters('gds/llms/excluded_blocks', []);

        return in_array($blockName, $excluded, true);
    }
}

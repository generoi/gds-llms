<?php

/**
 * The slice of WPML (SitePress) that Languages\WpmlProvider reads:
 * languages from $GLOBALS['wpml_languages'], hidden language codes from
 * $GLOBALS['wpml_hidden_languages'], current/default language codes, per-language
 * home URLs from $GLOBALS['wpml_home_urls'], object translations from
 * $GLOBALS['wpml_object_translations'], and post language details from
 * $GLOBALS['wpml_post_languages'].
 */
if (! defined('ICL_SITEPRESS_VERSION')) {
    define('ICL_SITEPRESS_VERSION', '4.7.0');
}

add_filter('wpml_current_language', static function (): ?string {
    return $GLOBALS['wpml_current_language'] ?? null;
});

add_filter('wpml_default_language', static function (): ?string {
    return $GLOBALS['wpml_default_language'] ?? null;
});

add_filter('wpml_active_languages', static function (mixed $value, mixed $args = ''): array {
    $args = wp_parse_args(is_array($args) || is_string($args) ? $args : []);
    $skipMissing = ! empty($args['skip_missing']);
    $current = $GLOBALS['wpml_current_language'] ?? $GLOBALS['wpml_default_language'] ?? '';
    $languages = [];

    foreach ($GLOBALS['wpml_languages'] ?? [] as $code => $language) {
        if ($skipMissing && ! empty($language['missing'])) {
            continue;
        }

        $language['code'] ??= $code;
        $language['active'] = $code === $current;
        $languages[$code] = $language;
    }

    return $languages;
}, 10, 2);

add_filter('wpml_setting', static function (mixed $value, string $key): mixed {
    if ($key === 'hidden_languages') {
        return $GLOBALS['wpml_hidden_languages'] ?? [];
    }

    return $value;
}, 10, 2);

add_filter('wpml_permalink', static function (string $url, ?string $language = null): string {
    if ($language !== null && isset($GLOBALS['wpml_home_urls'][$language])) {
        return $GLOBALS['wpml_home_urls'][$language];
    }

    return $url;
}, 10, 2);

add_action('wpml_switch_language', static function (?string $language = null): void {
    $GLOBALS['wpml_language_switch_stack'] ??= [];

    if ($language === null) {
        if ($GLOBALS['wpml_language_switch_stack'] !== []) {
            $GLOBALS['wpml_current_language'] = array_pop($GLOBALS['wpml_language_switch_stack']);
        }

        return;
    }

    $GLOBALS['wpml_language_switch_stack'][] = $GLOBALS['wpml_current_language'] ?? null;
    $GLOBALS['wpml_current_language'] = $language;
});

add_filter('wpml_object_id', static function (int $id, string $type, bool $returnOriginal = false, ?string $language = null): ?int {
    $language ??= $GLOBALS['wpml_current_language'] ?? $GLOBALS['wpml_default_language'] ?? null;

    if ($language !== null && isset($GLOBALS['wpml_object_translations'][$type][$id][$language])) {
        return (int) $GLOBALS['wpml_object_translations'][$type][$id][$language];
    }

    return $returnOriginal ? $id : null;
}, 10, 4);

add_filter('wpml_post_language_details', static function (mixed $value, int $postId): array {
    $code = $GLOBALS['wpml_post_languages'][$postId] ?? '';

    return $code !== '' ? ['language_code' => $code] : [];
}, 10, 2);

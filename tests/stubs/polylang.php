<?php

/**
 * The slice of Polylang / Polylang Pro that Languages\PolylangProvider reads:
 * languages from $GLOBALS['pll_languages'] (including deactivated ones with
 * active = false, as Polylang Pro returns them in WP-CLI and for editors),
 * current/default language slugs, and per-language translation URLs from
 * $GLOBALS['pll_translation_urls'].
 */
class PLL_Language
{
    public function __construct(
        public string $slug,
        public string $locale,
        public bool $active = true,
    ) {}
}

/**
 * @param  array<string, mixed>  $args
 * @return string[]
 */
function pll_languages_list(array $args = []): array
{
    return array_map(
        static fn (PLL_Language $language): string => $language->slug,
        $GLOBALS['pll_languages'] ?? [],
    );
}

function pll_current_language(): string|false
{
    $curlang = PLL()->curlang ?? null;
    if ($curlang instanceof PLL_Language) {
        return $curlang->slug;
    }

    return $GLOBALS['pll_current_language'] ?? false;
}

function pll_default_language(): string|false
{
    return $GLOBALS['pll_default_language'] ?? false;
}

function pll_get_post_language(int $post_id, string $field = 'slug'): string|false
{
    return $GLOBALS['pll_post_languages'][$post_id] ?? false;
}

function pll_is_translated_post_type(string $post_type): bool
{
    if (! isset($GLOBALS['pll_translated_post_types'])) {
        return true;
    }

    return in_array($post_type, $GLOBALS['pll_translated_post_types'], true);
}

function PLL(): object
{
    static $instance = null;

    return $instance ??= (object) [
        'curlang' => null,
        'model' => new class
        {
            /**
             * @param  array<string, mixed>  $args
             * @return PLL_Language[]
             */
            public function get_languages_list(array $args = []): array
            {
                return $GLOBALS['pll_languages'] ?? [];
            }

            public function get_language(string $value): PLL_Language|false
            {
                foreach ($GLOBALS['pll_languages'] ?? [] as $language) {
                    if ($language->slug === $value || $language->locale === $value) {
                        return $language;
                    }
                }

                return false;
            }
        },
        'links_model' => new class
        {
            public function home_url(PLL_Language $language): string
            {
                $default = $GLOBALS['pll_default_language'] ?? '';

                return $language->slug === $default
                    ? home_url('/')
                    : home_url('/'.$language->slug.'/');
            }
        },
        'links' => new class
        {
            public function get_translation_url(PLL_Language $language): string
            {
                return $GLOBALS['pll_translation_urls'][$language->slug] ?? '';
            }
        },
    ];
}

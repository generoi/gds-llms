<?php

namespace GeneroWP\Llms;

class Plugin
{
    protected static ?self $instance = null;

    protected bool $booted = false;

    public static function getInstance(): self
    {
        return self::$instance ??= new self;
    }

    /**
     * On plugins_loaded at priority 0: after every plugin file is loaded,
     * whatever order they load in, and before Polylang's init at priority 1
     * reads the request URI that Markdown\Endpoint rewrites.
     */
    public function __construct()
    {
        add_action('plugins_loaded', [$this, 'boot'], 0);
    }

    public function boot(): void
    {
        // Loading the entry file twice must not register every hook twice.
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        add_action('init', [$this, 'loadTextdomain'], 0);
        add_filter('lang_dir_for_domain', [self::class, 'fallbackLangDir'], 10, 3);
        add_filter('load_textdomain_mofile', [self::class, 'fallbackMofile'], 10, 2);

        Integrations\GravityForms::register();
        Integrations\WooCommerce::register();
        Integrations\GeneroCmp::register();
        Integrations\Cookiebot::register();
        Integrations\Polylang::register();
        Integrations\Wpml::register();
        Integrations\Relevanssi::register();
        Seo\Seo::register();

        (new LlmsTxt\Endpoint)->register();
        (new Markdown\Endpoint)->register();
        (new Robots)->register();
        (new Search\Endpoint)->register();

        if (defined('WP_CLI') && WP_CLI) {
            Cli::register();
        }
    }

    /**
     * Network-wide, every other site is cleaned up from here too: deactivation
     * runs in one site's request only.
     */
    public static function deactivate(bool $networkWide = false): void
    {
        if ($networkWide && is_multisite()) {
            $urls = [];
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
                if ((int) $siteId !== get_current_blog_id()) {
                    switch_to_blog((int) $siteId);
                    $urls[] = LlmsTxt\Endpoint::forgetSite();
                    restore_current_blog();
                }
            }
            Integrations\Kinsta::purge($urls);
        }

        (new LlmsTxt\Endpoint)->deactivate();
    }

    /**
     * The bundled translations, loaded just in time -- switch_to_locale()
     * included. A site's own translation in languages/plugins/ wins.
     */
    public function loadTextdomain(): void
    {
        load_plugin_textdomain('gds-llms', false, basename(dirname(__DIR__)).'/resources/lang');
    }

    /**
     * Point WordPress's just-in-time textdomain registry at resources/lang/
     * for regional variants of a bundled language (e.g. `sv_FI` -> `sv_SE`)
     * when no exact translation file exists.
     */
    public static function fallbackLangDir(string|false $path, string $domain, string $locale): string|false
    {
        if ($domain !== 'gds-llms' || ($path !== false && $path !== '')) {
            return $path;
        }

        return self::fallbackLocale($locale) !== null
            ? dirname(__DIR__).'/resources/lang/'
            : $path;
    }

    /**
     * Resolve a missing regional translation file (e.g. `gds-llms-sv_FI.mo`)
     * to a bundled translation sharing the same base language (`sv_SE`).
     */
    public static function fallbackMofile(string $mofile, string $domain): string
    {
        if ($domain !== 'gds-llms') {
            return $mofile;
        }

        $phpFile = str_ends_with($mofile, '.mo') ? substr($mofile, 0, -3).'.l10n.php' : '';
        if (is_readable($mofile) || ($phpFile !== '' && is_readable($phpFile))) {
            return $mofile;
        }

        if (! preg_match('/^gds-llms-([A-Za-z0-9_]+)\.mo$/', basename($mofile), $match)) {
            return $mofile;
        }

        $fallback = self::fallbackLocale($match[1]);

        return $fallback !== null
            ? dirname(__DIR__).'/resources/lang/gds-llms-'.$fallback.'.mo'
            : $mofile;
    }

    /**
     * A bundled locale sharing the same base language (e.g. `sv_FI` -> `sv_SE`,
     * `fi_FI` -> `fi`), or null when none is bundled.
     */
    public static function fallbackLocale(string $locale): ?string
    {
        $prefix = strstr($locale, '_', true);
        if ($prefix === false || $prefix === '') {
            return null;
        }

        $dir = dirname(__DIR__).'/resources/lang/';
        $candidates = [$prefix];

        $files = [
            ...(glob($dir.'gds-llms-'.$prefix.'_*.l10n.php') ?: []),
            ...(glob($dir.'gds-llms-'.$prefix.'_*.mo') ?: []),
        ];
        sort($files);

        foreach ($files as $file) {
            if (preg_match('/^gds-llms-([A-Za-z0-9_]+)\.(?:l10n\.php|mo)$/', basename($file), $match)) {
                $candidates[] = $match[1];
            }
        }

        foreach (array_unique($candidates) as $candidate) {
            if ($candidate !== $locale && (is_readable($dir.'gds-llms-'.$candidate.'.l10n.php') || is_readable($dir.'gds-llms-'.$candidate.'.mo'))) {
                return $candidate;
            }
        }

        return null;
    }
}

<?php

namespace GeneroWP\Llms\Integrations;

use Dom\Element;
use GeneroWP\Llms\Markdown\Html;

class Cookiebot
{
    public static function register(): void
    {
        add_action('gds/llms/markdown_dom', [self::class, 'clean']);
    }

    /**
     * Cookiebot renders opt-out placeholders next to third-party embeds and
     * hides them by CSS once consent is given; they are consent chrome, not
     * page content. Iframes held back until consent carry their real URL in
     * `data-cookieblock-src` so they can still become links like any other.
     */
    public static function clean(Element $main): void
    {
        Html::remove($main, '.cookieconsent-optout, .cookieconsent-optout-preferences, .cookieconsent-optout-statistics, .cookieconsent-optout-marketing');

        foreach ($main->querySelectorAll('iframe[data-cookieblock-src]') as $iframe) {
            $src = trim((string) $iframe->getAttribute('src'));
            $blocked = trim((string) $iframe->getAttribute('data-cookieblock-src'));
            if ($blocked !== '' && ($src === '' || str_starts_with($src, 'about:'))) {
                $iframe->setAttribute('src', $blocked);
            }
        }
    }
}

<?php

namespace GeneroWP\Llms\Integrations;

use Dom\Document;
use Dom\Element;
use Dom\Node;
use GeneroWP\Llms\Format;

class GeneroDesignSystem
{
    public static function register(): void
    {
        add_action('gds/llms/markdown_dom', [self::class, 'clean']);
    }

    /**
     * Genero Design System web components (`<gds-media-card>`, `<gds-tag>`,
     * `<gds-link>`, `<gds-logo-grid-item>`) keep their link in an `href`
     * attribute and render the `<a>` in JavaScript or shadow DOM, so the
     * markdown would lose those links. Turn each into the HTML it stands for.
     */
    public static function clean(Element $main): void
    {
        $doc = $main->ownerDocument;

        foreach ($main->querySelectorAll('gds-media-card[href]') as $card) {
            self::cleanMediaCard($doc, $card);
        }

        foreach ($main->querySelectorAll('gds-tag[href]') as $tag) {
            if (! $tag->parentNode) {
                continue;
            }
            $tag->replaceWith(self::link($doc, (string) $tag->getAttribute('href'), iterator_to_array($tag->childNodes)));
        }

        foreach ($main->querySelectorAll('gds-link[href]') as $gdsLink) {
            if (! $gdsLink->parentNode) {
                continue;
            }
            $link = self::link($doc, (string) $gdsLink->getAttribute('href'), iterator_to_array($gdsLink->childNodes));
            $label = Format::text($gdsLink->getAttribute('accessible-label')) ?: Format::text($gdsLink->getAttribute('aria-label'));
            if ($label !== '') {
                $link->setAttribute('aria-label', $label);
            }
            $gdsLink->replaceWith($link);
        }

        foreach ($main->querySelectorAll('gds-logo-grid-item[href]') as $item) {
            if (! $item->parentNode) {
                continue;
            }
            $label = Format::text($item->getAttribute('accessible-label')) ?: Format::text($item->getAttribute('alt'));
            if ($label === '' && Format::text($item->textContent) === '') {
                $item->remove();

                continue;
            }

            $p = $doc->createElement('p');
            $p->append(self::link($doc, (string) $item->getAttribute('href'), $label !== '' ? [$label] : iterator_to_array($item->childNodes)));
            $item->replaceWith($p);
        }
    }

    protected static function cleanMediaCard(Document $doc, Element $card): void
    {
        $href = trim((string) $card->getAttribute('href'));
        $card->removeAttribute('href');

        if ($href === '' || str_starts_with($href, '#') || preg_match('/^javascript:/i', $href)) {
            return;
        }

        $target = self::cardHeadline($card);

        if ($target) {
            if ($target->matches('a[href], gds-link[href]') || $target->querySelector('a[href], gds-link[href]')) {
                if (! $target->matches('h1, h2, h3, h4, h5, h6')) {
                    $heading = $doc->createElement('h'.self::headingLevel($target));
                    $target->replaceWith($heading);
                    $heading->append(...($target->matches('a[href], gds-link[href]') ? [$target] : iterator_to_array($target->childNodes)));
                }

                return;
            }

            $link = self::link($doc, $href, iterator_to_array($target->childNodes));

            if ($target->matches('h1, h2, h3, h4, h5, h6')) {
                $target->append($link);

                return;
            }

            $heading = $doc->createElement('h'.self::headingLevel($target));
            $heading->append($link);
            $target->replaceWith($heading);

            return;
        }

        $headline = Format::text($card->getAttribute('headline'));
        if ($headline !== '') {
            $heading = $doc->createElement('h3');
            $heading->append(self::link($doc, $href, [$headline]));
            $card->prepend($heading);

            $description = Format::text($card->getAttribute('description'));
            if ($description !== '' && ! $card->querySelector('[slot="description"]')) {
                $p = $doc->createElement('p');
                $p->append($description);
                $heading->after($p);
            }

            return;
        }

        $label = Format::text($card->getAttribute('accessible-label'));
        if ($label !== '') {
            $p = $doc->createElement('p');
            $p->append(self::link($doc, $href, [$label]));
            $card->prepend($p);
        }
    }

    protected static function cardHeadline(Element $card): ?Element
    {
        foreach ($card->querySelectorAll('h1, h2, h3, h4, h5, h6, [role="heading"]') as $heading) {
            if (Format::text($heading->textContent) !== '') {
                return $heading;
            }
        }

        foreach ($card->querySelectorAll('[slot="headline"]') as $slot) {
            if (Format::text($slot->textContent) !== '') {
                return $slot;
            }
        }

        return null;
    }

    protected static function headingLevel(Element $element): int
    {
        if ($element->getAttribute('role') === 'heading' && $element->hasAttribute('aria-level')) {
            return min(6, max(1, (int) $element->getAttribute('aria-level')));
        }

        return 3;
    }

    /**
     * @param  iterable<Node|string>  $children
     */
    protected static function link(Document $doc, string $href, iterable $children): Element
    {
        $link = $doc->createElement('a');
        $link->setAttribute('href', $href);
        $link->append(...$children);

        return $link;
    }
}

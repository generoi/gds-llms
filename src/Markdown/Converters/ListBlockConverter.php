<?php

namespace GeneroWP\Llms\Markdown\Converters;

use League\HTMLToMarkdown\Converter\ListBlockConverter as BaseConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Items of more than a line apart from each other.
 *
 * An item holding blocks (a card's eyebrow line, heading and excerpt) has
 * blank lines inside it, so the next item following its last line without one
 * reads as more of the same item. A blank line then separates every item of
 * the list; a list of one-line items stays tight. A table cell is one line
 * either way.
 */
class ListBlockConverter extends BaseConverter
{
    public function convert(ElementInterface $element): string
    {
        if ($element->isDescendantOf(['td', 'th'])) {
            return parent::convert($element);
        }

        $items = [];
        $loose = false;

        foreach ($element->getChildren() as $child) {
            // The item's own newline ends it; one before it starts a nested list.
            $item = rtrim($child->getValue(), "\n");

            if (trim($item) === '') {
                continue;
            }

            $items[] = $item;
            // A spacer paragraph ending an item leaves no line behind.
            $loose = $loose || preg_match('/\n[\h\x{00A0}]*\n/u', (string) preg_replace('/^\s+|[\s\x{00A0}]+$/u', '', $item));
        }

        return $loose ? implode("\n\n", $items)."\n\n" : parent::convert($element);
    }
}

<?php

namespace GeneroWP\Llms\Markdown;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use GeneroWP\Llms\Format;
use GeneroWP\Llms\Markdown\Converters\DivConverter;
use GeneroWP\Llms\Markdown\Converters\EmphasisConverter;
use GeneroWP\Llms\Markdown\Converters\LinkConverter;
use GeneroWP\Llms\Markdown\Converters\ListBlockConverter;
use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\HtmlConverter;
use WP_Http;

/**
 * Turns a rendered page into markdown, keeping what a screen reader would
 * announce and dropping what it would skip.
 *
 * Accessibility markup is the one convention every site already has to get
 * right, so it is what decides: an `aria-hidden` icon or an `alt=""` image is
 * decorative, an accordion toggle names the panel it controls, a tab names its
 * panel. A block whose markdown comes out wrong is usually failing screen
 * readers the same way, and the fix belongs in the block.
 *
 * Markup of particular plugins is handled by their integrations, on the
 * `gds/llms/markdown_dom` action, before these rules run.
 */
class Converter
{
    /**
     * Elements that start a line of their own, and end one.
     */
    protected const BLOCKS = 'address, article, aside, blockquote, dd, details, div, dl, dt, fieldset, figcaption, figure, footer, h1, h2, h3, h4, h5, h6, header, hr, li, main, ol, p, pre, section, summary, table, td, th, tr, ul';

    /**
     * Upper bound on expanded colspan cells to prevent OOM DoS from crafted HTML.
     */
    public const MAX_COLSPAN = 50;

    /**
     * HTML's collapsible whitespace; a no-break space is not.
     */
    protected const WHITESPACE = " \t\n\r\f";

    protected HTMLDocument $doc;

    /**
     * @param  string  $base  absolute URL of the page, which relative links resolve against
     */
    public function __construct(protected string $base) {}

    /**
     * Convert a whole page: its `<main>` (or `role="main"`), else its `<body>`,
     * between the page's frontmatter and its JSON-LD. The page's `<title>`
     * becomes the H1 unless the main content starts with one, or has one that
     * matches it.
     */
    public function page(string $html): string
    {
        $this->doc = Html::parse($html);

        $main = $this->doc->querySelector('main') ?? $this->doc->querySelector('[role="main"]') ?? $this->doc->body;

        if (! $main) {
            return '';
        }

        // Read before clean() drops every script.
        $frontmatter = new Frontmatter($this->doc, $this->base);
        $yaml = $frontmatter->yaml();
        /**
         * The JSON-LD appended to the markdown in a fenced `json` block.
         * Return false to leave it out, or only the blocks or parts to keep.
         *
         * @param  array<mixed>|false  $blocks  the page's JSON-LD blocks, decoded and trimmed
         * @param  string  $url  the page's URL
         */
        $jsonLd = (array) (apply_filters('gds/llms/markdown_json_ld', JsonLd::trim($frontmatter->jsonLd()), $this->base) ?: []);

        $markdown = $this->toMarkdown($this->clean($main));

        // An H1 further down, a promotion's say, does not title the page unless
        // it says what the `<title>` does, under a kicker for instance.
        if (! str_starts_with($markdown, '# ') && ($title = $this->doc->querySelector('title'))) {
            $title = Format::text($title->textContent);

            if (! $this->hasHeadingFor($main, $title)) {
                $markdown = trim('# '.$title."\n\n".$markdown);
            }
        }

        if ($jsonLd) {
            $markdown .= "\n\n```json\n".implode("\n", array_map(fn (mixed $data) => wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $jsonLd))."\n```";
        }

        $markdown = trim($markdown);

        return ($yaml ? $yaml."\n" : '').($markdown === '' ? '' : $markdown."\n");
    }

    /**
     * Convert a fragment this package built -- a list of search results --
     * by the same rules, without a page's frontmatter, title or JSON-LD.
     */
    public function fragment(string $html): string
    {
        $this->doc = Html::parse('<main>'.$html.'</main>');
        $main = $this->doc->querySelector('main');

        return $main ? $this->toMarkdown($this->clean($main)) : '';
    }

    /**
     * Whether an H1 is the page's title, alone or before a separator and the
     * site's name.
     */
    protected function hasHeadingFor(Element $main, string $title): bool
    {
        foreach ($main->querySelectorAll('h1') as $heading) {
            $text = Format::text($heading->textContent);

            if ($text !== '' && preg_match('/^'.preg_quote($text, '/').'(?::\s|\s+[-–—|·•»]\s|$)/iu', $title)) {
                return true;
            }
        }

        return false;
    }

    protected function clean(Element $main): string
    {
        /**
         * The page's main content before conversion, for an integration or a
         * site to adjust markup a screen reader rule cannot see through:
         * remove what is hidden by CSS alone, turn a custom element into the
         * element it stands for.
         *
         * @param  Element  $main
         */
        do_action('gds/llms/markdown_dom', $main);

        Html::remove($main, 'script, style, noscript, template, svg, canvas, nav, [aria-hidden="true"], [data-llms-ignore]:not([data-llms-ignore="false" i]), form[role="search"]');
        $this->replaceAriaHeadings($main);
        $this->joinHeadingLines($main);
        $this->labelTabPanels($main);
        $this->unwrapTableHeaderButtons($main);
        $this->replaceDisclosureButtons($main);
        Html::remove($main, 'button');
        $this->describeForms($main);
        Html::remove($main, 'input, select, textarea');
        $this->replaceIframes($main);
        $this->replaceMedia($main);
        $this->describeFigures($main);
        $this->cleanImages($main);
        $this->cleanLinks($main);
        $this->removeEmptyListItems($main);
        $this->cleanTables($main);
        $this->trimLineStarts($main);
        $this->keepCellLineBreaks($main);

        return $this->doc->saveHtml($main);
    }

    /**
     * An element made a heading by ARIA (`role="heading"`) carries the same
     * semantics for screen readers as `<h1>`–`<h6>`, with invalid or missing
     * `aria-level` defaulting to 2 per WAI-ARIA (or preserving a native
     * heading's level) and levels above 6 clamped to 6.
     */
    protected function replaceAriaHeadings(Element $main): void
    {
        foreach ($main->querySelectorAll('[role="heading"]') as $element) {
            if (! $element->parentNode) {
                continue;
            }

            if ($element->parentNode instanceof Element && $element->parentNode->closest('h1, h2, h3, h4, h5, h6') !== null) {
                continue;
            }

            $level = filter_var(trim((string) $element->getAttribute('aria-level')), FILTER_VALIDATE_INT);

            if ($level === false || $level < 1) {
                if ($element->matches('h1, h2, h3, h4, h5, h6')) {
                    continue;
                }
                $level = 2;
            } else {
                $level = min(6, $level);
            }

            $tag = 'h'.$level;
            if ($element->localName === $tag) {
                continue;
            }

            $heading = $this->doc->createElement($tag);
            if ($element->hasAttribute('id')) {
                $heading->setAttribute('id', (string) $element->getAttribute('id'));
            }
            $heading->append(...iterator_to_array($element->childNodes));
            $element->replaceWith($heading);
        }
    }

    /**
     * A markdown heading is one line, and a `<br>` in one only wraps it on
     * screen: kept as a newline, the rest of the name falls out of the heading.
     */
    protected function joinHeadingLines(Element $main): void
    {
        foreach ($main->querySelectorAll('h1 br, h2 br, h3 br, h4 br, h5 br, h6 br') as $br) {
            // A selector list returns an element once per part it matches (a heading in a heading's div).
            if ($br->parentNode) {
                $br->replaceWith(' ');
            }
        }
    }

    /**
     * A table row is one line of markdown, so the converter joins a cell's
     * lines and paragraphs with spaces, and a cell of one value per line
     * (`kPa`, `bar`, `psi`) reads as one value. GitHub's tables take a `<br>`
     * in a cell, which the text survives conversion as; one ending the cell
     * breaks nothing.
     */
    protected function keepCellLineBreaks(Element $main): void
    {
        foreach ($main->querySelectorAll('td br, th br') as $br) {
            // A selector list returns an element once per part it matches (a table in a cell is both).
            if (! $br->parentNode) {
                continue;
            }
            $next = $br->nextSibling;
            while ($next instanceof Text && trim($next->data, self::WHITESPACE) === '') {
                $next = $next->nextSibling;
            }

            $next ? $br->replaceWith('<br>') : $br->remove();
        }

        // Table plugins wrap each line of a cell in a block of its own (Tableberg: div > div > p).
        $seen = [];
        foreach ($main->querySelectorAll('td p + p, th p + p, td div + div, th div + div') as $block) {
            if (! isset($seen[spl_object_id($block)])) {
                $seen[spl_object_id($block)] = true;
                $block->before('<br>');
            }
        }
    }

    protected function toMarkdown(string $html): string
    {
        $converter = new HtmlConverter([
            'header_style' => 'atx',
            'hard_break' => true,
            // Layout wrappers (figure, section) dissolve into their text.
            'strip_tags' => true,
            'strip_placeholder_links' => true,
        ]);
        $environment = $converter->getEnvironment();
        $environment->addConverter(new TableConverter);
        $environment->addConverter(new DivConverter);
        $environment->addConverter(new LinkConverter);
        $environment->addConverter(new EmphasisConverter);
        $environment->addConverter(new ListBlockConverter);

        // The converter throws on a fragment that is only a comment and leaks
        // its own XML prologue for one that is only a script; the <main> or
        // <body> serialized above wraps it.
        $markdown = $converter->convert($html);
        // The converter leaves entities encoded in prose, while CodeConverter /
        // PreformattedConverter already decode entities inside code spans and
        // fenced code blocks; decoding only prose avoids double-decoding code.
        $markdown = $this->decodeProseEntities($markdown);
        // Soft hyphens that a hyphenation plugin puts in every long word are
        // invisible on the page and to screen readers, but split the word for a model.
        $markdown = str_replace("\u{00AD}", '', $markdown);
        // A cell's paragraphs were joined by spaces on either side of their `<br>`.
        $markdown = Format::replace('/\h*<br>\h*/', '<br>', $markdown);
        // Trailing whitespace means nothing here (hard breaks are newlines):
        // spacer paragraphs (`<p>&nbsp;</p>`) leave lines of nothing else, and
        // template whitespace moved out of a link can end a line.
        $markdown = Format::replace('/[\h\x{00A0}]+$/mu', '', $markdown);
        // A heading's template whitespace (`<h3> <a>Title</a></h3>`) widens the gap after the `#`s.
        $markdown = Format::replace('/^(#{1,6})\h{2,}/mu', '$1 ', $markdown);

        return trim(Format::replace("/\n{3,}/", "\n\n", $markdown));
    }

    /**
     * Decode HTML entities outside fenced code blocks and inline code spans so
     * prose entities like `&amp;` decode once while code examples stay intact.
     */
    protected function decodeProseEntities(string $markdown): string
    {
        return preg_replace_callback(
            '/(?:```[\s\S]*?```|(`+)(?:(?!\1)[^\n])+?\1)|([^`]+|`)/',
            static fn (array $match): string => isset($match[2])
                ? html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : $match[0],
            $markdown,
        ) ?? $markdown;
    }

    /**
     * A tab panel is announced by its tab's name; the tab list itself is only
     * controls once every panel carries its name.
     */
    protected function labelTabPanels(Element $main): void
    {
        foreach ($main->querySelectorAll('[role="tabpanel"][aria-labelledby]') as $panel) {
            $label = Format::text(Html::referenced($this->doc, $panel->getAttribute('aria-labelledby'))?->textContent);

            if ($label !== '') {
                $panel->prepend($this->paragraph($this->strong($label)));
            }
        }

        Html::remove($main, '[role="tablist"]');
    }

    /**
     * A sortable column header puts its label inside a `<button>` so the header
     * itself is clickable; when that button is the cell's only text, unwrap it
     * before buttons are stripped so the column keeps its name.
     */
    protected function unwrapTableHeaderButtons(Element $main): void
    {
        foreach ($main->querySelectorAll('th') as $cell) {
            $buttons = $cell->querySelectorAll('button');
            if ($buttons->length !== 1) {
                continue;
            }

            $button = $cell->querySelector('button');
            if (! $button || $button->closest('th') !== $cell) {
                continue;
            }

            $label = Format::text($button->textContent);
            if ($label !== '' && Format::text($cell->textContent) === $label) {
                Html::unwrap($button);
            }
        }
    }

    /**
     * An accordion toggle is the question its panel answers. Kept when it
     * controls a panel with text; any other button is an action, which
     * markdown has no use for.
     */
    protected function replaceDisclosureButtons(Element $main): void
    {
        foreach ($main->querySelectorAll('button[aria-controls]') as $button) {
            $panel = Html::referenced($this->doc, $button->getAttribute('aria-controls'));
            $label = Format::text($button->textContent);

            if ($label === '' || ! $panel || Format::text($panel->textContent) === '') {
                continue;
            }

            $button->replaceWith($button->closest('h1, h2, h3, h4, h5, h6') ? $label : $this->paragraph($this->strong($label)));
        }
    }

    /**
     * A form cannot be filled in from markdown, but a reader should know it is
     * there and what it asks for. A widget that is a form to screen readers
     * (`role="form"`) without being a `<form>` -- a calculator whose buttons
     * must not submit anything -- is one too.
     */
    protected function describeForms(Element $main): void
    {
        foreach ($main->querySelectorAll('form, [role="form"]') as $form) {
            $name = Format::text($form->getAttribute('aria-label'))
                ?: Format::text(Html::referenced($this->doc, (string) $form->getAttribute('aria-labelledby'))?->textContent);

            $fields = [];
            foreach ($form->querySelectorAll('label, legend') as $label) {
                $text = Format::text($label->textContent);
                if ($text !== '' && ! in_array($text, $fields, true)) {
                    $fields[] = $text;
                }
            }

            /* translators: %s: form name */
            $note = $this->paragraph($this->strong($name ? sprintf(__('Form: %s', 'gds-llms'), $name) : __('Form', 'gds-llms')));
            // One sentence for translators, with the link wherever their language puts it.
            /* translators: %s: a link reading "the web page" */
            [$before, $after] = explode('%s', __('(fill it in on %s)', 'gds-llms'), 2) + ['', ''];
            $link = $this->doc->createElement('a');
            $link->setAttribute('href', $this->base);
            $link->append(__('the web page', 'gds-llms'));
            $note->append(' '.$before, $link, $after.($fields ? '. '.__('Fields:', 'gds-llms') : ''));

            $list = null;
            if ($fields) {
                $list = $this->doc->createElement('ul');
                foreach ($fields as $field) {
                    $item = $this->doc->createElement('li');
                    $item->append($field);
                    $list->append($item);
                }
            }

            $form->replaceWith(...array_filter([$note, $list]));
        }
    }

    /**
     * An embed's content is out of reach, but its title and address are not.
     * WordPress post embeds already pair their iframe with a fallback
     * blockquote that links the post, so the iframe is dropped when that
     * blockquote precedes it.
     */
    protected function replaceIframes(Element $main): void
    {
        foreach ($main->querySelectorAll('iframe') as $iframe) {
            if ($this->hasWpEmbedFallback($iframe)) {
                $iframe->remove();

                continue;
            }

            $src = $iframe->getAttribute('src') ?: $iframe->getAttribute('data-src');

            if (! $src || str_starts_with($src, 'about:')) {
                $iframe->remove();

                continue;
            }

            $title = Format::text($iframe->getAttribute('title'));
            $link = $this->doc->createElement('a');
            $link->setAttribute('href', $this->absolute($src));
            /* translators: %s: title of an embedded map, video or app */
            $link->append($title ? sprintf(__('Embedded: %s', 'gds-llms'), $title) : __('Embedded content', 'gds-llms'));
            $iframe->replaceWith($this->paragraph($link));
        }
    }

    /**
     * Core's post embed pairs a fallback `<blockquote class="wp-embedded-content">`
     * with `<iframe class="wp-embedded-content">`, sometimes wrapping the iframe
     * in a paragraph under `wpautop`.
     */
    protected function hasWpEmbedFallback(Element $iframe): bool
    {
        if (! $iframe->matches('.wp-embedded-content')) {
            return false;
        }

        $previous = $iframe->previousElementSibling;
        if (
            ! $previous
            && $iframe->parentNode instanceof Element
            && $iframe->parentNode->localName === 'p'
            && ! $iframe->nextElementSibling
            && Format::text($iframe->parentNode->textContent) === ''
        ) {
            $previous = $iframe->parentNode->previousElementSibling;
        }

        if (! $previous || ! $previous->matches('blockquote.wp-embedded-content')) {
            return false;
        }

        $link = $previous->querySelector('a[href]');

        return $link !== null && Format::text($link->textContent) !== '';
    }

    /**
     * A `<video>` or `<audio>` cannot play in markdown, so link its file as
     * iframes are linked. Decorative background videos — marked
     * `aria-hidden="true"` (already dropped above) or unnamed `autoplay` +
     * `muted` without `controls`, as in `core/cover` — are dropped.
     */
    protected function replaceMedia(Element $main): void
    {
        foreach ($main->querySelectorAll('video, audio') as $media) {
            if (! $media->isConnected) {
                continue;
            }

            $isAudio = $media->localName === 'audio';
            $explicitName = Format::text($media->getAttribute('aria-label'))
                ?: Format::text(Html::referenced($this->doc, (string) $media->getAttribute('aria-labelledby'))?->textContent)
                ?: Format::text($media->getAttribute('title'));

            if (! $isAudio && $explicitName === '' && $media->hasAttribute('autoplay') && $media->hasAttribute('muted') && ! $media->hasAttribute('controls')) {
                $media->remove();

                continue;
            }

            $src = $this->mediaSource($media);

            if ($src === '') {
                $media->remove();

                continue;
            }

            $url = $this->absolute($src);
            $name = $explicitName ?: $this->fileName($url);

            $link = $this->doc->createElement('a');
            $link->setAttribute('href', $url);

            if ($isAudio) {
                /* translators: %s: title or file name of an audio clip */
                $link->append($name !== '' ? sprintf(__('Audio: %s', 'gds-llms'), $name) : __('Audio', 'gds-llms'));
            } else {
                /* translators: %s: title or file name of a video */
                $link->append($name !== '' ? sprintf(__('Video: %s', 'gds-llms'), $name) : __('Video', 'gds-llms'));
            }

            $media->replaceWith($this->paragraph($link));
        }
    }

    /**
     * A media element's address: `src`, else `data-src`, else the first
     * `<source>` with one.
     */
    protected function mediaSource(Element $media): string
    {
        foreach ([$media, ...$media->querySelectorAll('source')] as $element) {
            foreach (['src', 'data-src'] as $attribute) {
                $src = trim((string) $element->getAttribute($attribute));

                if ($src !== '' && ! preg_match('/^(about|blob|data|javascript):/i', $src)) {
                    return $src;
                }
            }
        }

        return '';
    }

    protected function fileName(string $url): string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);

        if ($path === '' || str_ends_with($path, '/')) {
            return '';
        }

        return Format::text(rawurldecode(basename($path)));
    }

    /**
     * A figure is a block, and its caption a line of its own, in italics so it
     * reads as a caption: left inline, a gallery's captions run together into
     * one paragraph. A caption also names the only image of a figure that has
     * no alt, and one repeating the alt is said once.
     */
    protected function describeFigures(Element $main): void
    {
        foreach ($main->querySelectorAll('figcaption') as $caption) {
            $text = Format::text($caption->textContent);
            $figure = $caption->closest('figure');
            $images = [];
            foreach ($figure?->querySelectorAll('img') ?? [] as $img) {
                if ($img->closest('figure') === $figure && $this->imageSource($img) !== '') {
                    $images[] = $img;
                }
            }

            if (count($images) === 1 && Format::text($images[0]->getAttribute('alt')) === '') {
                $images[0]->setAttribute('alt', $text);
            }

            $said = array_map(fn (Element $img) => Format::text($img->getAttribute('alt')), $images);

            // A caption's link is more than the alt can carry.
            if ($text === '' || (in_array($text, $said, true) && ! $caption->querySelector('a[href]'))) {
                $caption->remove();

                continue;
            }

            $line = $this->doc->createElement('div');
            if ($caption->querySelector(self::BLOCKS)) {
                $line->append(...iterator_to_array($caption->childNodes));
            } else {
                $em = $this->doc->createElement('em');
                $em->append(...iterator_to_array($caption->childNodes));
                $line->append($em);
            }
            $caption->replaceWith($line);
        }

        foreach ($main->querySelectorAll('figure') as $figure) {
            $block = $this->doc->createElement('div');
            $block->append(...iterator_to_array($figure->childNodes));
            $figure->replaceWith($block);
        }
    }

    /**
     * An image's address; lazy loaders keep the real one in `data-src`.
     */
    protected function imageSource(Element $img): string
    {
        $src = (string) $img->getAttribute('src');

        return $src === '' || str_starts_with($src, 'data:') ? (string) $img->getAttribute('data-src') : $src;
    }

    /**
     * `alt=""` marks an image decorative; one without alt has no name to
     * announce either.
     */
    protected function cleanImages(Element $main): void
    {
        foreach ($main->querySelectorAll('img') as $img) {
            $src = $this->imageSource($img);

            if (Format::text($img->getAttribute('alt')) === '' || $src === '') {
                $img->remove();

                continue;
            }

            $img->setAttribute('src', $this->absolute($src));
        }
    }

    protected function cleanLinks(Element $main): void
    {
        foreach ($main->querySelectorAll('a[href]') as $link) {
            $href = trim((string) $link->getAttribute('href'));

            // In-page anchors and `#` placeholders lead nowhere outside the page.
            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'javascript:')) {
                Html::unwrap($link);

                continue;
            }

            $link->setAttribute('href', $this->absolute($href));

            if (Format::text($link->textContent) === '' && ! $link->querySelector('img')) {
                $label = Format::text($link->getAttribute('aria-label'));
                $label === '' ? $link->remove() : $link->append($label);

                continue;
            }

            // A heading inside a link renders as `[ ## Title ](url)`: link the
            // heading's text instead.
            $headings = $link->querySelectorAll('h1, h2, h3, h4, h5, h6');
            foreach ($headings as $heading) {
                $inner = $this->doc->createElement('a');
                $inner->setAttribute('href', (string) $link->getAttribute('href'));
                $inner->append(...iterator_to_array($heading->childNodes));
                $heading->append($inner);
            }
            if ($headings->length) {
                Html::unwrap($link);

                continue;
            }

            $this->hoistEdgeBreaks($link);
        }
    }

    /**
     * A `<br>` at either edge of a link breaks the line outside the link on
     * screen, but the link converter trims edge newlines out of the label and
     * drops the break. Move edge breaks outside the link before line starts
     * and table cells are processed.
     */
    protected function hoistEdgeBreaks(Element $link): void
    {
        while ($br = $this->edgeBreak($link, leading: true)) {
            $link->before($br);
        }

        while ($br = $this->edgeBreak($link, leading: false)) {
            $link->after($br);
        }
    }

    /**
     * First (or last) `<br>` reached before any text, image or block, walking
     * through inline wrappers.
     */
    protected function edgeBreak(Element $parent, bool $leading): ?Element
    {
        for ($node = $leading ? $parent->firstChild : $parent->lastChild; $node; $node = $leading ? $node->nextSibling : $node->previousSibling) {
            if ($node instanceof Text) {
                if (trim($node->data, self::WHITESPACE) !== '') {
                    return null;
                }
            } elseif ($node instanceof Element) {
                if ($node->localName === 'br') {
                    return $node;
                }
                if ($node->matches(self::BLOCKS.', img')) {
                    return null;
                }
                if ($br = $this->edgeBreak($node, $leading)) {
                    return $br;
                }
                if (trim($node->textContent, self::WHITESPACE) !== '' || $node->querySelector('img')) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * A list item left with nothing to announce -- a placeholder a script
     * fills in (FacetWP's facets), or one that only held a control removed
     * above -- reads as a bare bullet; a list of nothing but those, as nothing.
     */
    protected function removeEmptyListItems(Element $main): void
    {
        foreach ($main->querySelectorAll('li') as $item) {
            if (Format::text($item->textContent) === '' && ! $item->querySelector('img')) {
                $item->remove();
            }
        }

        foreach ($main->querySelectorAll('ul, ol') as $list) {
            if (! $list->firstElementChild) {
                $list->remove();
            }
        }
    }

    /**
     * A table row left with nothing to announce -- a filter row whose inputs
     * were removed above -- becomes an empty markdown row, and a spanning cell
     * (`colspan`) leaves the delimiter row too narrow for the columns beneath
     * it, which makes GFM drop the remaining cells.
     */
    protected function cleanTables(Element $main): void
    {
        foreach ($main->querySelectorAll('tr') as $row) {
            if ($row->parentNode && Format::text($row->textContent) === '' && ! $row->querySelector('img')) {
                $row->remove();
            }
        }

        foreach ($main->querySelectorAll('table') as $table) {
            if ($table->parentNode && ! $table->querySelector('tr')) {
                $table->remove();
            }
        }

        foreach ($main->querySelectorAll('th[colspan], td[colspan]') as $cell) {
            $span = min((int) $cell->getAttribute('colspan'), self::MAX_COLSPAN);
            $cell->removeAttribute('colspan');

            if ($span <= 1) {
                continue;
            }

            $padding = [];
            for ($i = 1; $i < $span; $i++) {
                $padding[] = $this->doc->createElement($cell->localName);
            }
            $cell->after(...$padding);
        }
    }

    /**
     * A browser renders no whitespace where a line starts: the template's
     * indentation before a card's price, or after a `<br>`, is not on the
     * page. The converter collapses it to a space but keeps it, which indents
     * the line in the markdown.
     */
    protected function trimLineStarts(Element $main): void
    {
        foreach ($main->querySelectorAll(self::BLOCKS.', br') as $element) {
            if ($element->closest('pre')) {
                continue;
            }
            if ($element->localName !== 'br') {
                $this->trimLeading($element->firstChild);
            }
            $this->trimLeading($element->nextSibling);
        }
    }

    /**
     * Strips whitespace from `$node` on, into inline elements, up to the
     * first text or image that renders.
     */
    protected function trimLeading(?Node $node): void
    {
        for (; $node; $node = $node->nextSibling) {
            if ($node instanceof Text) {
                $node->data = ltrim($node->data, self::WHITESPACE);
                if ($node->data !== '') {
                    return;
                }
            } elseif ($node instanceof Element) {
                if ($node->matches(self::BLOCKS.', br, img')) {
                    return;
                }
                $this->trimLeading($node->firstChild);
                if (trim($node->textContent, self::WHITESPACE) !== '' || $node->querySelector('img')) {
                    return;
                }
            }
        }
    }

    protected function absolute(string $url): string
    {
        return WP_Http::make_absolute_url($url, $this->base);
    }

    protected function strong(string $text): Element
    {
        $strong = $this->doc->createElement('strong');
        $strong->append($text);

        return $strong;
    }

    protected function paragraph(Node|string $child): Element
    {
        $p = $this->doc->createElement('p');
        $p->append($child);

        return $p;
    }
}

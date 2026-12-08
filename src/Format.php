<?php

namespace GeneroWP\Llms;

class Format
{
    /**
     * Descriptions are capped at meta-description length.
     *
     * Without a cap these run to several thousand characters each: a page with no
     * hand-written summary falls through to get_the_excerpt(), which manufactures
     * one out of the body copy.
     */
    public const MAX_DESCRIPTION = 160;

    /**
     * An abbreviation at the end of a string, whose full stop ends no sentence:
     * common Finnish, Swedish and English ones, initials and dotted forms.
     */
    protected const TRAILING_ABBREVIATION = '/(?<![\p{L}\p{N}.])(?:puh|esim|ks|mm|nk|ns|klo|nro|os|tel|st|t\.ex|bl\.a|ca|dr|mr|mrs|ms|nr|vs|approx|e\.g|i\.e|\p{L}(?:\.\p{L})*)\.$/iu';

    /**
     * @param  string[]  $lines
     */
    public static function section(string $heading, array $lines): string
    {
        return '## '.self::text($heading)."\n".implode("\n", $lines)."\n";
    }

    public static function linkLine(string $label, string $url, string $description = ''): string
    {
        $line = sprintf('- [%s](%s)', self::linkLabel($label), self::linkUrl($url));

        return $description ? $line.': '.self::text($description) : $line;
    }

    /**
     * Normalise a string for use as running text.
     *
     * Unlike Yoast's Markdown_Escaper this escapes nothing -- a backslash in front
     * of every full stop, hyphen and ampersand is noise a model has to read past,
     * and none of those characters can open a markdown construct mid-sentence.
     * What does matter is whitespace: descriptions come from meta fields that
     * happily contain newlines and non-breaking spaces, and a newline embedded in a
     * description splits the surrounding list in two.
     */
    public static function text(mixed $value): string
    {
        $value = self::replace('/<br\b[^>]*>/i', ' ', (string) $value);
        $value = wp_strip_all_tags($value);
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::whitespace($value);
    }

    /**
     * Collapse whitespace and strip soft hyphens on already-plain text without
     * running wp_strip_all_tags() or html_entity_decode() a second time.
     */
    public static function whitespace(string $value): string
    {
        // A soft hyphen is a hyphenation hint, not a character of the word.
        $value = str_replace("\u{00AD}", '', $value);

        return trim(self::replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $value));
    }

    /**
     * preg_replace() for UTF-8 text that fails loudly.
     *
     * With the `u` modifier preg_replace() returns null for a subject with an
     * invalid byte sequence, which a string cast would turn into a silently empty
     * title or page. Invalid sequences are stripped first, as WordPress does
     * before output; any failure left after that is the regex engine's own and
     * is thrown.
     */
    public static function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, wp_check_invalid_utf8($subject, true));

        if ($result === null) {
            throw new \RuntimeException(sprintf('preg_replace(%s) failed: %s', $pattern, preg_last_error_msg()));
        }

        return $result;
    }

    /**
     * Square brackets are the one thing that genuinely breaks a link label.
     */
    public static function linkLabel(mixed $value): string
    {
        return str_replace(['[', ']'], ['\[', '\]'], self::text($value));
    }

    public static function linkUrl(string $url): string
    {
        return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], esc_url_raw($url));
    }

    /**
     * Plain-text locale-formatted number.
     *
     * WordPress locales such as Finnish and Swedish set thousands_sep to the
     * HTML entity `&nbsp;`, which leaks verbatim into Markdown and /llms.txt.
     */
    public static function number(int|float $number, int $decimals = 0): string
    {
        return self::text(number_format_i18n($number, $decimals));
    }

    /**
     * "64 results, page 1 of 8." -- one page of a listing cannot say how long
     * the listing is.
     */
    public static function resultCount(int $total, int $page, int $pages): string
    {
        /* translators: %s: number of results */
        $count = sprintf(_n('%s result', '%s results', $total, 'gds-llms'), self::number($total));

        return $pages > 1
            /* translators: 1: number of results, e.g. "64 results", 2: current page, 3: number of pages */
            ? sprintf(__('%1$s, page %2$d of %3$d.', 'gds-llms'), $count, $page, $pages)
            : $count.'.';
    }

    public static function truncate(string $value, int $length = self::MAX_DESCRIPTION): string
    {
        if ($value === '' || mb_strlen($value) <= $length) {
            return $value;
        }

        $cut = mb_substr($value, 0, $length);
        $sentence = mb_strrpos($cut, '. ');

        while ($sentence !== false && $sentence > (int) ($length * 0.6)) {
            $candidate = mb_substr($cut, 0, $sentence + 1);

            if (! preg_match(self::TRAILING_ABBREVIATION, $candidate)) {
                return $candidate;
            }

            $sentence = mb_strrpos(mb_substr($cut, 0, $sentence), '. ');
        }

        $lastSpace = mb_strrpos($cut, ' ');
        $words = $lastSpace ? mb_substr($cut, 0, $lastSpace) : $cut;
        $words = self::replace(self::TRAILING_ABBREVIATION, '', $words);

        return rtrim($words, ' ,.;:-').'…';
    }
}

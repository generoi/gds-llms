<?php

namespace GeneroWP\Llms\Search;

use Closure;
use GeneroWP\Llms\Format;
use InvalidArgumentException;

/**
 * Declarative implementation of QueryFilter for /.well-known/search.
 *
 * Covers the common parameter shapes (enum, taxonomy, number, boolean, date,
 * range, string, post meta) while sites and plugins can also implement
 * FilterContract / QueryFilter directly for custom behaviour.
 */
class Filter implements QueryFilter
{
    public const TYPE_ENUM = 'enum';

    public const TYPE_TAXONOMY = 'taxonomy';

    public const TYPE_NUMBER = 'number';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_DATE = 'date';

    public const TYPE_RANGE = 'range';

    public const TYPE_STRING = 'string';

    /**
     * Upper bound on comma-separated / array values in a single filter param
     * to prevent unbounded SQL IN (...) lists.
     */
    public const MAX_ITEMS = 20;

    /**
     * Upper bound on each individual filter item string length.
     */
    public const MAX_ITEM_LENGTH = 100;

    /**
     * Maximum example term slugs shown in the 400 usage doc for taxonomy filters.
     */
    public const MAX_TERM_HINTS = 8;

    /**
     * @param  string[]  $values  Allowed values for enum filters, or example values.
     * @param  (Closure(array<string, mixed>, mixed, Request): array<string, mixed>)|null  $apply
     * @param  string[]  $postTypes  Post types this filter applies to ([] = all).
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $type = self::TYPE_STRING,
        public readonly bool $multiple = false,
        public readonly array $values = [],
        public readonly string $description = '',
        protected readonly ?Closure $apply = null,
        public readonly array $postTypes = [],
        public readonly ?string $taxonomy = null,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function label(): string
    {
        return $this->label;
    }

    /**
     * @return string[]
     */
    public function postTypes(): array
    {
        return $this->postTypes;
    }

    /**
     * @param  string[]  $values
     * @param  (callable(array<string, mixed>, mixed, Request): array<string, mixed>)|null  $apply
     * @param  string[]  $postTypes
     */
    public static function enum(
        string $name,
        string $label,
        array $values,
        bool $multiple = false,
        string $description = '',
        ?callable $apply = null,
        array $postTypes = [],
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_ENUM,
            multiple: $multiple,
            values: array_values($values),
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
            postTypes: array_values($postTypes),
        );
    }

    /**
     * A taxonomy filter matched by term slug(s).
     *
     * Automatically derives its post-type scope from the registered taxonomy's
     * `object_type` unless $postTypes is passed explicitly.
     *
     * @param  string[]  $postTypes
     * @param  string  $operator  WP_Tax_Query operator ('IN', 'NOT IN', 'AND').
     */
    public static function taxonomy(
        string $taxonomy,
        ?string $param = null,
        ?string $label = null,
        bool $multiple = true,
        string $description = '',
        array $postTypes = [],
        string $operator = 'IN',
    ): self {
        $object = get_taxonomy($taxonomy);
        $resolvedLabel = $label ?? ($object ? (string) $object->labels->name : $taxonomy);
        $resolvedTypes = $postTypes !== []
            ? array_values($postTypes)
            : ($object ? array_values(array_filter((array) $object->object_type, static fn (string $t) => is_post_type_viewable($t))) : []);

        $defaultDescription = strtoupper($operator) === 'NOT IN'
            ? sprintf('Exclude by %s slug', strtolower($resolvedLabel))
            : sprintf('Filter by %s slug', strtolower($resolvedLabel));

        return new self(
            name: $param ?? $taxonomy,
            label: $resolvedLabel,
            type: self::TYPE_TAXONOMY,
            multiple: $multiple,
            description: $description ?: $defaultDescription,
            apply: static function (array $args, mixed $value) use ($taxonomy, $operator): array {
                $terms = is_array($value) ? $value : [$value];
                $taxQuery = isset($args['tax_query']) && is_array($args['tax_query']) ? $args['tax_query'] : [];
                $clause = [
                    'taxonomy' => $taxonomy,
                    'field' => 'slug',
                    'terms' => $terms,
                ];
                if ($operator !== 'IN') {
                    $clause['operator'] = $operator;
                }
                $taxQuery[] = $clause;
                $args['tax_query'] = $taxQuery;

                return $args;
            },
            postTypes: $resolvedTypes,
            taxonomy: $taxonomy,
        );
    }

    /**
     * @param  (callable(array<string, mixed>, float, Request): array<string, mixed>)|null  $apply
     * @param  string[]  $postTypes
     */
    public static function number(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
        array $postTypes = [],
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_NUMBER,
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
            postTypes: array_values($postTypes),
        );
    }

    /**
     * @param  (callable(array<string, mixed>, bool, Request): array<string, mixed>)|null  $apply
     * @param  string[]  $postTypes
     */
    public static function boolean(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
        array $postTypes = [],
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_BOOLEAN,
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
            postTypes: array_values($postTypes),
        );
    }

    /**
     * @param  (callable(array<string, mixed>, string, Request): array<string, mixed>)|null  $apply
     * @param  string[]  $postTypes
     */
    public static function date(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
        array $postTypes = [],
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_DATE,
            description: $description ?: 'YYYY-MM-DD',
            apply: $apply ? Closure::fromCallable($apply) : null,
            postTypes: array_values($postTypes),
        );
    }

    /**
     * A `min,max` numeric or date range filter (e.g. for FacetWP sliders).
     *
     * @param  (callable(array<string, mixed>, array{0: string, 1: string}, Request): array<string, mixed>)|null  $apply
     * @param  string[]  $postTypes
     */
    public static function range(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
        array $postTypes = [],
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_RANGE,
            description: $description ?: 'min,max',
            apply: $apply ? Closure::fromCallable($apply) : null,
            postTypes: array_values($postTypes),
        );
    }

    /**
     * @param  (callable(array<string, mixed>, mixed, Request): array<string, mixed>)|null  $apply
     * @param  string[]  $postTypes
     */
    public static function string(
        string $name,
        string $label,
        bool $multiple = false,
        string $description = '',
        ?callable $apply = null,
        array $postTypes = [],
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_STRING,
            multiple: $multiple,
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
            postTypes: array_values($postTypes),
        );
    }

    /**
     * A post-meta comparison filter.
     *
     * @param  string[]  $postTypes
     */
    public static function meta(
        string $metaKey,
        ?string $param = null,
        ?string $label = null,
        string $compare = '=',
        string $metaType = 'CHAR',
        string $valueType = self::TYPE_STRING,
        string $description = '',
        array $postTypes = [],
    ): self {
        $name = $param ?? $metaKey;

        return new self(
            name: $name,
            label: $label ?? $name,
            type: $valueType,
            description: $description,
            apply: static function (array $args, mixed $value) use ($metaKey, $compare, $metaType): array {
                $metaQuery = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
                $metaQuery[] = [
                    'key' => $metaKey,
                    'value' => $value,
                    'compare' => $compare,
                    'type' => $metaType,
                ];
                $args['meta_query'] = $metaQuery;

                return $args;
            },
            postTypes: array_values($postTypes),
        );
    }

    public function parse(mixed $raw): mixed
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        return match ($this->type) {
            self::TYPE_ENUM => $this->parseEnum($raw),
            self::TYPE_TAXONOMY => $this->parseList($raw, true),
            self::TYPE_NUMBER => $this->parseNumber($raw),
            self::TYPE_BOOLEAN => $this->parseBoolean($raw),
            self::TYPE_DATE => $this->parseDate($raw),
            self::TYPE_RANGE => $this->parseRange($raw),
            default => $this->parseList($raw, false),
        };
    }

    public function formatValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return implode(',', array_map(static fn ($item) => (string) $item, $value));
        }

        return (string) $value;
    }

    /**
     * Narrow `$args['post_type']` automatically when this filter is scoped to
     * specific post types, then run the filter's query callback.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function applyToQuery(array $args, mixed $value, Request $request): array
    {
        if ($this->postTypes !== []) {
            $current = array_values(array_filter((array) ($args['post_type'] ?? []), 'is_string'));
            $narrowed = $current === []
                ? $this->postTypes
                : array_values(array_intersect($current, $this->postTypes));
            if ($narrowed !== []) {
                $args['post_type'] = $narrowed;
            }
        }

        return $this->apply ? ($this->apply)($args, $value, $request) : $args;
    }

    public function describe(): string
    {
        $parts = [];
        if ($this->description !== '') {
            $parts[] = $this->description;
        } elseif ($this->label !== '') {
            $parts[] = $this->label;
        }

        $hints = [];
        if ($this->values !== []) {
            $hints[] = implode(', ', array_map(static fn (string $v) => '`'.$v.'`', $this->values));
        } elseif ($this->taxonomy !== null && ($termHints = $this->taxonomyTermHints($this->taxonomy)) !== '') {
            $hints[] = 'e.g. '.$termHints;
        } elseif ($this->type === self::TYPE_BOOLEAN) {
            $hints[] = '`true` or `false`';
        } elseif ($this->type === self::TYPE_NUMBER) {
            $hints[] = 'number';
        } elseif ($this->type === self::TYPE_DATE && $this->description !== 'YYYY-MM-DD') {
            $hints[] = '`YYYY-MM-DD`';
        } elseif ($this->type === self::TYPE_RANGE && $this->description !== 'min,max') {
            $hints[] = '`min,max`';
        }

        if ($this->multiple) {
            $hints[] = 'comma-separated';
        }

        $text = implode(' ', $parts);
        if ($hints !== []) {
            $text .= ($text !== '' ? ' ' : '').'('.implode('; ', $hints).')';
        }

        if ($this->postTypes !== []) {
            $text .= ' — '.implode(', ', array_map(static fn (string $t) => '`'.$t.'`', $this->postTypes));
        }

        return sprintf('- `%s`: %s', $this->name, $text);
    }

    /**
     * Up to MAX_TERM_HINTS non-empty top-level term slugs for the 400 usage doc.
     * Never called on normal HTML/Markdown pages or 200 search responses.
     */
    protected function taxonomyTermHints(string $taxonomy): string
    {
        if (! taxonomy_exists($taxonomy)) {
            return '';
        }

        $queryArgs = [
            'taxonomy' => $taxonomy,
            'hide_empty' => true,
            'number' => (self::MAX_TERM_HINTS + 1) * 4,
            'orderby' => 'count',
            'order' => 'DESC',
            'fields' => 'slugs',
        ];

        if (is_taxonomy_hierarchical($taxonomy)) {
            $queryArgs['parent'] = 0;
        }

        $slugs = get_terms($queryArgs);
        if (! is_array($slugs) || $slugs === []) {
            return '';
        }

        $slugs = array_values(array_unique(array_filter($slugs, 'is_string')));
        $hasMore = count($slugs) > self::MAX_TERM_HINTS;
        $shown = array_slice($slugs, 0, self::MAX_TERM_HINTS);

        return implode(', ', array_map(static fn (string $s) => '`'.$s.'`', $shown)).($hasMore ? ', …' : '');
    }

    /**
     * @return string|string[]
     */
    protected function parseEnum(mixed $raw): string|array
    {
        $items = $this->normalizeItems($raw);
        if ($items === []) {
            throw new InvalidArgumentException(sprintf('Invalid value for `%s`.', $this->name));
        }

        if (! $this->multiple && count($items) > 1) {
            throw new InvalidArgumentException(sprintf('`%s` accepts a single value.', $this->name));
        }

        foreach ($items as $item) {
            if ($this->values !== [] && ! in_array($item, $this->values, true)) {
                $safe = str_replace('`', '', Format::text(mb_substr($item, 0, 50)));
                throw new InvalidArgumentException(sprintf(
                    'Invalid value `%s` for `%s`. Allowed: %s.',
                    $safe,
                    $this->name,
                    implode(', ', $this->values),
                ));
            }
        }

        return $this->multiple ? array_values(array_unique($items)) : $items[0];
    }

    /**
     * @return string|string[]|null
     */
    protected function parseList(mixed $raw, bool $slugify): string|array|null
    {
        $items = $this->normalizeItems($raw);
        if ($slugify) {
            $items = array_values(array_filter(array_map('sanitize_title', $items), static fn (string $v) => $v !== ''));
        }

        if ($items === []) {
            return null;
        }

        if (! $this->multiple && count($items) > 1) {
            throw new InvalidArgumentException(sprintf('`%s` accepts a single value.', $this->name));
        }

        return $this->multiple ? array_values(array_unique($items)) : $items[0];
    }

    protected function parseNumber(mixed $raw): float
    {
        if (is_bool($raw) || is_array($raw) || ! is_numeric(trim((string) $raw))) {
            throw new InvalidArgumentException(sprintf('`%s` must be a number.', $this->name));
        }

        $value = (float) trim((string) $raw);
        if (! is_finite($value)) {
            throw new InvalidArgumentException(sprintf('`%s` must be a finite number.', $this->name));
        }

        return $value;
    }

    protected function parseBoolean(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        if (is_int($raw)) {
            if ($raw === 1 || $raw === 0) {
                return $raw === 1;
            }
            throw new InvalidArgumentException(sprintf('`%s` must be `true` or `false`.', $this->name));
        }

        if (! is_string($raw)) {
            throw new InvalidArgumentException(sprintf('`%s` must be `true` or `false`.', $this->name));
        }

        $normalized = strtolower(trim($raw));

        return match ($normalized) {
            '1', 'true', 'yes' => true,
            '0', 'false', 'no' => false,
            default => throw new InvalidArgumentException(sprintf('`%s` must be `true` or `false`.', $this->name)),
        };
    }

    protected function parseDate(mixed $raw): string
    {
        if (! is_string($raw)) {
            throw new InvalidArgumentException(sprintf('`%s` must be a date in `YYYY-MM-DD` format.', $this->name));
        }

        $value = trim($raw);
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) || ! checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            throw new InvalidArgumentException(sprintf('`%s` must be a valid date in `YYYY-MM-DD` format.', $this->name));
        }

        return $value;
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function parseRange(mixed $raw): array
    {
        if (is_array($raw)) {
            $parts = [];
            foreach ($raw as $v) {
                if (! is_scalar($v)) {
                    throw new InvalidArgumentException(sprintf('`%s` must be a `min,max` range.', $this->name));
                }
                $parts[] = trim((string) $v);
            }
        } elseif (is_string($raw)) {
            $parts = array_map('trim', explode(',', $raw, 2));
        } else {
            throw new InvalidArgumentException(sprintf('`%s` must be a `min,max` range.', $this->name));
        }

        if (count($parts) !== 2 || ($parts[0] === '' && $parts[1] === '')) {
            throw new InvalidArgumentException(sprintf('`%s` must be a `min,max` range.', $this->name));
        }

        if (mb_strlen($parts[0]) > self::MAX_ITEM_LENGTH || mb_strlen($parts[1]) > self::MAX_ITEM_LENGTH) {
            throw new InvalidArgumentException(sprintf('Value for `%s` is too long (max %d characters).', $this->name, self::MAX_ITEM_LENGTH));
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * @return string[]
     */
    protected function normalizeItems(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_scalar($item)) {
                    $trimmed = trim((string) $item);
                    if ($trimmed !== '') {
                        $items[] = $trimmed;
                    }
                }
            }
        } elseif (is_scalar($raw)) {
            $string = trim((string) $raw);
            if ($string !== '') {
                $parts = $this->multiple ? explode(',', $string) : [$string];
                $items = array_values(array_filter(array_map('trim', $parts), static fn (string $v) => $v !== ''));
            }
        }

        if (count($items) > self::MAX_ITEMS) {
            throw new InvalidArgumentException(sprintf('Too many values for `%s` (max %d).', $this->name, self::MAX_ITEMS));
        }

        foreach ($items as $item) {
            if (mb_strlen($item) > self::MAX_ITEM_LENGTH) {
                throw new InvalidArgumentException(sprintf('Value for `%s` is too long (max %d characters).', $this->name, self::MAX_ITEM_LENGTH));
            }
        }

        return $items;
    }
}

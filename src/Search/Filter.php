<?php

namespace GeneroWP\Llms\Search;

use Closure;
use InvalidArgumentException;

/**
 * A query parameter an agent can pass to /.well-known/search to narrow results.
 *
 * Each filter knows how to validate its own input, describe itself in the
 * endpoint's usage documentation, and optionally apply itself to WP_Query args.
 */
class Filter
{
    public const TYPE_ENUM = 'enum';

    public const TYPE_TAXONOMY = 'taxonomy';

    public const TYPE_NUMBER = 'number';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_DATE = 'date';

    public const TYPE_RANGE = 'range';

    public const TYPE_STRING = 'string';

    /**
     * @param  string[]  $values  Allowed values for enum filters, or example values.
     * @param  (Closure(array<string, mixed>, mixed): array<string, mixed>)|null  $apply
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $type = self::TYPE_STRING,
        public readonly bool $multiple = false,
        public readonly array $values = [],
        public readonly string $description = '',
        protected readonly ?Closure $apply = null,
    ) {}

    /**
     * @param  string[]  $values
     * @param  (callable(array<string, mixed>, mixed): array<string, mixed>)|null  $apply
     */
    public static function enum(
        string $name,
        string $label,
        array $values,
        bool $multiple = false,
        string $description = '',
        ?callable $apply = null,
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_ENUM,
            multiple: $multiple,
            values: array_values($values),
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
        );
    }

    /**
     * A taxonomy filter matched by term slug(s).
     */
    public static function taxonomy(
        string $taxonomy,
        ?string $param = null,
        ?string $label = null,
        bool $multiple = true,
        string $description = '',
    ): self {
        $object = get_taxonomy($taxonomy);
        $resolvedLabel = $label ?? ($object ? (string) $object->labels->name : $taxonomy);

        return new self(
            name: $param ?? $taxonomy,
            label: $resolvedLabel,
            type: self::TYPE_TAXONOMY,
            multiple: $multiple,
            description: $description ?: sprintf('Filter by %s slug', strtolower($resolvedLabel)),
            apply: static function (array $args, mixed $value) use ($taxonomy): array {
                $terms = is_array($value) ? $value : [$value];
                $taxQuery = isset($args['tax_query']) && is_array($args['tax_query']) ? $args['tax_query'] : [];
                $taxQuery[] = [
                    'taxonomy' => $taxonomy,
                    'field' => 'slug',
                    'terms' => $terms,
                ];
                $args['tax_query'] = $taxQuery;

                return $args;
            },
        );
    }

    /**
     * @param  (callable(array<string, mixed>, float): array<string, mixed>)|null  $apply
     */
    public static function number(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_NUMBER,
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
        );
    }

    /**
     * @param  (callable(array<string, mixed>, bool): array<string, mixed>)|null  $apply
     */
    public static function boolean(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_BOOLEAN,
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
        );
    }

    /**
     * @param  (callable(array<string, mixed>, string): array<string, mixed>)|null  $apply
     */
    public static function date(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_DATE,
            description: $description ?: 'YYYY-MM-DD',
            apply: $apply ? Closure::fromCallable($apply) : null,
        );
    }

    /**
     * A `min,max` numeric or date range filter (e.g. for FacetWP sliders).
     *
     * @param  (callable(array<string, mixed>, array{0: string, 1: string}): array<string, mixed>)|null  $apply
     */
    public static function range(
        string $name,
        string $label,
        string $description = '',
        ?callable $apply = null,
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_RANGE,
            description: $description ?: 'min,max',
            apply: $apply ? Closure::fromCallable($apply) : null,
        );
    }

    /**
     * @param  (callable(array<string, mixed>, mixed): array<string, mixed>)|null  $apply
     */
    public static function string(
        string $name,
        string $label,
        bool $multiple = false,
        string $description = '',
        ?callable $apply = null,
    ): self {
        return new self(
            name: $name,
            label: $label,
            type: self::TYPE_STRING,
            multiple: $multiple,
            description: $description,
            apply: $apply ? Closure::fromCallable($apply) : null,
        );
    }

    /**
     * A post-meta comparison filter.
     */
    public static function meta(
        string $metaKey,
        ?string $param = null,
        ?string $label = null,
        string $compare = '=',
        string $metaType = 'CHAR',
        string $valueType = self::TYPE_STRING,
        string $description = '',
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
        );
    }

    /**
     * Parse and validate a raw query-string or JSON value.
     *
     * Returns null when the input is empty; throws InvalidArgumentException when invalid.
     */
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

    /**
     * Format a parsed filter value back to its canonical query-string representation.
     */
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
     * Apply this filter to WP_Query arguments.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function applyToQuery(array $args, mixed $value): array
    {
        return $this->apply ? ($this->apply)($args, $value) : $args;
    }

    /**
     * One-line Markdown description for the endpoint's usage doc.
     */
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

        return sprintf('- `%s`: %s', $this->name, $text);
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
                throw new InvalidArgumentException(sprintf(
                    'Invalid value `%s` for `%s`. Allowed: %s.',
                    $item,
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

        return (float) trim((string) $raw);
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
            $parts = array_values(array_map(static fn ($v) => trim((string) $v), $raw));
        } elseif (is_string($raw)) {
            $parts = array_map('trim', explode(',', $raw, 2));
        } else {
            throw new InvalidArgumentException(sprintf('`%s` must be a `min,max` range.', $this->name));
        }

        if (count($parts) !== 2 || ($parts[0] === '' && $parts[1] === '')) {
            throw new InvalidArgumentException(sprintf('`%s` must be a `min,max` range.', $this->name));
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * @return string[]
     */
    protected function normalizeItems(mixed $raw): array
    {
        if (is_array($raw)) {
            $values = [];
            foreach ($raw as $item) {
                if (is_scalar($item)) {
                    $trimmed = trim((string) $item);
                    if ($trimmed !== '') {
                        $values[] = $trimmed;
                    }
                }
            }

            return $values;
        }

        if (! is_scalar($raw)) {
            return [];
        }

        $string = trim((string) $raw);
        if ($string === '') {
            return [];
        }

        $parts = $this->multiple ? explode(',', $string) : [$string];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $v) => $v !== ''));
    }
}

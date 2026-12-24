<?php

namespace Vennacor\Metrics;

use Prometheus\Histogram;

final class Definition
{
    const MAX_LABEL_VALUE_LENGTH = 200;

    /**
     * @param  list<string>  $labelNames
     * @param  list<string>  $defaultLabelValues
     * @param  ?list<float>  $buckets
     */
    private function __construct(
        public readonly string $type,
        public readonly string $name,
        public readonly string $help,
        public readonly array $labelNames,
        public readonly array $defaultLabelValues,
        public readonly ?array $buckets,
    ) {}

    /**
     * @internal
     *
     * @param  list<string>  $labelNames
     * @param  array<string, mixed>  $defaultLabels
     * @param  ?array<mixed>  $buckets
     */
    public static function make(string $type, string $namespace, string $name, string $help, array $labelNames, array $defaultLabels, ?array $buckets = null): self
    {
        $fullName = $namespace.'_'.$name;

        if (! preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*\z/', $name) || ! preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*\z/', $fullName)) {
            throw new MetricsException("Invalid metric name [{$fullName}].");
        }

        foreach ([...$labelNames, ...array_keys($defaultLabels)] as $label) {
            $label = (string) $label;
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\z/', $label) || str_starts_with($label, '__')) {
                throw new MetricsException("Invalid label name [{$label}].");
            }
        }

        if ($collisions = array_intersect($labelNames, array_keys($defaultLabels))) {
            throw new MetricsException('Label ['.reset($collisions).'] collides with a default label.');
        }

        if ($type === Histogram::TYPE) {
            if (in_array('le', $labelNames, true)) {
                throw new MetricsException("Histogram [{$fullName}] cannot use the label [le].");
            }

            $buckets ??= Histogram::getDefaultBuckets();
            if (array_filter($buckets, fn ($b) => ! is_numeric($b))) {
                throw new MetricsException("Histogram [{$fullName}] buckets must be numbers.");
            }

            $buckets = array_map(floatval(...), array_values($buckets));
            $sorted = array_values(array_unique($buckets, SORT_NUMERIC));
            sort($sorted);
            if ($buckets === [] || $sorted !== $buckets || array_filter($buckets, fn ($b) => ! is_finite($b))) {
                throw new MetricsException("Histogram [{$fullName}] buckets must be non-empty, finite and strictly ascending.");
            }
        }

        return new self(
            $type,
            $fullName,
            str_replace(['\\', "\n"], ['\\\\', '\\n'], mb_scrub($help, 'UTF-8')),
            [...$labelNames, ...array_map('strval', array_keys($defaultLabels))],
            array_map(self::cast(...), array_values($defaultLabels)),
            $type === Histogram::TYPE ? $buckets : null,
        );
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $labels
     * @return list<string>
     */
    public function labelValues(array $labels): array
    {
        $own = array_slice($this->labelNames, 0, count($this->labelNames) - count($this->defaultLabelValues));

        if ($missing = array_diff($own, array_keys($labels))) {
            throw new MetricsException('Missing label ['.reset($missing)."] for metric [{$this->name}].");
        }

        if ($unknown = array_diff(array_keys($labels), $own)) {
            throw new MetricsException('Unknown label ['.reset($unknown)."] for metric [{$this->name}].");
        }

        return [...array_map(fn (string $label) => self::cast($labels[$label]), $own), ...$this->defaultLabelValues];
    }

    /**
     * @internal
     *
     * @param  list<string>  $labelValues
     * @return array<string, mixed>
     */
    public function data(array $labelValues, float $value): array
    {
        $data = [
            'name' => $this->name,
            'help' => $this->help,
            'type' => $this->type,
            'labelNames' => $this->labelNames,
            'labelValues' => $labelValues,
            'value' => $value,
        ];

        if ($this->buckets !== null) {
            $data['buckets'] = $this->buckets;
        }

        return $data;
    }

    /** @internal @return list<array{0: list<string>, 1: float}> */
    public function rows(mixed $result): array
    {
        $finite = fn (mixed $value): float => is_finite((float) $value)
            ? (float) $value
            : throw new MetricsException("Gauge [{$this->name}] cannot record a value that is not finite.");

        if (is_numeric($result)) {
            return [[$this->labelValues([]), $finite($result)]];
        }

        if (! is_array($result)) {
            throw new MetricsException("Gauge [{$this->name}] callback must return a number or a list of [value, labels] rows.");
        }

        return array_map(function ($row) use ($finite) {
            if (! is_array($row) || ! isset($row[0]) || ! is_numeric($row[0]) || ! is_array($row[1] ?? [])) {
                throw new MetricsException("Gauge [{$this->name}] callback returned an invalid row.");
            }

            return [$this->labelValues($row[1] ?? []), $finite($row[0])];
        }, array_values($result));
    }

    /** @internal */
    public static function cast(mixed $value): string
    {
        $value = match (true) {
            $value instanceof \BackedEnum => $value->value,
            is_bool($value) => $value ? 'true' : 'false',
            ! is_null($value) && ! is_scalar($value) && ! $value instanceof \Stringable => throw new MetricsException('Label values must be scalar, null, Stringable or a BackedEnum, got '.get_debug_type($value).'.'),
            default => $value,
        };

        return mb_substr(mb_scrub((string) $value, 'UTF-8'), 0, self::MAX_LABEL_VALUE_LENGTH, 'UTF-8');
    }
}

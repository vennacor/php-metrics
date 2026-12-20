<?php

namespace Vennacor\Metrics;

use Prometheus\Histogram;

/** @internal */
final class Exposition
{
    /** @param  array{name: string, help: string, type: string, labelNames: list<string>, buckets?: list<mixed>, series: list<array{0: list<mixed>, 1: mixed, 2?: mixed}>}  $family */
    public static function render(array $family): string
    {
        $name = $family['name'];
        $out = "# HELP {$name} {$family['help']}\n# TYPE {$name} {$family['type']}\n";

        foreach ($family['series'] as $series) {
            if ($family['type'] !== Histogram::TYPE) {
                $out .= self::sample($family['labelNames'], $name, [], $series[0], $series[1]);

                continue;
            }

            foreach ($family['buckets'] ?? [] as $i => $le) {
                $out .= self::sample($family['labelNames'], $name.'_bucket', ['le'], [...$series[0], $le], $series[1][$i]);
            }
            $out .= self::sample($family['labelNames'], $name.'_count', [], $series[0], end($series[1]));
            $out .= self::sample($family['labelNames'], $name.'_sum', [], $series[0], $series[2] ?? null);
        }

        return $out;
    }

    /**
     * @param  list<string>  $familyLabels
     * @param  list<string>  $sampleLabels
     * @param  list<mixed>  $values
     */
    private static function sample(array $familyLabels, string $name, array $sampleLabels, array $values, mixed $value): string
    {
        $value = is_float($value) && is_infinite($value) ? ($value > 0 ? '+Inf' : '-Inf') : (string) $value;
        $names = [...$familyLabels, ...$sampleLabels];

        try {
            if ($names === []) {
                return "{$name} {$value}\n";
            }

            $labels = [];
            foreach (array_combine($names, $values) as $label => $labelValue) {
                $labels[] = $label.'="'.str_replace(['\\', "\n", '"'], ['\\\\', '\\n', '\\"'], (string) $labelValue).'"';
            }

            return $name.'{'.implode(',', $labels).'} '.$value."\n";
        } catch (\Throwable $e) {
            return "# Error: {$e->getMessage()}\n#   Labels: ".json_encode($names)."\n#   Values: ".json_encode($values)."\n";
        }
    }
}

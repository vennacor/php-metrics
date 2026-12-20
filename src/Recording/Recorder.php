<?php

namespace Vennacor\Metrics\Recording;

use Vennacor\Metrics\Definition;
use Vennacor\Metrics\MetricsException;

/** @internal */
interface Recorder
{
    /**
     * @param  list<string>  $labelValues
     * @return list<MetricsException> writes the series limit dropped
     */
    public function increment(Definition $d, array $labelValues, float $by): array;

    /**
     * @param  list<string>  $labelValues
     * @return list<MetricsException> writes the series limit dropped
     */
    public function set(Definition $d, array $labelValues, float $value): array;

    /**
     * @param  list<string>  $labelValues
     * @return list<MetricsException> writes the series limit dropped
     */
    public function observe(Definition $d, array $labelValues, float $value): array;

    /** @param  list<array{0: list<string>, 1: float}>  $rows */
    public function replace(Definition $d, array $rows): void;

    /** @return list<MetricsException> writes the series limit dropped */
    public function flush(): array;
}

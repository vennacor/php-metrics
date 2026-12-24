<?php

namespace Vennacor\Metrics\Storage;

use Prometheus\Storage\Adapter;

/** @internal */
interface Storage extends Adapter
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{0: list<string>, 1: float}>  $rows
     */
    public function replaceGauge(array $data, array $rows): void;

    public function forget(string $name): bool;

    /**
     * @param  array<string, mixed>  $data
     * @return mixed 1 when stored, 0 when over the series limit, -1 when the stored labels or buckets differ, [-2, found] when the layout key holds anything but 1
     */
    public function write(array $data, int $limit, int $now): mixed;

    public function prune(int $before): int;

    /** @return iterable<array{name: string, help: string, type: string, labelNames: list<string>, buckets?: list<mixed>, series: list<array{0: list<mixed>, 1: mixed, 2?: mixed}>}> histogram series are [labels, cumulative bucket counts, sum] */
    public function families(): iterable;

    /** @return list<mixed> */
    public function pipeline(\Closure $writes): array;
}

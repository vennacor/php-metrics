<?php

namespace Vennacor\Metrics;

/** @internal */
interface Settings
{
    public function namespace(): string;

    public function prefix(): string;

    /** @return array<string, mixed> */
    public function defaultLabels(): array;

    /** @return ?list<float> per-metric override from `buckets`, by short name */
    public function buckets(string $name): ?array;

    /** @return ?list<float> */
    public function histogramBuckets(): ?array;

    /** `series_limits[$name] ?? max_series`, by short name */
    public function seriesLimit(string $name): int;

    public function strict(): bool;

    public function now(): int;

    public function report(\Throwable $e): void;
}

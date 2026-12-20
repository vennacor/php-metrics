<?php

namespace Vennacor\Metrics\Recording;

use Prometheus\Storage\Adapter;
use Vennacor\Metrics\Definition;
use Vennacor\Metrics\MetricsException;

/** @internal */
final class BufferedRecorder implements Recorder
{
    const MAX_BUFFERED = 1000;

    private int $buffered = 0;

    private bool $flushing = false;

    /** @var array<string, array{0: Definition, 1: list<string>, 2: ?float, 3: float}> */
    private array $totals = [];

    /** @var array<string, array{0: Definition, 1: list<string>, 2: list<float>}> */
    private array $observations = [];

    public function __construct(private readonly DirectRecorder $direct) {}

    public function increment(Definition $d, array $labelValues, float $by): array
    {
        $key = $this->key($d, $labelValues);
        isset($this->totals[$key]) || $this->buffered++;
        $this->totals[$key] ??= [$d, $labelValues, null, 0.0];
        $this->totals[$key][3] += $by;

        return $this->flushWhenFull();
    }

    public function set(Definition $d, array $labelValues, float $value): array
    {
        $key = $this->key($d, $labelValues);
        isset($this->totals[$key]) || $this->buffered++;
        $this->totals[$key] = [$d, $labelValues, $value, 0.0];

        return $this->flushWhenFull();
    }

    public function observe(Definition $d, array $labelValues, float $value): array
    {
        $key = $this->key($d, $labelValues);
        $this->observations[$key] ??= [$d, $labelValues, []];
        $this->observations[$key][2][] = $value;
        $this->buffered++;

        return $this->flushWhenFull();
    }

    public function replace(Definition $d, array $rows): void
    {
        $this->direct->replace($d, $rows);
    }

    public function flush(): array
    {
        if ($this->flushing) {
            return [];
        }

        $writes = [];

        foreach ($this->totals as [$d, $labels, $set, $delta]) {
            $writes[] = $set === null
                ? [$d, $labels, $delta, Adapter::COMMAND_INCREMENT_FLOAT]
                : [$d, $labels, $set + $delta, Adapter::COMMAND_SET];
        }

        foreach ($this->observations as [$d, $labels, $values]) {
            foreach ($values as $value) {
                $writes[] = [$d, $labels, $value, Adapter::COMMAND_INCREMENT_FLOAT];
            }
        }

        $this->totals = $this->observations = [];
        $this->buffered = 0;
        $this->flushing = true;

        try {
            return $this->direct->write($writes);
        } finally {
            $this->flushing = false;
        }
    }

    /** @return list<MetricsException> */
    private function flushWhenFull(): array
    {
        return $this->buffered >= self::MAX_BUFFERED ? $this->flush() : [];
    }

    private function key(Definition $d, array $labelValues): string
    {
        return $d->type."\0".$d->name."\0".implode("\0", $labelValues);
    }
}

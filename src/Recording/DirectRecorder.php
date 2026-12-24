<?php

namespace Vennacor\Metrics\Recording;

use Prometheus\Storage\Adapter;
use Vennacor\Metrics\Definition;
use Vennacor\Metrics\Guard;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Settings;
use Vennacor\Metrics\Storage\Storage;

/** @internal */
final class DirectRecorder implements Recorder
{
    private ?Storage $resolved = null;

    /** @var array<string, MetricsException> */
    private array $rejected = [];

    private int $rejectedAt = 0;

    public function __construct(private readonly \Closure $storage, private readonly Guard $guard, private readonly Settings $settings) {}

    public function increment(Definition $d, array $labelValues, float $by): array
    {
        return $this->write([[$d, $labelValues, $by, Adapter::COMMAND_INCREMENT_FLOAT]]);
    }

    public function set(Definition $d, array $labelValues, float $value): array
    {
        return $this->write([[$d, $labelValues, $value, Adapter::COMMAND_SET]]);
    }

    public function observe(Definition $d, array $labelValues, float $value): array
    {
        return $this->write([[$d, $labelValues, $value, Adapter::COMMAND_INCREMENT_FLOAT]]);
    }

    public function replace(Definition $d, array $rows): void
    {
        $this->guard->run(function () use ($d, $rows) {
            $this->storage()->replaceGauge($d->data([], 0), $rows);
            unset($this->rejected[$d->name]);
        });
    }

    /**
     * @param  list<array{0: Definition, 1: list<string>, 2: float, 3: int}>  $writes
     * @return list<MetricsException>
     */
    public function write(array $writes): array
    {
        $now = $this->settings->now();

        if ($now - $this->rejectedAt >= 60) {
            $this->rejected = [];
            $this->rejectedAt = $now;
        }

        $dropped = [];

        foreach ($writes as $i => [$d, $labelValues]) {
            if ($e = $this->rejected[$d->name] ?? $this->rejected[$this->key($d, $labelValues)] ?? null) {
                $dropped[] = $e;
                unset($writes[$i]);
            }
        }

        $writes = array_values($writes);

        $results = $writes ? $this->guard->run(function () use ($writes, $now) {
            $results = $this->storage()->pipeline(fn () => array_map(
                fn (array $w) => $this->storage()->write($w[0]->data($w[1], $w[2]) + ['command' => $w[3]], $this->limit($w[0]), $now),
                $writes,
            ));

            foreach ($results as $result) {
                if (is_array($result)) {
                    throw MetricsException::unsupportedLayout($result[1]);
                }
            }

            return $results;
        }) : [];

        foreach ((array) $results as $i => $result) {
            [$d, $labelValues] = $writes[$i];

            if ($result === 0) {
                $dropped[] = $this->rejected[$this->key($d, $labelValues)] = new MetricsException(
                    "Metric [{$this->shortName($d)}] reached its limit of {$this->limit($d)} series, so new label combinations are dropped."
                );
            } elseif ($result === -1) {
                $dropped[] = $this->rejected[$d->name] = new MetricsException(
                    "Metric [{$this->shortName($d)}] is stored with different labels or buckets. Call forget() to change them."
                );
            }
        }

        return $dropped;
    }

    public function flush(): array
    {
        return [];
    }

    private function limit(Definition $d): int
    {
        return $this->settings->seriesLimit($this->shortName($d));
    }

    private function shortName(Definition $d): string
    {
        return substr($d->name, strlen($this->settings->namespace()) + 1);
    }

    /** @param  list<string>  $labelValues */
    private function key(Definition $d, array $labelValues): string
    {
        return $d->name."\0".json_encode($labelValues);
    }

    private function storage(): Storage
    {
        return $this->resolved ??= ($this->storage)();
    }
}

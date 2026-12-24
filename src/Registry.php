<?php

namespace Vennacor\Metrics;

use PHPUnit\Framework\Assert;
use Predis\Client;
use Prometheus\Counter;
use Prometheus\Gauge;
use Prometheus\Histogram;
use Vennacor\Metrics\Recording\BufferedRecorder;
use Vennacor\Metrics\Recording\DirectRecorder;
use Vennacor\Metrics\Recording\Recorder;
use Vennacor\Metrics\Storage\Storage;
use Vennacor\Metrics\Storage\StorageFactory;
use Vennacor\Metrics\Testing\RecorderFake;

final class Registry
{
    /** @var array<string, Definition> */
    private array $definitions = [];

    private ?bool $strict = null;

    /** @internal @param \Closure(): Storage $storage */
    public function __construct(
        private Recorder $recorder,
        private readonly Guard $guard,
        private readonly Settings $settings,
        private readonly \Closure $storage,
    ) {}

    /** @param \Redis|\RedisCluster|Client|\Closure $redis a client, or a closure returning one */
    public static function connect(\Redis|\RedisCluster|Client|\Closure $redis, array $config): self
    {
        $settings = new ArraySettings($config);
        $guard = new Guard($settings);
        $resolved = null;
        $storage = function () use ($redis, $settings, &$resolved): Storage {
            return $resolved ??= StorageFactory::make($redis instanceof \Closure ? $redis() : $redis, $settings->prefix());
        };
        $recorder = new DirectRecorder($storage, $guard, $settings);

        $registry = new self($settings->buffer ? new BufferedRecorder($recorder) : $recorder, $guard, $settings, $storage);

        if ($settings->buffer) {
            register_shutdown_function(function () use ($registry) {
                try {
                    $registry->flush();
                } catch (\Throwable) {
                }
            });
        }

        return $registry;
    }

    /** @param  list<string>  $labels */
    public function counter(string $name, string $help, array $labels = []): Definition
    {
        return $this->define(Counter::TYPE, $name, $help, $labels) ?? $this->dropped(Counter::TYPE);
    }

    /** @param  list<string>  $labels */
    public function gauge(string $name, string $help, array $labels = []): Definition
    {
        return $this->define(Gauge::TYPE, $name, $help, $labels) ?? $this->dropped(Gauge::TYPE);
    }

    /** @param  ?list<float>  $buckets */
    public function histogram(string $name, string $help, array $labels = [], ?array $buckets = null): Definition
    {
        return $this->define(Histogram::TYPE, $name, $help, $labels, $this->settings->buckets($name) ?? $buckets ?? $this->settings->histogramBuckets()) ?? $this->dropped(Histogram::TYPE);
    }

    /**
     * @internal call before the metric is recorded, with resolved buckets
     *
     * @param  list<string>  $labels
     * @param  ?list<float>  $buckets
     */
    public function replaceDefinition(string $type, string $name, string $help, array $labels, ?array $buckets = null): Definition
    {
        return $this->define($type, $name, $help, $labels, $buckets, true) ?? $this->dropped($type);
    }

    /** @param  array<string, mixed>  $labels */
    public function inc(string $name, array $labels = [], float $by = 1): void
    {
        $this->record($name, [Counter::TYPE, Gauge::TYPE], $labels, $by, function (Definition $d, array $values) use ($by) {
            if ($d->type === Counter::TYPE && $by < 0) {
                throw new MetricsException("Counter [{$d->name}] cannot be decremented.");
            }

            return $this->recorder->increment($d, $values, $by);
        });
    }

    /** @param  array<string, mixed>  $labels */
    public function dec(string $name, array $labels = [], float $by = 1): void
    {
        $this->record($name, [Gauge::TYPE], $labels, $by, fn (Definition $d, array $values) => $this->recorder->increment($d, $values, -$by));
    }

    /** @param  array<string, mixed>  $labels */
    public function set(string $name, float $value, array $labels = []): void
    {
        $this->record($name, [Gauge::TYPE], $labels, $value, fn (Definition $d, array $values) => $this->recorder->set($d, $values, $value));
    }

    /** @param  array<string, mixed>  $labels */
    public function observe(string $name, float $value, array $labels = []): void
    {
        $this->record($name, [Histogram::TYPE], $labels, $value, fn (Definition $d, array $values) => $this->recorder->observe($d, $values, $value));
    }

    /** @param  array<string, mixed>  $labels */
    public function time(string $name, \Closure $callback, array $labels = []): mixed
    {
        $start = hrtime(true);

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            try {
                $this->observe($name, (hrtime(true) - $start) / 1e9, $labels);
            } catch (MetricsException) {
            }

            throw $e;
        }

        $this->observe($name, (hrtime(true) - $start) / 1e9, $labels);

        return $result;
    }

    /** @param  list<array{0: int|float|string, 1?: array<string, mixed>}>  $rows  [value, labels] rows */
    public function replace(string $name, array $rows): void
    {
        try {
            $d = $this->definitionFor($name, [Gauge::TYPE]);
            $this->recorder->replace($d, $d->rows($rows));
        } catch (MetricsException $e) {
            $this->fail($e);
        }
    }

    public function render(): string
    {
        $out = '';

        foreach ($this->families() as $family) {
            $out .= Exposition::render($family);
        }

        return $out === '' ? "\n" : $out;
    }

    /** @internal */
    public function families(): iterable
    {
        return $this->storage()->families();
    }

    public function prune(int $olderThanSeconds): int
    {
        return $this->storage()->prune($this->settings->now() - $olderThanSeconds);
    }

    public function forget(string $name): bool
    {
        return $this->storage()->forget($this->settings->namespace().'_'.$name);
    }

    public function wipe(): void
    {
        $this->storage()->wipeStorage();
    }

    public function flush(): void
    {
        foreach ($this->recorder->flush() as $e) {
            $this->report($e);
        }
    }

    public function definition(string $name): ?Definition
    {
        return $this->definitions[$name] ?? null;
    }

    /** @return array<string, Definition> */
    public function definitions(): array
    {
        return $this->definitions;
    }

    public function fake(): RecorderFake
    {
        $this->useRecorder($fake = new RecorderFake($this), true);

        return $fake;
    }

    /** @param  ?array<string, mixed>  $labels */
    public function assertIncremented(string $name, ?array $labels = null, ?float $by = null): void
    {
        $this->faked()->assertIncremented($name, $labels, $by);
    }

    /** @param  ?array<string, mixed>  $labels */
    public function assertSet(string $name, float $value, ?array $labels = null): void
    {
        $this->faked()->assertSet($name, $value, $labels);
    }

    /** @param  ?array<string, mixed>  $labels */
    public function assertObserved(string $name, ?array $labels = null, ?int $times = null): void
    {
        $this->faked()->assertObserved($name, $labels, $times);
    }

    public function assertNothingRecorded(): void
    {
        $this->faked()->assertNothingRecorded();
    }

    /** @internal */
    public function recorder(): Recorder
    {
        return $this->recorder;
    }

    /** @internal */
    public function useRecorder(Recorder $recorder, bool $strict): void
    {
        $this->recorder = $recorder;
        $this->strict = $strict;
    }

    /** @internal */
    public function storage(): Storage
    {
        return ($this->storage)();
    }

    /** @internal throws when strict, otherwise reports once per message per hour */
    public function fail(MetricsException $e): void
    {
        if ($this->strict ?? $this->settings->strict()) {
            throw $e;
        }

        $this->report($e);
    }

    /** @internal the settings' reporter, with anything it throws swallowed */
    public function report(\Throwable $e): void
    {
        if ($e instanceof MetricsException && ! $this->guard->once('reported:'.$e->getMessage(), 3600)) {
            return;
        }

        try {
            $this->settings->report($e);
        } catch (\Throwable) {
        }
    }

    private function faked(): RecorderFake
    {
        if (! $this->recorder instanceof RecorderFake) {
            Assert::fail('Metrics is not faked. Call Metrics::fake() first.');
        }

        return $this->recorder;
    }

    /** @param  ?list<float>  $buckets */
    private function define(string $type, string $name, string $help, array $labels, ?array $buckets = null, bool $replace = false): ?Definition
    {
        try {
            $new = Definition::make($type, $this->settings->namespace(), $name, $help, $labels, $this->settings->defaultLabels(), $buckets);
        } catch (MetricsException $e) {
            $this->fail($e);

            return null;
        }

        $first = $this->definitions[$name] ?? null;

        if ($replace || $first === null) {
            return $this->definitions[$name] = $new;
        }

        if ([$first->type, $first->labelNames, $first->buckets] !== [$new->type, $new->labelNames, $new->buckets]) {
            $this->fail(new MetricsException("Metric [{$name}] is already defined differently."));
        }

        return $first;
    }

    private function dropped(string $type): Definition
    {
        return Definition::make($type, 'invalid', 'dropped', '', [], []);
    }

    /** @param  list<string>  $types */
    private function record(string $name, array $types, array $labels, float $value, \Closure $write): void
    {
        try {
            $d = $this->definitionFor($name, $types);

            if (! is_finite($value)) {
                throw new MetricsException("Metric [{$name}] cannot record a value that is not finite.");
            }

            foreach ($write($d, $d->labelValues($labels)) as $dropped) {
                $this->fail($dropped);
            }
        } catch (MetricsException $e) {
            $this->fail($e);
        }
    }

    /** @param  list<string>  $types */
    private function definitionFor(string $name, array $types): Definition
    {
        $d = $this->definitions[$name] ?? throw new MetricsException("Unknown metric [{$name}].");

        if (! in_array($d->type, $types, true)) {
            throw new MetricsException("Metric [{$name}] is a {$d->type}, which does not support this operation.");
        }

        return $d;
    }
}

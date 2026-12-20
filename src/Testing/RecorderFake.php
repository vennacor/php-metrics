<?php

namespace Vennacor\Metrics\Testing;

use PHPUnit\Framework\Assert;
use Vennacor\Metrics\Definition;
use Vennacor\Metrics\Recording\Recorder;
use Vennacor\Metrics\Registry;

final class RecorderFake implements Recorder
{
    /** @var list<array{0: string, 1: Definition, 2: array<string, string>, 3: float}> */
    private array $calls = [];

    /** @internal */
    public function __construct(private Registry $metrics) {}

    /** @internal */
    public function increment(Definition $d, array $labelValues, float $by): array
    {
        $this->calls[] = ['increment', $d, array_combine($d->labelNames, $labelValues), $by];

        return [];
    }

    /** @internal */
    public function set(Definition $d, array $labelValues, float $value): array
    {
        $this->calls[] = ['set', $d, array_combine($d->labelNames, $labelValues), $value];

        return [];
    }

    /** @internal */
    public function observe(Definition $d, array $labelValues, float $value): array
    {
        $this->calls[] = ['observe', $d, array_combine($d->labelNames, $labelValues), $value];

        return [];
    }

    /** @internal */
    public function replace(Definition $d, array $rows): void
    {
        foreach ($rows as [$labelValues, $value]) {
            $this->calls[] = ['replace', $d, array_combine($d->labelNames, $labelValues), $value];
        }
    }

    /** @internal */
    public function flush(): array
    {
        return [];
    }

    public function assertIncremented(string $name, ?array $labels = null, ?float $by = null): void
    {
        $matches = array_filter($this->matching('increment', $name, $labels), fn (array $call) => $call[3] > 0);

        Assert::assertNotEmpty($matches, "Metric [{$name}] was not incremented.");

        if ($by !== null) {
            Assert::assertEqualsWithDelta($by, array_sum(array_column($matches, 3)), 1e-9, "Metric [{$name}] was not incremented by {$by}.");
        }
    }

    public function assertSet(string $name, float $value, ?array $labels = null): void
    {
        $matches = $this->matching(['set', 'replace'], $name, $labels);

        Assert::assertNotEmpty($matches, "Metric [{$name}] was never set.");
        Assert::assertEqualsWithDelta($value, end($matches)[3], 1e-9, "Metric [{$name}] was not last set to {$value}.");
    }

    public function assertObserved(string $name, ?array $labels = null, ?int $times = null): void
    {
        $matches = $this->matching('observe', $name, $labels);

        Assert::assertNotEmpty($matches, "Metric [{$name}] was never observed.");

        if ($times !== null) {
            Assert::assertCount($times, $matches, "Metric [{$name}] was not observed {$times} time(s).");
        }
    }

    public function assertNothingRecorded(): void
    {
        Assert::assertEmpty($this->calls, 'Metrics were recorded.');
    }

    /** @return list<array{0: string, 1: Definition, 2: array<string, string>, 3: float}> */
    private function matching(string|array $type, string $name, ?array $labels): array
    {
        $definition = $this->metrics->definition($name);

        Assert::assertNotNull($definition, "Metric [{$name}] is not defined.");

        return array_values(array_filter($this->calls, function (array $call) use ($type, $definition, $labels) {
            if (! in_array($call[0], (array) $type, true) || $call[1]->name !== $definition->name) {
                return false;
            }

            foreach ($labels ?? [] as $key => $value) {
                if (! isset($call[2][$key]) || $call[2][$key] !== Definition::cast($value)) {
                    return false;
                }
            }

            return true;
        }));
    }
}

<?php

namespace Vennacor\Metrics\Tests;

use PHPUnit\Framework\AssertionFailedError;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Registry;
use Vennacor\Metrics\Tests\Fixtures\Flavor;

class FakeTest extends TestCase
{
    public function test_fake_records_without_redis(): void
    {
        $metrics = Registry::connect(fn () => throw new \RedisException('unreachable'), [
            'namespace' => 'app',
            'prefix' => 'metrics:',
            'strict' => true,
        ]);
        $metrics->fake();
        $metrics->counter('jobs', 'Jobs', ['status']);

        $metrics->inc('jobs', ['status' => 'ok']);

        $metrics->assertIncremented('jobs', ['status' => 'ok']);
    }

    public function test_assert_incremented_matches_label_subset_and_sum(): void
    {
        $metrics = $this->registry();
        $metrics->fake();
        $metrics->counter('jobs', 'Jobs', ['status']);
        $metrics->inc('jobs', ['status' => 'ok']);
        $metrics->inc('jobs', ['status' => 'ok']);
        $metrics->inc('jobs', ['status' => 'failed']);

        $metrics->assertIncremented('jobs', ['status' => 'ok'], 2);
        $metrics->assertIncremented('jobs');

        $this->expectException(AssertionFailedError::class);
        $metrics->assertIncremented('jobs', ['status' => 'ok'], 3);
    }

    public function test_assert_incremented_ignores_decrements(): void
    {
        $metrics = $this->registry();
        $metrics->fake();
        $metrics->gauge('depth', 'Depth');
        $metrics->dec('depth');

        $this->expectException(AssertionFailedError::class);
        $metrics->assertIncremented('depth');
    }

    public function test_assert_incremented_fails_when_never_incremented(): void
    {
        $metrics = $this->registry();
        $metrics->fake();
        $metrics->counter('jobs', 'Jobs');

        $this->expectException(AssertionFailedError::class);
        $metrics->assertIncremented('jobs');
    }

    public function test_assert_set_uses_last_value(): void
    {
        $metrics = $this->registry();
        $metrics->fake();
        $metrics->gauge('depth', 'Depth');
        $metrics->set('depth', 5);
        $metrics->set('depth', 7);

        $metrics->assertSet('depth', 7);

        $this->expectException(AssertionFailedError::class);
        $metrics->assertSet('depth', 5);
    }

    public function test_assert_observed_times(): void
    {
        $metrics = $this->registry();
        $metrics->fake();
        $metrics->histogram('latency', 'Latency', ['route']);
        $metrics->observe('latency', 0.1, ['route' => 'a']);
        $metrics->observe('latency', 0.2, ['route' => 'a']);
        $metrics->observe('latency', 0.2, ['route' => 'b']);

        $metrics->assertObserved('latency', ['route' => 'a'], 2);
        $metrics->assertObserved('latency');

        $this->expectException(AssertionFailedError::class);
        $metrics->assertObserved('latency', ['route' => 'a'], 3);
    }

    public function test_assert_nothing_recorded(): void
    {
        $metrics = $this->registry();
        $metrics->fake();
        $metrics->counter('jobs', 'Jobs');

        $metrics->assertNothingRecorded();

        $metrics->inc('jobs');

        $this->expectException(AssertionFailedError::class);
        $metrics->assertNothingRecorded();
    }

    public function test_fake_is_strict_about_unknown_metrics(): void
    {
        $metrics = $this->registry(['strict' => false, 'report' => fn () => null]);
        $metrics->fake();

        $this->expectException(MetricsException::class);
        $metrics->inc('missing');
    }

    public function test_assertion_without_fake_explains_itself(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Metrics::fake()');
        $this->registry()->assertNothingRecorded();
    }

    public function test_assertions_cast_bool_enum_and_null_labels(): void
    {
        $metrics = $this->registry();
        $metrics->fake();
        $metrics->counter('x', 'X', ['flag', 'flavor', 'note']);
        $metrics->inc('x', ['flag' => true, 'flavor' => Flavor::Foo, 'note' => null]);

        $metrics->assertIncremented('x', ['flag' => true, 'flavor' => Flavor::Foo, 'note' => null], 1);

        $this->expectException(AssertionFailedError::class);
        $metrics->assertIncremented('x', ['flag' => false]);
    }

    public function test_fake_keeps_the_first_definition(): void
    {
        $metrics = $this->registry(['strict' => false, 'report' => fn () => null]);
        $metrics->fake();
        $first = $metrics->counter('jobs', 'Jobs', ['status']);
        $this->assertSame($first, $metrics->counter('jobs', 'Jobs', ['status']));

        try {
            $metrics->counter('jobs', 'Jobs', ['queue']);
            $this->fail('Expected a MetricsException.');
        } catch (MetricsException $e) {
            $this->assertSame('Metric [jobs] is already defined differently.', $e->getMessage());
        }

        $metrics->inc('jobs', ['status' => 'ok']);
        $metrics->assertIncremented('jobs', ['status' => 'ok'], 1);
    }
}

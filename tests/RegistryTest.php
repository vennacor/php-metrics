<?php

namespace Vennacor\Metrics\Tests;

use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Registry;
use Vennacor\Metrics\Tests\Fixtures\Pure;

class RegistryTest extends TestCase
{
    /** @var list<\Throwable> */
    private array $reported = [];

    /** @param array<string, mixed> $config */
    private function lenient(array $config = []): Registry
    {
        return $this->registry(['strict' => false, 'report' => fn (\Throwable $e) => $this->reported[] = $e] + $config);
    }

    private function assertMetricsException(\Closure $fn): void
    {
        try {
            $fn();
            $this->fail('Expected a MetricsException.');
        } catch (MetricsException) {
        }
    }

    public function test_inc_renders_counter_with_default_labels(): void
    {
        $metrics = $this->registry();
        $metrics->counter('jobs', 'Jobs', ['status']);
        $metrics->inc('jobs', ['status' => 'ok']);
        $metrics->inc('jobs', ['status' => 'ok']);

        $this->assertStringContainsString('# TYPE app_jobs counter', $this->rendered($metrics));
        $this->assertStringContainsString('app_jobs{status="ok",environment="testing"} 2', $this->rendered($metrics));
    }

    public function test_inc_by_amount(): void
    {
        $metrics = $this->registry();
        $metrics->counter('bytes', 'Bytes');
        $metrics->inc('bytes', by: 2.5);

        $this->assertStringContainsString('app_bytes{environment="testing"} 2.5', $this->rendered($metrics));
    }

    public function test_set_inc_dec_on_gauge(): void
    {
        $metrics = $this->registry();
        $metrics->gauge('depth', 'Depth');
        $metrics->set('depth', 5);
        $metrics->inc('depth', by: 2);
        $metrics->dec('depth');

        $this->assertStringContainsString('app_depth{environment="testing"} 6', $this->rendered($metrics));
    }

    public function test_observe_histogram_buckets(): void
    {
        $metrics = $this->registry();
        $metrics->histogram('size', 'Size', [], [1, 5]);
        $metrics->observe('size', 3);

        $out = $this->rendered($metrics);
        $this->assertStringContainsString('app_size_bucket{environment="testing",le="1"} 0', $out);
        $this->assertStringContainsString('app_size_bucket{environment="testing",le="5"} 1', $out);
        $this->assertStringContainsString('app_size_count{environment="testing"} 1', $out);
        $this->assertStringContainsString('app_size_sum{environment="testing"} 3', $out);
    }

    public function test_time_observes_duration_and_returns_result(): void
    {
        $metrics = $this->registry();
        $metrics->histogram('dur', 'Dur');

        $this->assertSame('x', $metrics->time('dur', fn () => 'x'));
        $this->assertStringContainsString('app_dur_count{environment="testing"} 1', $this->rendered($metrics));
    }

    public function test_time_observes_and_rethrows_when_callback_throws(): void
    {
        $metrics = $this->registry();
        $metrics->histogram('dur', 'Dur');

        try {
            $metrics->time('dur', fn () => throw new \RuntimeException('boom'));
            $this->fail('not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertStringContainsString('app_dur_count{environment="testing"} 1', $this->rendered($metrics));
    }

    public function test_time_keeps_callback_exception_when_metric_is_unknown(): void
    {
        $this->expectExceptionMessage('boom');

        $this->registry()->time('undefined', fn () => throw new \DomainException('boom'));
    }

    public function test_unknown_metric_throws_when_strict(): void
    {
        $this->expectException(MetricsException::class);

        $this->registry()->inc('missing');
    }

    public function test_wrong_type_throws_when_strict(): void
    {
        $metrics = $this->registry();
        $metrics->counter('c', 'C');

        try {
            $metrics->observe('c', 1);
            $this->fail('observe');
        } catch (MetricsException) {
        }

        $this->expectException(MetricsException::class);
        $metrics->dec('c');
    }

    public function test_negative_counter_increment_throws_when_strict(): void
    {
        $metrics = $this->registry();
        $metrics->counter('c', 'C');

        $this->expectException(MetricsException::class);
        $metrics->inc('c', by: -1);
    }

    public function test_errors_are_reported_and_dropped_when_not_strict(): void
    {
        $this->lenient()->inc('missing');

        $this->assertCount(1, $this->reported);
        $this->assertInstanceOf(MetricsException::class, $this->reported[0]);
    }

    public function test_redis_down_does_not_throw_and_reports_once(): void
    {
        $metrics = Registry::connect(fn () => throw new \RedisException('down'), [
            'namespace' => 'app',
            'prefix' => 'metrics:',
            'strict' => true,
            'report' => fn (\Throwable $e) => $this->reported[] = $e,
        ]);

        $metrics->counter('c', 'C');
        for ($i = 0; $i < 1000; $i++) {
            $metrics->inc('c');
        }

        $this->assertCount(1, $this->reported);
    }

    public function test_pure_enum_label_is_reported_not_thrown_when_not_strict(): void
    {
        $metrics = $this->lenient();
        $metrics->counter('c', 'C', ['kind']);
        $metrics->inc('c', ['kind' => Pure::A]);

        $this->assertCount(1, $this->reported);
        $this->assertInstanceOf(MetricsException::class, $this->reported[0]);
    }

    public function test_invalid_gauge_definition_is_never_registered_when_not_strict(): void
    {
        $metrics = $this->lenient();
        $metrics->gauge('bad name', 'G');

        $this->assertNull($metrics->definition('bad name'));
        $this->assertCount(1, $this->reported);
    }

    public function test_failing_metric_is_reported_once_when_not_strict(): void
    {
        $metrics = $this->lenient();
        $metrics->counter('bad name', 'C');
        for ($i = 0; $i < 100; $i++) {
            $metrics->inc('bad name');
        }

        $this->assertCount(2, $this->reported);
    }

    public function test_new_series_past_the_limit_throw_when_strict(): void
    {
        $metrics = $this->registry(['max_series' => 2]);
        $metrics->counter('c', 'C', ['user']);
        $metrics->inc('c', ['user' => 1]);
        $metrics->inc('c', ['user' => 2]);

        try {
            $metrics->inc('c', ['user' => 3]);
            $this->fail('Expected the series limit to throw.');
        } catch (MetricsException $e) {
            $this->assertStringContainsString('limit of 2 series', $e->getMessage());
        }

        $metrics->inc('c', ['user' => 1]);
        $this->assertStringContainsString('app_c{user="1",environment="testing"} 2', $this->rendered($metrics));
        $this->assertStringNotContainsString('user="3"', $this->rendered($metrics));
    }

    public function test_series_limit_is_reported_once_when_not_strict(): void
    {
        $metrics = $this->lenient(['max_series' => 1]);
        $metrics->counter('c', 'C', ['user']);

        foreach (range(1, 5) as $user) {
            $metrics->inc('c', ['user' => $user]);
        }

        $this->assertCount(1, $this->reported);
        $this->assertStringNotContainsString('user="2"', $this->rendered($metrics));
    }

    public function test_rejected_series_are_cached_for_a_minute(): void
    {
        $now = time();
        $metrics = $this->registry(['max_series' => 1, 'clock' => function () use (&$now) {
            return $now;
        }]);
        $metrics->counter('c', 'C', ['user']);
        $metrics->inc('c', ['user' => 1]);
        $this->assertMetricsException(fn () => $metrics->inc('c', ['user' => 2]));

        $this->client('predis')->flushdb();
        $this->assertMetricsException(fn () => $metrics->inc('c', ['user' => 2]));
        $this->assertStringNotContainsString('app_c', $this->rendered($metrics));

        $now += 61;
        $metrics->inc('c', ['user' => 2]);
        $this->assertStringContainsString('app_c{user="2",environment="testing"} 1', $this->rendered($metrics));
    }

    public function test_series_limits_override_max_series_per_metric(): void
    {
        $metrics = $this->registry(['max_series' => 1, 'series_limits' => ['c' => 2]]);
        $metrics->counter('c', 'C', ['user']);
        $metrics->counter('d', 'D', ['user']);
        $metrics->inc('c', ['user' => 1]);
        $metrics->inc('c', ['user' => 2]);
        $metrics->inc('d', ['user' => 1]);

        $this->expectExceptionMessage('Metric [d] reached its limit of 1 series');
        $metrics->inc('d', ['user' => 2]);
    }

    public function test_zero_max_series_disables_the_limit(): void
    {
        $metrics = $this->registry(['max_series' => 0]);
        $metrics->counter('c', 'C', ['user']);

        foreach (range(1, 3) as $user) {
            $metrics->inc('c', ['user' => $user]);
        }

        $this->assertStringContainsString('user="3"', $this->rendered($metrics));
    }

    public function test_closure_client_is_not_resolved_until_first_write(): void
    {
        $resolved = 0;
        $metrics = Registry::connect(function () use (&$resolved) {
            $resolved++;

            return $this->client();
        }, ['namespace' => 'app', 'prefix' => 'metrics:']);

        $metrics->counter('jobs', 'Jobs');
        $this->assertSame(0, $resolved);

        $metrics->inc('jobs');
        $metrics->inc('jobs');
        $this->assertSame(1, $resolved);
    }

    public function test_throwing_reporter_does_not_escape_a_recording_call(): void
    {
        $metrics = $this->registry(['strict' => false, 'report' => fn () => throw new \LogicException('reporter broke')]);
        $metrics->inc('never_defined');
        $this->addToAssertionCount(1);
    }

    public function test_connect_rejects_unknown_config_keys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Registry::connect($this->client(), ['namespace' => 'app', 'prefix' => 'p', 'bufer' => true]);
    }

    public function test_two_registries_with_one_prefix_write_one_family(): void
    {
        $portal = $this->registry(['default_labels' => ['app' => 'portal']]);
        $api = $this->registry(['default_labels' => ['app' => 'api']]);
        foreach ([$portal, $api] as $r) {
            $r->counter('orders_total', 'Orders by state', ['state']);
        }
        $portal->inc('orders_total', ['state' => 'cart_started']);
        $api->inc('orders_total', ['state' => 'provisioned']);

        $text = $this->rendered($api);
        $this->assertSame(1, substr_count($text, '# TYPE app_orders_total counter'));
        $this->assertStringContainsString('app_orders_total{state="cart_started",app="portal"} 1', $text);
        $this->assertStringContainsString('app_orders_total{state="provisioned",app="api"} 1', $text);
    }

    public function test_non_finite_values_are_rejected_before_they_reach_redis(): void
    {
        $metrics = $this->registry(['max_series' => 1]);
        $metrics->counter('c', 'C', ['k']);
        $metrics->gauge('g', 'G');
        $metrics->histogram('h', 'H');

        $this->assertMetricsException(fn () => $metrics->inc('c', ['k' => 'a'], NAN));
        $this->assertMetricsException(fn () => $metrics->inc('g', by: INF));
        $this->assertMetricsException(fn () => $metrics->dec('g', by: NAN));
        $this->assertMetricsException(fn () => $metrics->set('g', -INF));
        $this->assertMetricsException(fn () => $metrics->observe('h', NAN));
        $this->assertMetricsException(fn () => $metrics->replace('g', [[NAN]]));

        $metrics->inc('c', ['k' => 'b']);

        $out = $this->rendered($metrics);
        $this->assertStringContainsString('app_c{k="b",environment="testing"} 1', $out);
        $this->assertStringNotContainsString('app_g', $out);
        $this->assertStringNotContainsString('app_h', $out);
    }

    public function test_help_with_invalid_utf8_still_renders(): void
    {
        $metrics = $this->registry();
        $metrics->counter('c', "caf\xE9");
        $metrics->inc('c');

        $this->assertStringContainsString('app_c{environment="testing"} 1', $metrics->render());
    }

    public function test_an_equal_definition_returns_the_first_and_reports_nothing(): void
    {
        $metrics = $this->lenient();
        $first = $metrics->counter('c', 'C', ['a']);

        $this->assertSame($first, $metrics->counter('c', 'C', ['a']));
        $this->assertSame($first, $metrics->counter('c', 'Other help', ['a']));
        $this->assertSame([], $this->reported);
    }

    public function test_a_different_definition_is_reported_once_and_the_first_is_kept(): void
    {
        $metrics = $this->lenient();
        $first = $metrics->counter('c', 'C', ['a']);

        $this->assertSame($first, $metrics->counter('c', 'C', ['b']));
        $this->assertSame($first, $metrics->counter('c', 'C', ['b']));
        $metrics->inc('c', ['a' => 'x']);

        $this->assertCount(1, $this->reported);
        $this->assertSame('Metric [c] is already defined differently.', $this->reported[0]->getMessage());
        $this->assertStringContainsString('app_c{a="x",environment="testing"} 1', $metrics->render());
    }

    public function test_a_different_definition_throws_when_strict(): void
    {
        $metrics = $this->registry();
        $metrics->counter('c', 'C', ['a']);

        $this->expectExceptionMessage('Metric [c] is already defined differently.');
        $metrics->counter('c', 'C', ['b']);
    }

    public function test_a_definition_with_other_buckets_or_type_is_refused(): void
    {
        $metrics = $this->registry();
        $histogram = $metrics->histogram('h', 'H', [], [1, 5]);
        $counter = $metrics->counter('c', 'C');

        $this->assertSame($histogram, $metrics->histogram('h', 'H', [], [1.0, 5.0]));
        $this->assertMetricsException(fn () => $metrics->histogram('h', 'H', [], [1, 6]));
        $this->assertMetricsException(fn () => $metrics->gauge('c', 'C'));
        $this->assertSame($histogram, $metrics->definition('h'));
        $this->assertSame($counter, $metrics->definition('c'));
    }

    public function test_an_invalid_second_definition_is_reported_as_invalid(): void
    {
        $metrics = $this->lenient();
        $first = $metrics->counter('c', 'C');

        $this->assertNotSame($first, $metrics->counter('c', 'C', ['bad label']));
        $this->assertSame($first, $metrics->definition('c'));
        $this->assertStringContainsString('Invalid label name', $this->reported[0]->getMessage());
    }

    public function test_replace_definition_changes_the_labels(): void
    {
        $metrics = $this->registry();
        $metrics->histogram('h', 'H', ['route'], [1]);

        $second = $metrics->replaceDefinition('histogram', 'h', 'H', ['endpoint'], [1]);
        $metrics->observe('h', 0.5, ['endpoint' => 'x']);

        $this->assertSame($second, $metrics->definition('h'));
        $this->assertStringContainsString('app_h_count{endpoint="x",environment="testing"} 1', $metrics->render());
    }

    public function test_an_invalid_replacement_keeps_the_first_definition(): void
    {
        $metrics = $this->lenient();
        $first = $metrics->counter('c', 'C', ['a']);

        $metrics->replaceDefinition('counter', 'c', 'C', ['bad label']);
        $metrics->inc('c', ['a' => 'x']);

        $this->assertSame($first, $metrics->definition('c'));
        $this->assertCount(1, $this->reported);
        $this->assertStringContainsString('app_c{a="x",environment="testing"} 1', $metrics->render());
    }
}

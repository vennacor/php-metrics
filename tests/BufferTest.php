<?php

namespace Vennacor\Metrics\Tests;

use Predis\Client;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Recording\BufferedRecorder;
use Vennacor\Metrics\Registry;

class BufferTest extends TestCase
{
    /** @var list<\Throwable> */
    private array $reported = [];

    /** @param array<string, mixed> $config */
    private function buffered(array $config = []): Registry
    {
        return $this->registry(['buffer' => true, 'default_labels' => [], 'report' => fn (\Throwable $e) => $this->reported[] = $e] + $config);
    }

    public function test_nothing_written_until_flush(): void
    {
        $metrics = $this->buffered();
        $metrics->counter('c', 'C');
        for ($i = 0; $i < 5; $i++) {
            $metrics->inc('c');
        }

        $this->assertStringNotContainsString('app_c', $this->rendered($metrics));

        $metrics->flush();

        $this->assertStringContainsString('app_c 5', $this->rendered($metrics));
    }

    public function test_counters_aggregate_per_series(): void
    {
        $metrics = $this->buffered();
        $metrics->counter('c', 'C', ['k']);
        for ($i = 0; $i < 100; $i++) {
            $metrics->inc('c', ['k' => $i % 4 === 0 ? 'a' : 'b']);
        }
        $metrics->flush();

        $out = $this->rendered($metrics);
        $this->assertStringContainsString('app_c{k="a"} 25', $out);
        $this->assertStringContainsString('app_c{k="b"} 75', $out);
        $this->assertSame(2, substr_count($out, "\napp_c{"));
    }

    public function test_gauge_set_then_inc_in_same_buffer(): void
    {
        $metrics = $this->buffered();
        $metrics->gauge('g', 'G');
        $metrics->set('g', 10);
        $metrics->inc('g', by: 2);
        $metrics->dec('g');
        $metrics->flush();

        $this->assertStringContainsString('app_g 11', $this->rendered($metrics));

        $metrics->inc('g', by: 3);
        $metrics->flush();

        $this->assertStringContainsString('app_g 14', $this->rendered($metrics));
    }

    public function test_histogram_observations_all_flushed(): void
    {
        $metrics = $this->buffered();
        $metrics->histogram('h', 'H', [], [1, 5]);
        $metrics->observe('h', 0.5);
        $metrics->observe('h', 2);
        $metrics->observe('h', 9);
        $metrics->flush();

        $this->assertStringContainsString('app_h_count 3', $this->rendered($metrics));
    }

    public function test_flush_failure_is_guarded(): void
    {
        $now = 1_000_000;
        $down = Registry::connect(new Client(['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1]), [
            'namespace' => 'app',
            'prefix' => 'metrics:',
            'buffer' => true,
            'strict' => true,
            'clock' => function () use (&$now) {
                return $now;
            },
            'report' => fn (\Throwable $e) => $this->reported[] = $e,
        ]);

        $down->counter('c', 'C');
        $down->inc('c');
        $down->flush();

        $now += 31;
        $down->flush();

        $this->assertCount(1, $this->reported);
        $this->assertStringNotContainsString('app_c', $this->rendered($this->buffered()));
    }

    public function test_flushes_when_buffer_is_full(): void
    {
        $metrics = $this->buffered();
        $metrics->histogram('h', 'H', [], [1]);
        for ($i = 0; $i < BufferedRecorder::MAX_BUFFERED; $i++) {
            $metrics->observe('h', 0.5);
        }

        $this->assertStringContainsString('app_h_count 1000', $this->rendered($metrics));

        $metrics->observe('h', 0.5);
        $metrics->flush();

        $this->assertStringContainsString('app_h_count 1001', $this->rendered($metrics));
    }

    public function test_series_past_the_limit_are_reported_on_flush(): void
    {
        $metrics = $this->buffered(['max_series' => 1]);
        $metrics->counter('c', 'C', ['k']);
        $metrics->histogram('h', 'H', ['k'], [1]);
        foreach (['a', 'b'] as $k) {
            $metrics->inc('c', ['k' => $k]);
            $metrics->observe('h', 0.5, ['k' => $k]);
        }

        $metrics->flush();

        $this->assertCount(2, $this->reported);
        $out = $this->rendered($metrics);
        $this->assertStringContainsString('app_c{k="a"} 1', $out);
        $this->assertStringContainsString('app_h_count{k="a"} 1', $out);
        $this->assertStringNotContainsString('k="b"', $out);
    }

    public function test_dropped_series_in_a_buffered_flush_are_reported_not_thrown(): void
    {
        $metrics = $this->buffered(['max_series' => 1]);
        $metrics->counter('c', 'C', ['user']);
        $metrics->inc('c', ['user' => 1]);
        $metrics->flush();

        $metrics->inc('c', ['user' => 2]);
        $metrics->flush();

        $this->assertCount(1, $this->reported);
        $this->assertInstanceOf(MetricsException::class, $this->reported[0]);
    }

    public function test_buffer_is_flushed_at_shutdown(): void
    {
        exec(PHP_BINARY.' '.escapeshellarg(__DIR__.'/Fixtures/shutdown.php').' '.escapeshellarg(getenv('REDIS_HOST') ?: 'redis').' '.escapeshellarg(getenv('REDIS_CLIENT') ?: 'predis').' 2>&1', $output, $code);

        $this->assertSame(0, $code, implode("\n", $output));
        $this->assertSame([], $output);
        $this->assertStringContainsString('app_jobs 3', $this->rendered($this->registry(['default_labels' => []])));
    }

    public function test_shutdown_flush_is_silent_when_redis_is_down(): void
    {
        exec(PHP_BINARY.' '.escapeshellarg(__DIR__.'/Fixtures/shutdown.php').' 127.0.0.1:1 '.escapeshellarg(getenv('REDIS_CLIENT') ?: 'predis').' 2>&1', $output, $code);

        $this->assertSame(0, $code);
        $this->assertSame([], $output);
    }

    public function test_buffered_registry_that_records_nothing_never_resolves_the_client(): void
    {
        $resolved = 0;
        $metrics = Registry::connect(function () use (&$resolved) {
            $resolved++;

            throw new \RuntimeException('down');
        }, ['namespace' => 'app', 'prefix' => 'p', 'buffer' => true, 'report' => fn () => null]);
        $metrics->counter('c', 'C');
        $metrics->flush();

        $this->assertSame(0, $resolved);
    }

    public function test_label_values_containing_nul_stay_separate_series(): void
    {
        $metrics = $this->buffered();
        $metrics->counter('c', 'C', ['a', 'b']);
        $metrics->inc('c', ['a' => "x\0y", 'b' => 'z']);
        $metrics->inc('c', ['a' => 'x', 'b' => "y\0z"]);
        $metrics->flush();

        $this->assertSame(2, substr_count($this->rendered($metrics), "\napp_c{"));
    }

    public function test_a_conflict_does_not_drop_the_rest_of_the_batch(): void
    {
        $first = $this->buffered();
        $first->counter('c', 'C', ['a']);
        $first->inc('c', ['a' => 'x']);
        $first->flush();

        $second = $this->buffered(['strict' => false]);
        $second->counter('c', 'C', ['b']);
        $second->counter('d', 'D');
        $second->inc('c', ['b' => 'y']);
        $second->inc('c', ['b' => 'z']);
        $second->inc('d');
        $second->flush();

        $this->assertCount(1, $this->reported);
        $out = $this->rendered($second);
        $this->assertStringContainsString('app_c{a="x"} 1', $out);
        $this->assertStringContainsString('app_d 1', $out);
        $this->assertSame(1, substr_count($out, "\napp_c{"));
    }

    public function test_a_replaced_definition_does_not_join_a_buffered_write_under_the_old_labels(): void
    {
        $metrics = $this->buffered(['strict' => false]);
        $metrics->histogram('h', 'H', ['route'], [1]);
        $metrics->observe('h', 0.5, ['route' => 'x']);
        $metrics->replaceDefinition('histogram', 'h', 'H', ['endpoint'], [1]);
        $metrics->observe('h', 0.5, ['endpoint' => 'x']);
        $metrics->flush();

        $this->assertCount(1, $this->reported);
        $this->assertSame('Metric [h] is stored with different labels or buckets. Call forget() to change them.', $this->reported[0]->getMessage());
        $this->assertStringContainsString('app_h_count{route="x"} 1', $this->rendered($metrics));
    }
}

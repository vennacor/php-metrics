<?php

namespace Vennacor\Metrics\Tests;

use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Registry;

class MaintenanceTest extends TestCase
{
    public function test_replace_swaps_a_gauges_whole_series_set(): void
    {
        $m = $this->registry();
        $m->gauge('queue_size', 'Jobs waiting', ['queue']);
        $m->replace('queue_size', [[3, ['queue' => 'a']], [5, ['queue' => 'b']]]);
        $m->replace('queue_size', [[1, ['queue' => 'b']]]);

        $text = $m->render();
        $this->assertStringNotContainsString('queue="a"', $text);
        $this->assertStringContainsString('app_queue_size{queue="b",environment="testing"} 1', $text);
    }

    public function test_replace_with_no_rows_clears_the_series(): void
    {
        $m = $this->registry();
        $m->gauge('queue_size', 'Jobs waiting', ['queue']);
        $m->replace('queue_size', [[3, ['queue' => 'a']]]);
        $m->replace('queue_size', []);
        $this->assertStringNotContainsString('queue="a"', $m->render());
    }

    public function test_replace_with_a_bad_row_throws_when_strict_and_writes_nothing(): void
    {
        $m = $this->registry();
        $m->gauge('queue_size', 'Jobs waiting', ['queue']);
        $m->replace('queue_size', [[3, ['queue' => 'a']]]);
        try {
            $m->replace('queue_size', [[1, ['queue' => 'b']], ['x', ['queue' => 'c']]]);
            $this->fail();
        } catch (MetricsException) {
        }
        $this->assertStringContainsString('queue="a"', $m->render());
        $this->assertStringNotContainsString('queue="b"', $m->render());
    }

    public function test_replace_with_a_bad_row_is_reported_and_dropped_when_not_strict(): void
    {
        $reported = [];
        $m = $this->registry(['strict' => false, 'report' => function ($e) use (&$reported) {
            $reported[] = $e;
        }]);
        $m->gauge('queue_size', 'Jobs waiting', ['queue']);
        $m->replace('queue_size', [['x', ['queue' => 'c']]]);
        $m->replace('not_defined', []);
        $this->assertCount(2, $reported);
    }

    public function test_replace_on_a_counter_fails(): void
    {
        $m = $this->registry();
        $m->counter('jobs', 'Jobs');
        $this->expectException(MetricsException::class);
        $m->replace('jobs', []);
    }

    public function test_fake_records_replace_rows_for_assert_set(): void
    {
        $m = $this->registry();
        $m->gauge('queue_size', 'Jobs waiting', ['queue']);
        $m->fake();
        $m->replace('queue_size', [[3, ['queue' => 'a']]]);
        $m->assertSet('queue_size', 3, ['queue' => 'a']);
    }

    public function test_prune_removes_series_older_than_the_window(): void
    {
        $now = 1_000_000;
        $m = $this->registry(['clock' => function () use (&$now) {
            return $now;
        }]);
        $m->counter('jobs', 'Jobs', ['status']);
        $m->inc('jobs', ['status' => 'old']);
        $now += 7200;
        $m->inc('jobs', ['status' => 'new']);

        $this->assertSame(1, $m->prune(3600));
        $this->assertStringNotContainsString('status="old"', $m->render());
        $this->assertStringContainsString('status="new"', $m->render());
    }

    public function test_forget_takes_the_short_name(): void
    {
        $m = $this->registry();
        $m->counter('jobs', 'Jobs');
        $m->counter('kept', 'Kept');
        $m->inc('jobs');
        $m->inc('kept');

        $this->assertTrue($m->forget('jobs'));
        $this->assertFalse($m->forget('jobs'));
        $this->assertStringNotContainsString('app_jobs', $m->render());
        $this->assertStringContainsString('app_kept', $m->render());
    }

    public function test_wipe_removes_everything_under_the_prefix(): void
    {
        $m = $this->registry();
        $m->counter('jobs', 'Jobs');
        $m->inc('jobs');
        $m->wipe();
        $this->assertSame("\n", $m->render());
    }

    public function test_render_throws_when_redis_is_down(): void
    {
        $m = Registry::connect(fn () => throw new \RuntimeException('down'), ['namespace' => 'app', 'prefix' => 'p']);
        $this->expectException(\RuntimeException::class);
        $m->render();
    }
}

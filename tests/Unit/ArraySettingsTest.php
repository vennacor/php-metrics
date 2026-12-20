<?php

namespace Vennacor\Metrics\Tests\Unit;

use Vennacor\Metrics\ArraySettings;
use Vennacor\Metrics\Tests\TestCase;

class ArraySettingsTest extends TestCase
{
    private const BASE = ['namespace' => 'app', 'prefix' => 'app_metrics_'];

    public function test_defaults(): void
    {
        $s = new ArraySettings(self::BASE);
        $this->assertSame([], $s->defaultLabels());
        $this->assertNull($s->histogramBuckets());
        $this->assertNull($s->buckets('x'));
        $this->assertSame(1000, $s->seriesLimit('x'));
        $this->assertFalse($s->strict());
        $this->assertFalse($s->buffer);
        $this->assertEqualsWithDelta(time(), $s->now(), 1);
    }

    public function test_overrides(): void
    {
        $s = new ArraySettings(self::BASE + [
            'buckets' => ['x' => [1, 2]], 'histogram_buckets' => [5], 'max_series' => 7,
            'series_limits' => ['x' => 9], 'strict' => true, 'buffer' => true, 'clock' => fn () => 42,
        ]);
        $this->assertSame([1, 2], $s->buckets('x'));
        $this->assertSame([5], $s->histogramBuckets());
        $this->assertSame(9, $s->seriesLimit('x'));
        $this->assertSame(7, $s->seriesLimit('y'));
        $this->assertSame(42, $s->now());
        $this->assertTrue($s->strict());
        $this->assertTrue($s->buffer);
    }

    public function test_missing_required_keys_throw(): void
    {
        foreach (['namespace', 'prefix'] as $key) {
            $config = self::BASE;
            unset($config[$key]);
            try {
                new ArraySettings($config);
                $this->fail();
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("[{$key}]", $e->getMessage());
            }
        }
    }

    public function test_unknown_key_is_named(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('[max_serie]');
        new ArraySettings(self::BASE + ['max_serie' => 5]);
    }

    public function test_invalid_namespace_is_rejected_at_boot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('[my-app]');
        new ArraySettings(['namespace' => 'my-app', 'prefix' => 'x']);
    }

    public function test_invalid_default_label_name_is_rejected_at_boot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('[app-name]');
        new ArraySettings(self::BASE + ['default_labels' => ['app-name' => 'x']]);
    }

    public function test_default_labels_must_be_an_array(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('[default_labels]');
        new ArraySettings(self::BASE + ['default_labels' => 'app=x']);
    }

    public function test_report_and_clock_must_be_callable(): void
    {
        foreach (['report', 'clock'] as $key) {
            try {
                new ArraySettings(self::BASE + [$key => 'no_such_function']);
                $this->fail();
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("[{$key}]", $e->getMessage());
            }
        }
    }

    public function test_report_swallows_what_the_callback_throws(): void
    {
        (new ArraySettings(self::BASE + ['report' => fn () => throw new \LogicException('reporter broke')]))->report(new \RuntimeException('x'));
        $this->addToAssertionCount(1);
    }

    public function test_names_ending_in_a_newline_are_rejected_at_boot(): void
    {
        foreach ([['namespace' => "app\n"], ['default_labels' => ["env\n" => 'x']]] as $config) {
            try {
                new ArraySettings($config + self::BASE);
                $this->fail();
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_series_limits_must_be_whole_numbers(): void
    {
        foreach ([['max_series' => 'oops'], ['max_series' => -1], ['max_series' => []], ['max_series' => [5]], ['max_series' => true], ['series_limits' => ['x' => 'many']], ['series_limits' => 5]] as $config) {
            try {
                new ArraySettings(self::BASE + $config);
                $this->fail('not thrown for '.json_encode($config));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('['.array_key_first($config).']', $e->getMessage());
            }
        }

        $this->assertSame(50, (new ArraySettings(self::BASE + ['max_series' => '50']))->seriesLimit('x'));
        $this->assertSame(0, (new ArraySettings(self::BASE + ['series_limits' => ['x' => 0]]))->seriesLimit('x'));
        $this->assertSame(7, (new ArraySettings(self::BASE + ['max_series' => 7, 'series_limits' => ['x' => null]]))->seriesLimit('x'));
    }
}

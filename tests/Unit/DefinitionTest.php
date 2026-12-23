<?php

namespace Vennacor\Metrics\Tests\Unit;

use Prometheus\Counter;
use Prometheus\Gauge;
use Prometheus\Histogram;
use Vennacor\Metrics\Definition;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Tests\Fixtures\Flavor;
use Vennacor\Metrics\Tests\TestCase;

class DefinitionTest extends TestCase
{
    private function counter(array $labels = ['status', 'direction']): Definition
    {
        return Definition::make(Counter::TYPE, 'overwatch', 'seer_api_requests', 'help', $labels, ['environment' => 'production']);
    }

    public function test_name_is_namespaced_and_default_labels_appended(): void
    {
        $d = $this->counter();

        $this->assertSame('overwatch_seer_api_requests', $d->name);
        $this->assertSame(['status', 'direction', 'environment'], $d->labelNames);
    }

    public function test_label_values_are_ordered_by_definition(): void
    {
        $this->assertSame(
            ['ok', 'to_seer', 'production'],
            $this->counter()->labelValues(['direction' => 'to_seer', 'status' => 'ok']),
        );
    }

    public function test_non_string_label_values_are_cast(): void
    {
        $d = $this->counter(['a', 'b', 'c', 'd', 'e']);

        $this->assertSame(
            ['3', '1.5', 'true', '', 'foo', 'production'],
            $d->labelValues(['a' => 3, 'b' => 1.5, 'c' => true, 'd' => null, 'e' => Flavor::Foo]),
        );
    }

    public function test_false_label_value_is_cast_to_false_string(): void
    {
        $this->assertSame(['false', 'production'], $this->counter(['a'])->labelValues(['a' => false]));
    }

    public function test_missing_label_throws(): void
    {
        $this->expectException(MetricsException::class);

        $this->counter()->labelValues(['status' => 'ok']);
    }

    public function test_unknown_label_throws(): void
    {
        $this->expectException(MetricsException::class);

        $this->counter()->labelValues(['status' => 'ok', 'direction' => 'x', 'extra' => 'y']);
    }

    public function test_user_label_colliding_with_default_label_throws(): void
    {
        $this->expectException(MetricsException::class);

        Definition::make(Counter::TYPE, 'ns', 'name', 'help', ['environment'], ['environment' => 'x']);
    }

    public function test_invalid_metric_name_throws(): void
    {
        foreach (['bad-name', '1abc'] as $name) {
            try {
                Definition::make(Counter::TYPE, 'ns', $name, 'help', [], []);
                $this->fail("Expected exception for {$name}");
            } catch (MetricsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_invalid_label_name_throws(): void
    {
        foreach (['bad-label', '__reserved'] as $label) {
            try {
                Definition::make(Counter::TYPE, 'ns', 'name', 'help', [$label], []);
                $this->fail("Expected exception for {$label}");
            } catch (MetricsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_histogram_data_includes_buckets(): void
    {
        $d = Definition::make(Histogram::TYPE, 'ns', 'duration', 'help', ['x'], ['environment' => 'production'], [0.1, 1]);

        $data = $d->data(['x', 'production'], 0.5);

        $this->assertSame([0.1, 1.0], $data['buckets']);
        $this->assertSame('histogram', $data['type']);
        $this->assertSame(0.5, $data['value']);
        $this->assertSame('ns_duration', $data['name']);
        $this->assertSame(['x', 'environment'], $data['labelNames']);
    }

    public function test_counter_data_has_no_buckets(): void
    {
        $data = $this->counter()->data(['ok', 'x', 'production'], 1.0);

        $this->assertArrayNotHasKey('buckets', $data);
        $this->assertSame('counter', $data['type']);
    }

    public function test_histogram_without_buckets_uses_promphp_defaults(): void
    {
        $d = Definition::make(Histogram::TYPE, 'ns', 'duration', 'help', [], []);

        $this->assertSame(Histogram::getDefaultBuckets(), $d->buckets);
    }

    public function test_invalid_histograms_throw(): void
    {
        foreach ([[[], [5, 1]], [[], [1, 1]], [[], []], [['le'], null]] as [$labels, $buckets]) {
            try {
                Definition::make(Histogram::TYPE, 'ns', 'duration', 'help', $labels, [], $buckets);
                $this->fail('not thrown for '.json_encode([$labels, $buckets]));
            } catch (MetricsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_buckets_are_stored_as_a_list_of_floats(): void
    {
        foreach ([['a' => 0.5, 'b' => 1], ['0.5', 1]] as $buckets) {
            $this->assertSame([0.5, 1.0], Definition::make(Histogram::TYPE, 'ns', 'duration', 'help', [], [], $buckets)->buckets);
        }
    }

    public function test_bad_bounds_throw(): void
    {
        foreach ([['abc', 1], [[], 1], [null, 1], [], [2, 1], [1, INF], [1, NAN], [2 ** 53, 2 ** 53 + 1]] as $i => $buckets) {
            try {
                Definition::make(Histogram::TYPE, 'ns', 'duration', 'help', [], [], $buckets);
                $this->fail("not thrown for case {$i}");
            } catch (MetricsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rows_accepts_a_number_and_numeric_strings(): void
    {
        $gauge = Definition::make(Gauge::TYPE, 'ns', 'g', 'help', [], ['env' => 'prod']);
        $this->assertSame([[['prod'], 3.0]], $gauge->rows(3));
        $this->assertSame([[['prod'], 2.5]], $gauge->rows('2.5'));
    }

    public function test_rows_maps_value_label_rows(): void
    {
        $gauge = Definition::make(Gauge::TYPE, 'ns', 'g', 'help', ['queue'], []);
        $this->assertSame([[['a'], 1.0], [['b'], 2.0]], $gauge->rows([[1, ['queue' => 'a']], [2, ['queue' => 'b']]]));
        $this->assertSame([], $gauge->rows([]));
    }

    public function test_rows_rejects_other_shapes(): void
    {
        $gauge = Definition::make(Gauge::TYPE, 'ns', 'g', 'help', ['queue'], []);
        foreach (['nope', [['x', ['queue' => 'a']]], [[1, 'a']], [[1]]] as $bad) {
            try {
                $gauge->rows($bad);
                $this->fail('expected MetricsException');
            } catch (MetricsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_names_ending_in_a_newline_throw(): void
    {
        foreach ([["name\n", []], ['name', ["label\n"]]] as [$name, $labels]) {
            try {
                Definition::make(Counter::TYPE, 'ns', $name, 'help', $labels, []);
                $this->fail('not thrown for '.json_encode([$name, $labels]));
            } catch (MetricsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_help_is_scrubbed_to_valid_utf8(): void
    {
        $d = Definition::make(Counter::TYPE, 'ns', 'name', "caf\xE9", [], []);

        $this->assertTrue(mb_check_encoding($d->help, 'UTF-8'));
        $this->assertStringStartsWith('caf', $d->help);
    }

    public function test_long_label_values_are_cut_to_200_characters(): void
    {
        $this->assertSame(str_repeat('é', 200), Definition::cast(str_repeat('é', 201)));
        $this->assertSame(str_repeat('a', 200), Definition::cast(str_repeat('a', 200)));
    }

    public function test_enum_label_values_are_scrubbed_too(): void
    {
        $this->assertTrue(mb_check_encoding(Definition::cast(Flavor::Broken), 'UTF-8'));
    }

    public function test_non_finite_buckets_throw(): void
    {
        foreach ([[1, INF], [NAN]] as $buckets) {
            try {
                Definition::make(Histogram::TYPE, 'ns', 'duration', 'help', [], [], $buckets);
                $this->fail('not thrown');
            } catch (MetricsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rows_rejects_non_finite_values(): void
    {
        $gauge = Definition::make(Gauge::TYPE, 'ns', 'g', 'help', [], []);
        foreach ([NAN, INF, '1e999', [[NAN]], [[-INF]]] as $bad) {
            try {
                $gauge->rows($bad);
                $this->fail('expected MetricsException');
            } catch (MetricsException $e) {
                $this->assertStringContainsString('not finite', $e->getMessage());
            }
        }
    }
}

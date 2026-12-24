<?php

namespace Vennacor\Metrics\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use Prometheus\Counter;
use Prometheus\Gauge;
use Prometheus\Histogram;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\Adapter;
use Vennacor\Metrics\Definition;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Registry;
use Vennacor\Metrics\Storage\Storage;
use Vennacor\Metrics\Storage\StorageFactory;
use Vennacor\Metrics\Tests\TestCase;

class StorageTest extends TestCase
{
    public static function clients(): array
    {
        return [['phpredis'], ['predis']];
    }

    private function storage(string $client): Storage
    {
        return StorageFactory::make($this->client($client, 'app_database_'), 'metrics:');
    }

    private function counter(): array
    {
        return Definition::make(Counter::TYPE, 'ns', 'c', 'help', ['a'], [])->data(['x'], 1) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT];
    }

    private function gaugeData(): array
    {
        return Definition::make(Gauge::TYPE, 'ns', 'g', 'help', ['a'], ['env' => 'production'])->data([], 0);
    }

    private function gaugeSamples(Storage $storage): array
    {
        $families = array_values(array_filter($storage->collect(), fn ($f) => $f->getName() === 'ns_g'));

        return $families === [] ? [] : array_map(fn ($s) => [$s->getLabelValues(), $s->getValue()], $families[0]->getSamples());
    }

    #[DataProvider('clients')]
    public function test_counter_increments_render_once_with_prefixed_connection(string $client): void
    {
        $storage = $this->storage($client);
        foreach (range(1, 3) as $_) {
            $storage->updateCounter($this->counter());
        }

        $families = $storage->collect();
        $this->assertCount(1, $families);
        $this->assertSame('ns_c', $families[0]->getName());
        $this->assertCount(1, $families[0]->getSamples());
        $this->assertEquals(3, $families[0]->getSamples()[0]->getValue());
    }

    #[DataProvider('clients')]
    public function test_collect_skips_summaries_and_keys(string $client): void
    {
        $connection = $this->client($client, 'app_database_');
        $storage = StorageFactory::make($connection, 'metrics:');
        $storage->updateCounter($this->counter());
        $connection->config('RESETSTAT');

        $this->assertCount(1, $storage->collect());
        $this->assertStringNotContainsString('cmdstat_keys', json_encode($connection->info('commandstats')));
    }

    #[DataProvider('clients')]
    public function test_replace_gauge_drops_series_not_in_new_rows(string $client): void
    {
        $storage = $this->storage($client);
        $storage->replaceGauge($this->gaugeData(), [[['a', 'production'], 1.0], [['b', 'production'], 2.0]]);
        $storage->replaceGauge($this->gaugeData(), [[['a', 'production'], 5.0]]);

        $this->assertEquals([[['a', 'production'], 5.0]], $this->gaugeSamples($storage));
    }

    #[DataProvider('clients')]
    public function test_replace_gauge_with_no_rows_leaves_family_without_samples(string $client): void
    {
        $storage = $this->storage($client);
        $storage->replaceGauge($this->gaugeData(), [[['a', 'production'], 1.0]]);
        $storage->replaceGauge($this->gaugeData(), []);

        $this->assertSame([], $this->gaugeSamples($storage));
    }

    #[DataProvider('clients')]
    public function test_pipeline_applies_all_writes(string $client): void
    {
        $storage = $this->storage($client);
        $storage->pipeline(function () use ($storage) {
            foreach (range(1, 10) as $_) {
                $storage->updateCounter($this->counter());
            }
        });

        $this->assertEquals(10, $storage->collect()[0]->getSamples()[0]->getValue());
    }

    #[DataProvider('clients')]
    public function test_concurrent_processes_lose_no_increments(string $client): void
    {
        $pids = [];
        foreach (range(1, 4) as $_) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $storage = $this->storage($client);
                foreach (range(1, 250) as $__) {
                    $storage->updateCounter($this->counter());
                }
                exit(0);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }

        $this->assertEquals(1000, $this->storage($client)->collect()[0]->getSamples()[0]->getValue());
    }

    #[DataProvider('clients')]
    public function test_wipe_storage_removes_only_prefixed_keys(string $client): void
    {
        $connection = $this->client($client, 'app_database_');
        $storage = StorageFactory::make($connection, 'metrics:');
        $storage->updateCounter($this->counter());
        $connection->set('other', '1');

        $storage->wipeStorage();

        $this->assertSame([], $storage->collect());
        $this->assertEquals(1, $connection->exists('other'));
    }

    #[DataProvider('clients')]
    public function test_forget_removes_one_metric_and_its_key_set_entry(string $client): void
    {
        $connection = $this->client($client, 'app_database_');
        $storage = StorageFactory::make($connection, 'metrics:');
        $storage->updateCounter($this->counter());
        $storage->updateGauge($this->gaugeData() + ['command' => Adapter::COMMAND_SET]);

        $storage->forget('ns_c');

        $this->assertSame(['ns_g'], array_map(fn ($f) => $f->getName(), $storage->collect()));
        $this->assertSame([], $connection->smembers('{metrics:}'.Counter::TYPE.'_METRIC_KEYS'));
    }

    private function counterAt(string $label, string $name = 'c'): array
    {
        return Definition::make(Counter::TYPE, 'ns', $name, 'help', ['a'], [])->data([$label], 1) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT];
    }

    #[DataProvider('clients')]
    public function test_write_caps_new_label_sets(string $client): void
    {
        $storage = $this->storage($client);

        $this->assertSame(1, $storage->write($this->counterAt('a'), 2, 100));
        $this->assertSame(1, $storage->write($this->counterAt('b'), 2, 100));
        $this->assertSame(0, $storage->write($this->counterAt('c'), 2, 100));
        $this->assertSame(1, $storage->write($this->counterAt('a'), 2, 100));
        $this->assertSame(1, $storage->write($this->counterAt('c', 'other'), 2, 100));
        $this->assertSame(1, $storage->write($this->counterAt('d'), 0, 100));

        $rendered = (new RenderTextFormat)->render($storage->collect());
        $this->assertStringContainsString('ns_c{a="a"} 2', $rendered);
        $this->assertStringNotContainsString('ns_c{a="c"}', $rendered);
    }

    #[DataProvider('clients')]
    public function test_pipeline_returns_each_write_result(string $client): void
    {
        $storage = $this->storage($client);

        $this->assertSame([1, 1, 0], $storage->pipeline(fn () => [
            $storage->write($this->counterAt('a'), 1, 100),
            $storage->write($this->counterAt('a'), 1, 100),
            $storage->write($this->counterAt('b'), 1, 100),
        ]));
        $this->assertStringContainsString('ns_c{a="a"} 2', (new RenderTextFormat)->render($storage->collect()));
    }

    #[DataProvider('clients')]
    public function test_stored_series_keep_updating_and_prune_frees_their_slot(string $client): void
    {
        $storage = $this->storage($client);
        $storage->write($this->counterAt('old'), 1, 100);

        $this->assertSame(0, $storage->write($this->counterAt('new'), 1, 10_000_000));
        $this->assertSame(1, $storage->write($this->counterAt('old'), 1, 10_000_000));

        $storage->write($this->counterAt('old'), 1, 100);
        $storage->prune(1000);
        $this->assertSame(1, $storage->write($this->counterAt('new'), 1, 10_000_000));
    }

    #[DataProvider('clients')]
    public function test_forget_and_wipe_reset_the_series_count(string $client): void
    {
        $storage = $this->storage($client);
        $storage->write($this->counterAt('a'), 1, 100);

        $storage->forget('ns_c');
        $this->assertSame(1, $storage->write($this->counterAt('b'), 1, 100));

        $connection = $this->client($client, 'app_database_');
        $connection->set('{metrics:}otlp_start', '1');
        $connection->set('other', '1');
        $storage->write(Definition::make(Histogram::TYPE, 'ns', 'h', 'help', [], [], [1])->data([], 0.5), 1, 100);
        $storage->replaceGauge($this->gaugeData(), [[['a', 'production'], 1.0]]);
        $storage->wipeStorage();
        $this->assertSame([], $connection->keys('*metrics:*'));
        $this->assertEquals(1, $connection->exists('other'));
        $this->assertSame(1, $storage->write($this->counterAt('c'), 1, 100));
    }

    private function write(Storage $storage, string $label, int $now): void
    {
        $storage->write($this->counterAt($label), 0, $now);
        $storage->write(Definition::make(Histogram::TYPE, 'ns', 'h', 'help', ['a'], [], [0.1, 1])->data([$label], 0.5), 0, $now);
    }

    #[DataProvider('clients')]
    public function test_prune_removes_series_not_written_since(string $client): void
    {
        $connection = $this->client($client, 'app_database_');
        $storage = StorageFactory::make($connection, 'metrics:');
        $this->write($storage, 'old', 100);
        $this->write($storage, 'new', 100);
        $this->write($storage, 'new', 200);

        $this->assertSame(2, $storage->prune(150));

        $rendered = (new RenderTextFormat)->render($storage->collect());
        $this->assertStringNotContainsString('old', $rendered);
        $this->assertStringContainsString('ns_c{a="new"} 2', $rendered);
        $this->assertStringContainsString('ns_h_count{a="new"} 2', $rendered);
        $this->assertCount(3, $connection->hkeys('{metrics:}:histogram:ns_h'));
        $this->assertSame(0, $storage->prune(150));
    }

    #[DataProvider('clients')]
    public function test_prune_deletes_large_hashes_in_batches(string $client): void
    {
        $connection = $this->client($client, 'app_database_');
        $storage = StorageFactory::make($connection, 'metrics:');
        $storage->pipeline(function () use ($storage) {
            foreach (range(1, 500) as $i) {
                $this->write($storage, "old{$i}", 100);
            }
        });
        $this->write($storage, 'new', 200);

        $this->assertSame(1000, $storage->prune(150));

        $this->assertCount(3, $connection->hkeys('{metrics:}:histogram:ns_h'));
        $this->assertCount(2, $connection->hkeys('{metrics:}:counter:ns_c'));
        $this->assertSame(['["new"]'], $connection->zrange('{metrics:}series:ns_c', 0, -1));
    }

    #[DataProvider('clients')]
    public function test_prune_drops_emptied_metrics_and_keeps_scheduled_gauges(string $client): void
    {
        $connection = $this->client($client, 'app_database_');
        $storage = StorageFactory::make($connection, 'metrics:');
        $this->write($storage, 'old', 100);
        $storage->replaceGauge($this->gaugeData(), [[['a', 'production'], 1.0]]);

        $this->assertSame(2, $storage->prune(150));

        $this->assertSame(['ns_g'], array_map(fn ($f) => $f->getName(), $storage->collect()));
        $this->assertSame([], $connection->smembers('{metrics:}'.Counter::TYPE.'_METRIC_KEYS'));
        $this->assertSame([], $connection->smembers('{metrics:}'.Histogram::TYPE.'_METRIC_KEYS'));
    }

    private function lines(string $rendered, string $name): array
    {
        return array_values(preg_grep('/^'.$name.'[{ ]/', explode("\n", $rendered)));
    }

    #[DataProvider('clients')]
    public function test_int_and_float_bounds_share_one_bucket(string $client): void
    {
        foreach ([100000000000000000, 1e17] as $upper) {
            $registry = $this->registry(kind: $client);
            $registry->histogram('h', 'help', [], [0.1, $upper]);
            $registry->observe('h', 0.05);
            $registry->observe('h', 5);
        }

        $this->assertSame([
            'app_h_bucket{environment="testing",le="0.1"} 2',
            'app_h_bucket{environment="testing",le="1.0e+17"} 4',
            'app_h_bucket{environment="testing",le="+Inf"} 4',
        ], $this->lines($registry->render(), 'app_h_bucket'));
    }

    #[DataProvider('clients')]
    public function test_a_writer_with_other_ini_settings_shares_fields_and_text(string $client): void
    {
        $registry = $this->registry(kind: $client);
        $registry->histogram('h', 'help', [], [0.1, 1e17]);
        $registry->observe('h', 0.05);
        $registry->observe('h', 5);

        $redis = $this->client('predis');
        $key = '{metrics:}:histogram:app_h';
        $fields = $redis->hkeys($key);
        $meta = $redis->hget($key, '__meta');
        sort($fields);

        $code = 'require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'.<<<'PHP'
            [, $host, $client] = $argv;
            if ($client === 'phpredis') {
                $redis = new Redis;
                $redis->connect($host, 6379);
            } else {
                $redis = new Predis\Client(['host' => $host, 'port' => 6379]);
            }
            $m = Vennacor\Metrics\Registry::connect($redis, ['namespace' => 'app', 'prefix' => 'metrics:', 'default_labels' => ['environment' => 'testing'], 'strict' => true]);
            $m->histogram('h', 'help', [], [0.1, 1e17]);
            $m->gauge('g', 'help');
            $m->observe('h', 0.05);
            $m->observe('h', 5);
            $m->set('g', 0.1 + 0.2);
            echo $m->render();
            PHP;
        exec(PHP_BINARY.' -d serialize_precision=17 -d precision=6 -r '.escapeshellarg($code).' -- '.escapeshellarg(getenv('REDIS_HOST') ?: 'redis').' '.escapeshellarg($client).' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));

        $after = $redis->hkeys($key);
        sort($after);
        $this->assertSame($fields, $after);
        $this->assertSame($meta, $redis->hget($key, '__meta'));
        $this->assertSame('0.30000000000000004', $redis->hget('{metrics:}:gauge:app_g', '["testing"]'));

        $rendered = $registry->render();
        $this->assertSame([
            'app_h_bucket{environment="testing",le="0.1"} 2',
            'app_h_bucket{environment="testing",le="1.0e+17"} 4',
            'app_h_bucket{environment="testing",le="+Inf"} 4',
        ], $this->lines($rendered, 'app_h_bucket'));
        $this->assertSame($rendered, implode("\n", $output)."\n");
    }

    #[DataProvider('clients')]
    public function test_gauge_values_keep_every_digit(string $client): void
    {
        $registry = $this->registry(kind: $client);
        $registry->gauge('g', 'help');
        $registry->gauge('r', 'help');
        $registry->set('g', 0.1 + 0.2);
        $registry->replace('r', [[0.1 + 0.2]]);

        $rendered = $registry->render();
        $this->assertSame(['app_g{environment="testing"} 0.30000000000000004'], $this->lines($rendered, 'app_g'));
        $this->assertSame(['app_r{environment="testing"} 0.30000000000000004'], $this->lines($rendered, 'app_r'));
    }

    #[DataProvider('clients')]
    public function test_another_spelling_of_a_bound_is_not_counted(string $client): void
    {
        $registry = $this->registry(['default_labels' => []], $client);
        $registry->histogram('h', 'help', [], [0.1, 1]);
        $registry->observe('h', 0.5);
        $this->client('predis')->hset('{metrics:}:histogram:app_h', '{"b":0.10000000000000001,"labelValues":[]}', '100');

        $this->assertSame('app_h_bucket{le="0.1"} 0', $this->lines($registry->render(), 'app_h_bucket')[0]);
    }

    /** @param array<string, mixed> $config */
    private function lenient(string $client, array &$reported, array $config = []): Registry
    {
        return $this->registry(['strict' => false, 'report' => function (\Throwable $e) use (&$reported) {
            $reported[] = $e->getMessage();
        }] + $config, $client);
    }

    /** @return array{0: array<string, string>, 1: list<string>, 2: ?string} */
    private function stored(string $type, string $name): array
    {
        $redis = $this->client('predis');

        return [
            $redis->hgetall("{metrics:}:{$type}:{$name}"),
            $redis->smembers("{metrics:}{$type}_METRIC_KEYS"),
            $redis->zrange("{metrics:}series:{$name}", 0, -1, ['withscores' => true]),
        ];
    }

    private const REFUSED = 'is stored with different labels or buckets. Call forget() to change them.';

    #[DataProvider('clients')]
    public function test_a_writer_with_other_labels_is_refused_until_forget(string $client): void
    {
        $now = 1000;
        $reported = [];
        $old = $this->registry(kind: $client);
        $old->counter('c', 'C', ['a']);
        $old->inc('c', ['a' => 'x']);

        $new = $this->lenient($client, $reported, ['clock' => function () use (&$now) {
            return $now;
        }]);
        $new->counter('c', 'C', ['a', 'b']);
        $before = $old->render();
        $new->inc('c', ['a' => 'x', 'b' => 'y']);
        $new->inc('c', ['a' => 'z', 'b' => 'y']);

        $this->assertSame($before, $old->render());
        $this->assertSame(['Metric [c] '.self::REFUSED], $reported);

        $old->forget('c');
        $new->inc('c', ['a' => 'untried', 'b' => 'y']);
        $this->assertStringNotContainsString('app_c', $old->render());

        $now += 61;
        $new->inc('c', ['a' => 'x', 'b' => 'y']);
        $this->assertStringContainsString('app_c{a="x",b="y",environment="testing"} 1', $old->render());
    }

    #[DataProvider('clients')]
    public function test_a_writer_with_other_buckets_changes_no_key(string $client): void
    {
        $reported = [];
        $old = $this->registry(kind: $client);
        $old->histogram('h', 'H', [], [1, 5]);
        $old->observe('h', 3);
        $before = $this->stored('histogram', 'app_h');

        $new = $this->lenient($client, $reported);
        $new->histogram('h', 'H', [], [1, 6]);
        $new->observe('h', 3);

        $this->assertSame(['Metric [h] '.self::REFUSED], $reported);
        $this->assertSame($before, $this->stored('histogram', 'app_h'));
    }

    #[DataProvider('clients')]
    public function test_bounds_are_compared_with_every_digit(string $client): void
    {
        $old = $this->registry(kind: $client);
        $old->histogram('h', 'H', [], [0.1]);
        $old->observe('h', 3);

        $new = $this->registry(kind: $client);
        $new->histogram('h', 'H', [], [0.10000000000000002]);

        $this->expectExceptionMessage('Metric [h] '.self::REFUSED);
        $new->observe('h', 3);
    }

    #[DataProvider('clients')]
    public function test_the_same_schema_spelled_another_way_is_accepted_and_kept(string $client): void
    {
        $registry = $this->registry(kind: $client);
        $registry->histogram('h', 'H', ['a'], [1, 5]);
        $meta = '{"buckets":[1.0,5.0],"labelNames":["a","environment"],"type":"histogram","help":"theirs","name":"app_h"}';
        $this->client('predis')->hset('{metrics:}:histogram:app_h', '__meta', $meta);

        $registry->observe('h', 3, ['a' => 'x']);

        $this->assertSame($meta, $this->client('predis')->hget('{metrics:}:histogram:app_h', '__meta'));
        $this->assertSame('1', $this->client('predis')->hget('{metrics:}:histogram:app_h', '{"b":5,"labelValues":["x","testing"]}'));
    }

    #[DataProvider('clients')]
    public function test_a_changed_help_text_still_records(string $client): void
    {
        foreach (['First', 'Second'] as $help) {
            $registry = $this->registry(kind: $client);
            $registry->counter('c', $help);
            $registry->inc('c');
        }

        $rendered = $registry->render();
        $this->assertStringContainsString('# HELP app_c First', $rendered);
        $this->assertStringContainsString('app_c{environment="testing"} 2', $rendered);
    }

    #[DataProvider('clients')]
    public function test_a_conflict_is_reported_before_the_series_limit(string $client): void
    {
        $reported = [];
        $old = $this->registry(['max_series' => 1], $client);
        $old->counter('c', 'C', ['a']);
        $old->inc('c', ['a' => 'x']);

        $new = $this->lenient($client, $reported, ['max_series' => 1]);
        $new->counter('c', 'C', ['b']);
        $new->inc('c', ['b' => 'y']);

        $this->assertSame(['Metric [c] '.self::REFUSED], $reported);
    }

    #[DataProvider('clients')]
    public function test_replace_changes_the_labels_and_then_refuses_the_old_writer(string $client): void
    {
        $old = $this->registry(kind: $client);
        $old->gauge('g', 'G', ['a']);
        $old->replace('g', [[1, ['a' => 'x']]]);

        $new = $this->registry(kind: $client);
        $new->gauge('g', 'G', ['b']);
        $new->replace('g', [[2, ['b' => 'y']]]);

        $this->assertSame(['app_g{b="y",environment="testing"} 2'], $this->lines($new->render(), 'app_g'));

        $this->expectExceptionMessage('Metric [g] '.self::REFUSED);
        $old->set('g', 3, ['a' => 'x']);
    }

    #[DataProvider('clients')]
    public function test_a_null_field_in_the_stored_schema_counts_as_absent(string $client): void
    {
        $registry = $this->registry(kind: $client);
        $registry->counter('c', 'C', ['a']);
        $this->client('predis')->hset('{metrics:}:counter:app_c', '__meta', '{"name":"app_c","help":"C","type":"counter","labelNames":["a","environment"],"buckets":null}');

        $registry->inc('c', ['a' => 'x']);

        $this->assertStringContainsString('app_c{a="x",environment="testing"} 1', $registry->render());
    }

    public static function unreadableSchemas(): array
    {
        return [['phpredis', 'not json'], ['phpredis', '1'], ['predis', 'not json'], ['predis', '1']];
    }

    #[DataProvider('unreadableSchemas')]
    public function test_an_unreadable_stored_schema_is_refused_without_stopping_other_metrics(string $client, string $meta): void
    {
        $reported = [];
        $this->client('predis')->hset('{metrics:}:counter:app_c', '__meta', $meta);
        $registry = $this->lenient($client, $reported);
        $registry->counter('c', 'C');
        $registry->counter('d', 'D');

        $registry->inc('c');
        $registry->inc('d');

        $this->assertSame(['Metric [c] '.self::REFUSED], $reported);
        $this->assertSame('1', $this->client('predis')->hget('{metrics:}:counter:app_d', '["testing"]'));
    }

    #[DataProvider('clients')]
    public function test_a_refused_writer_records_again_after_its_own_replace(string $client): void
    {
        $reported = [];
        $old = $this->registry(kind: $client);
        $old->gauge('g', 'G', ['a']);
        $old->set('g', 1, ['a' => 'x']);

        $new = $this->lenient($client, $reported);
        $new->gauge('g', 'G', ['b']);
        $new->set('g', 1, ['b' => 'y']);
        $new->replace('g', [[1, ['b' => 'y']]]);
        $new->set('g', 5, ['b' => 'y']);

        $this->assertSame(['Metric [g] '.self::REFUSED], $reported);
        $this->assertSame(['app_g{b="y",environment="testing"} 5'], $this->lines($new->render(), 'app_g'));
    }

    public static function writeOperations(): array
    {
        $cases = [];
        foreach (['inc', 'set', 'observe', 'replace', 'flush'] as $operation) {
            foreach (['phpredis', 'predis'] as $client) {
                $cases["{$operation} {$client}"] = [$operation, $client];
            }
        }

        return $cases;
    }

    public static function unknownLayouts(): array
    {
        $cases = [];
        foreach (['2' => '2', 'empty' => '', 'zero' => '0', 'padded' => '01', 'hash' => null] as $name => $value) {
            foreach (['phpredis', 'predis'] as $client) {
                $cases["{$name} {$client}"] = [$client, $value];
            }
        }

        return $cases;
    }

    private function operate(Registry $registry, string $operation): void
    {
        $registry->counter('c', 'C', ['a']);
        $registry->gauge('g', 'G', ['a']);
        $registry->histogram('h', 'H', ['a'], [1, 5]);

        match ($operation) {
            'inc' => $registry->inc('c', ['a' => 'x']),
            'set' => $registry->set('g', 7, ['a' => 'x']),
            'observe' => $registry->observe('h', 3, ['a' => 'x']),
            'replace' => $registry->replace('g', [[9, ['a' => 'z']]]),
            'flush' => [$registry->inc('c', ['a' => 'x']), $registry->inc('c', ['a' => 'y']), $registry->flush()],
        };
    }

    /** @return array<string, string> */
    private function dumps(): array
    {
        $redis = $this->client('predis');
        $dumps = [];
        foreach ($redis->keys('*') as $key) {
            $dumps[$key] = $redis->dump($key);
        }
        ksort($dumps);

        return $dumps;
    }

    private function seedUnknownLayout(?string $value): void
    {
        foreach (['inc', 'set', 'observe'] as $operation) {
            $this->operate($this->registry(), $operation);
        }

        $redis = $this->client('predis');
        $redis->del('{metrics:}layout');
        $value === null ? $redis->hset('{metrics:}layout', 'a', '1') : $redis->set('{metrics:}layout', $value);
    }

    private function refusal(?string $value): string
    {
        $found = $value ?? 'WRONGTYPE Operation against a key holding the wrong kind of value';

        return "The store has layout [{$found}], but this version of php-metrics supports only layout [1].";
    }

    #[DataProvider('writeOperations')]
    public function test_the_first_write_sets_the_layout_key(string $operation, string $client): void
    {
        $this->operate($this->registry(['buffer' => $operation === 'flush'], $client), $operation);

        $this->assertSame('1', $this->client('predis')->get('{metrics:}layout'));
    }

    #[DataProvider('clients')]
    public function test_a_refused_schema_or_series_does_not_set_the_layout_key(string $client): void
    {
        $storage = $this->storage($client);
        $storage->write($this->counterAt('a'), 1, 100);
        $this->client('predis')->del('{metrics:}layout');
        $conflicting = Definition::make(Counter::TYPE, 'ns', 'c', 'help', ['b'], [])->data(['x'], 1) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT];

        $this->assertSame(0, $storage->write($this->counterAt('b'), 1, 100));
        $this->assertSame(-1, $storage->write($conflicting, 1, 100));
        $this->assertSame(0, $this->client('predis')->exists('{metrics:}layout'));
    }

    #[DataProvider('clients')]
    public function test_an_emptied_store_is_rebuilt_by_the_next_write(string $client): void
    {
        $registry = $this->registry(kind: $client);
        $registry->counter('c', 'C');
        $registry->inc('c');
        $this->client('predis')->flushdb();

        $registry->inc('c');

        $this->assertSame('1', $this->client('predis')->get('{metrics:}layout'));
        $this->assertNotNull($this->client('predis')->hget('{metrics:}:counter:app_c', '__meta'));
        $this->assertStringContainsString('app_c{environment="testing"} 1', $registry->render());
    }

    #[DataProvider('writeOperations')]
    public function test_an_unknown_layout_refuses_the_write_and_reports_once(string $operation, string $client): void
    {
        $this->seedUnknownLayout('2');
        $reported = [];
        $registry = $this->registry(['buffer' => $operation === 'flush', 'report' => function (\Throwable $e) use (&$reported) {
            $reported[] = $e;
        }], $client);
        $before = $this->dumps();

        $this->operate($registry, $operation);

        $this->assertSame($before, $this->dumps());
        $this->assertCount(1, $reported);
        $this->assertInstanceOf(MetricsException::class, $reported[0]);
        $this->assertSame($this->refusal('2'), $reported[0]->getMessage());

        $this->client('predis')->set('{metrics:}layout', '1');
        $before = $this->dumps();
        $this->operate($registry, $operation);

        $this->assertSame($before, $this->dumps(), 'recording is paused');
        $this->assertCount(1, $reported);
    }

    #[DataProvider('unknownLayouts')]
    public function test_each_unknown_layout_value_stops_writes_and_reads(string $client, ?string $value): void
    {
        $this->seedUnknownLayout($value);
        $reported = [];
        $registry = $this->lenient($client, $reported);
        $before = $this->dumps();
        $storage = $registry->storage();

        $this->operate($registry, 'inc');
        $this->assertSame([$this->refusal($value)], $reported);

        foreach ([
            'render' => fn () => $registry->render(),
            'families' => fn () => $registry->families(),
            'collect' => fn () => $storage->collect(),
            'prune' => fn () => $registry->prune(-60),
            'forget' => fn () => $registry->forget('c'),
        ] as $name => $read) {
            try {
                $read();
                $this->fail("{$name} did not throw");
            } catch (MetricsException $e) {
                $this->assertSame($this->refusal($value), $e->getMessage(), $name);
            }
        }

        $found = $value ?? 'WRONGTYPE Operation against a key holding the wrong kind of value';
        $this->assertSame([-2, $found], $storage->write($this->counterAt('a'), 0, 100));
        $this->assertSame($before, $this->dumps());

        $registry->wipe();
        $this->assertSame([], $this->client('predis')->keys('*'));
    }

    #[DataProvider('clients')]
    public function test_wipe_removes_the_layout_key(string $client): void
    {
        $storage = $this->storage($client);
        $storage->write($this->counterAt('a'), 0, 100);

        $storage->wipeStorage();

        $this->assertSame(0, $this->client('predis')->exists('{metrics:}layout'));
    }

    #[DataProvider('clients')]
    public function test_the_shared_fixture_store_renders_as_expected(string $client): void
    {
        $redis = $this->client('predis');
        foreach (file(__DIR__.'/../Fixtures/layout/store.jsonl', FILE_IGNORE_NEW_LINES) as $line) {
            $redis->executeRaw(json_decode($line, flags: JSON_THROW_ON_ERROR));
        }
        $this->assertSame(0, $redis->exists('{metrics:}layout'));
        $this->assertNotEmpty($redis->keys('{metrics:}owners:*'));
        $this->assertSame(1, $redis->exists('{metrics:}collection_minutes'));
        $registry = $this->registry(kind: $client);

        $this->assertSame(file_get_contents(__DIR__.'/../Fixtures/layout/expected.txt'), $registry->render());

        $registry->counter('after', 'After');
        $registry->inc('after');
        $this->assertSame('1', $redis->get('{metrics:}layout'));
    }
}

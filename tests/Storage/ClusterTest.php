<?php

namespace Vennacor\Metrics\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client;
use Prometheus\Counter;
use Prometheus\Gauge;
use Prometheus\Histogram;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\Adapter;
use Vennacor\Metrics\Definition;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Storage\StorageFactory;
use Vennacor\Metrics\Tests\TestCase;

class ClusterTest extends TestCase
{
    protected function setUp(): void
    {
        if (! getenv('REDIS_CLUSTER')) {
            $this->markTestSkipped('Set REDIS_CLUSTER to host:port of a Redis Cluster node.');
        }

        parent::setUp();
    }

    public static function clients(): array
    {
        return [['phpredis'], ['predis']];
    }

    private function node(): string
    {
        return (string) getenv('REDIS_CLUSTER');
    }

    private function cluster(string $client): \RedisCluster|Client
    {
        if ($client === 'phpredis') {
            $cluster = new \RedisCluster(null, [$this->node()]);
            $cluster->setOption(\Redis::OPT_PREFIX, 'app_database_');

            return $cluster;
        }

        return new Client([$this->node()], ['cluster' => 'redis', 'prefix' => 'app_database_']);
    }

    #[DataProvider('clients')]
    public function test_storage_works_on_a_cluster(string $client): void
    {
        $connection = $this->cluster($client);
        $storage = StorageFactory::make($connection, 'cluster:');
        $storage->wipeStorage();
        $connection->set('other', '1');

        $counter = Definition::make(Counter::TYPE, 'ns', 'c', 'help', ['a'], []);
        $storage->write($counter->data(['old'], 1) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT], 0, 100);
        $results = $storage->pipeline(fn () => [
            $storage->write($counter->data(['new'], 2) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT], 2, 200),
            $storage->write($counter->data(['new'], 3) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT], 2, 200),
            $storage->write($counter->data(['other'], 3) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT], 2, 200),
        ]);
        $this->assertSame([1, 1, 0], $results);
        $before = (new RenderTextFormat)->render($storage->collect());
        $conflicting = Definition::make(Counter::TYPE, 'ns', 'c', 'help', ['b'], []);
        $valid = Definition::make(Counter::TYPE, 'ns', 'd', 'help', [], []);
        $this->assertSame([-1, 1], $storage->pipeline(fn () => [
            $storage->write($conflicting->data(['new'], 1) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT], 2, 200),
            $storage->write($valid->data([], 1) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT], 2, 200),
        ]));
        $this->assertStringStartsWith($before, (new RenderTextFormat)->render($storage->collect()));
        $storage->updateHistogram(Definition::make(Histogram::TYPE, 'ns', 'h', 'help', [], [], [1])->data([], 0.5));
        $storage->updateGauge(Definition::make(Gauge::TYPE, 'ns', 'g', 'help', [], [])->data([], 4) + ['command' => Adapter::COMMAND_SET]);
        $storage->replaceGauge(Definition::make(Gauge::TYPE, 'ns', 's', 'help', ['a'], [])->data([], 0), [[['x'], 7.0]]);

        $this->assertSame(1, $storage->prune(150));
        $this->assertTrue($storage->forget('ns_g'));

        $rendered = (new RenderTextFormat)->render($storage->collect());
        $this->assertStringContainsString('ns_c{a="new"} 5', $rendered);
        $this->assertStringNotContainsString('old', $rendered);
        $this->assertStringContainsString('ns_h_count 1', $rendered);
        $this->assertStringContainsString('ns_s{a="x"} 7', $rendered);
        $this->assertStringNotContainsString('ns_g', $rendered);

        $storage->wipeStorage();
        $this->assertSame([], $storage->collect());
        $this->assertEquals(1, $connection->exists('other'));
    }

    #[DataProvider('clients')]
    public function test_the_layout_key_is_written_checked_and_wiped_on_a_cluster(string $client): void
    {
        $connection = $this->cluster($client);
        $storage = StorageFactory::make($connection, 'cluster:');
        $storage->wipeStorage();
        $connection->set('other', '1');
        $counter = Definition::make(Counter::TYPE, 'ns', 'c', 'help', [], [])->data([], 1) + ['command' => Adapter::COMMAND_INCREMENT_FLOAT];
        $gauge = Definition::make(Gauge::TYPE, 'ns', 's', 'help', [], [])->data([], 0);

        $this->assertSame(1, $storage->write($counter, 0, 100));
        $this->assertEquals('1', $connection->get('{cluster:}layout'));
        $storage->wipeStorage();
        $this->assertEquals(0, $connection->exists('{cluster:}layout'));
        $storage->replaceGauge($gauge, [[[], 1.0]]);
        $this->assertEquals('1', $connection->get('{cluster:}layout'));

        $connection->set('{cluster:}layout', '2');
        $this->assertSame([[-2, '2']], $storage->pipeline(fn () => [$storage->write($counter, 0, 100)]));
        try {
            $storage->replaceGauge($gauge, [[[], 9.0]]);
            $this->fail('replaceGauge did not throw');
        } catch (MetricsException $e) {
            $this->assertStringContainsString('[2]', $e->getMessage());
        }
        $this->assertEquals('1', $connection->hget('{cluster:}:gauge:ns_s', '[]'));
        $this->assertEquals(0, $connection->exists('{cluster:}:counter:ns_c'));

        $storage->wipeStorage();
        $this->assertEquals(0, $connection->exists('{cluster:}layout'));
        $this->assertEquals(1, $connection->exists('other'));
    }
}

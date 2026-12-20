<?php

namespace Vennacor\Metrics\Storage;

use Prometheus\Storage\Redis;
use Prometheus\Storage\RedisClients\PHPRedis;

/** @internal */
final class PhpRedisStorage extends Redis implements Storage
{
    use ReplacesGauges;

    private \Redis|\RedisCluster $client;

    public static function fromConnection(\Redis|\RedisCluster $client): static
    {
        $storage = new self;
        $storage->client = $client;
        $storage->redis = $client instanceof \RedisCluster
            ? new PhpRedisClusterClient($client)
            : PHPRedis::fromExistingConnection($client, []);

        return $storage;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string|int|float>  $args
     */
    private function script(string $lua, array $keys, array $args): mixed
    {
        return $this->client->eval($lua, [...$keys, ...$args], count($keys));
    }

    public function pipeline(\Closure $writes): array
    {
        if ($this->client instanceof \RedisCluster) {
            return $writes();
        }

        $this->client->multi(\Redis::PIPELINE);

        try {
            $writes();
        } finally {
            $results = $this->client->exec();
        }

        return $results;
    }
}

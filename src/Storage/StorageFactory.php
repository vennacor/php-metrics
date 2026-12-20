<?php

namespace Vennacor\Metrics\Storage;

use Predis\Client;
use Prometheus\Storage\AbstractRedis;

/** @internal */
final class StorageFactory
{
    public static function make(\Redis|\RedisCluster|Client $client, string $prefix): Storage
    {
        AbstractRedis::setPrefix(self::tag($prefix));

        return $client instanceof Client
            ? PredisStorage::fromConnection($client)
            : PhpRedisStorage::fromConnection($client);
    }

    public static function tag(string $prefix): string
    {
        $tag = str_replace(['{', '}'], '', $prefix);

        return '{'.($tag === '' ? 'metrics' : $tag).'}';
    }
}

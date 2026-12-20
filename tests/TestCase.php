<?php

namespace Vennacor\Metrics\Tests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Predis\Client;

abstract class TestCase extends PHPUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->client('predis')->flushdb();

        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }

    protected function client(?string $kind = null, string $prefix = ''): \Redis|Client
    {
        $host = getenv('REDIS_HOST') ?: 'redis';

        if (($kind ?? (getenv('REDIS_CLIENT') ?: 'predis')) === 'phpredis') {
            $redis = new \Redis;
            $redis->connect($host, 6379);
            $redis->setOption(\Redis::OPT_PREFIX, $prefix);

            return $redis;
        }

        return new Client(['host' => $host, 'port' => 6379], $prefix === '' ? [] : ['prefix' => $prefix]);
    }
}

<?php

namespace Vennacor\Metrics\Tests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Predis\Client;
use Prometheus\RenderTextFormat;
use Vennacor\Metrics\Registry;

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

    /** @param array<string, mixed> $config */
    protected function registry(array $config = [], ?string $kind = null): Registry
    {
        return Registry::connect($this->client($kind), array_merge([
            'namespace' => 'app',
            'prefix' => 'metrics:',
            'default_labels' => ['environment' => 'testing'],
            'strict' => true,
        ], $config));
    }

    protected function rendered(Registry $r): string
    {
        return (new RenderTextFormat)->render($r->storage()->collect());
    }
}

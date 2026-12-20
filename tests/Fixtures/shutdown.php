<?php

use Predis\Client;
use Vennacor\Metrics\Registry;

require __DIR__.'/../../vendor/autoload.php';

[$host, $port] = explode(':', $argv[1]) + [1 => 6379];

$redis = ($argv[2] ?? 'predis') === 'phpredis'
    ? function () use ($host, $port) {
        $redis = new Redis;
        $redis->connect($host, (int) $port, 0.2);

        return $redis;
    }
: new Client(['host' => $host, 'port' => (int) $port, 'timeout' => 0.2]);

$metrics = Registry::connect($redis, [
    'namespace' => 'app',
    'prefix' => 'metrics:',
    'buffer' => true,
    'report' => fn () => null,
]);

$metrics->counter('jobs', 'Jobs');

for ($i = 0; $i < 3; $i++) {
    $metrics->inc('jobs');
}

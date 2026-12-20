<?php

namespace Vennacor\Metrics\Storage;

use Prometheus\Storage\RedisClients\RedisClient;

/** @internal */
final class PhpRedisClusterClient implements RedisClient
{
    public function __construct(private readonly \RedisCluster $redis) {}

    public function getPrefix(): ?string
    {
        $prefix = $this->redis->getOption(\Redis::OPT_PREFIX);

        return is_string($prefix) && $prefix !== '' ? $prefix : null;
    }

    public function eval(string $script, array $args = [], int $num_keys = 0): void
    {
        $this->redis->eval($script, $args, $num_keys);
    }

    public function set(string $key, mixed $value, mixed $options = null): bool
    {
        return (bool) $this->redis->set($key, $value, $options);
    }

    public function setNx(string $key, mixed $value): void
    {
        $this->redis->setnx($key, $value);
    }

    public function sMembers(string $key): array
    {
        return $this->redis->sMembers($key) ?: [];
    }

    public function hGetAll(string $key): array|false
    {
        return $this->redis->hGetAll($key);
    }

    public function keys(string $pattern): array
    {
        return $this->redis->keys($pattern) ?: [];
    }

    public function get(string $key): string|false
    {
        return $this->redis->get($key);
    }

    public function del(array|string $key, string ...$other_keys): void
    {
        $this->redis->del($key, ...$other_keys);
    }

    public function ensureOpenConnection(): void {}
}

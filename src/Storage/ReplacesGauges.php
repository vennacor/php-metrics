<?php

namespace Vennacor\Metrics\Storage;

use Prometheus\Counter;
use Prometheus\Gauge;
use Prometheus\Histogram;
use Prometheus\MetricFamilySamples;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Number;

/** @internal */
trait ReplacesGauges
{
    private const CHECK_LAYOUT = <<<'LUA'
local found = redis.pcall('GET', KEYS[#KEYS])
if found and found ~= '1' then return {-2, type(found) == 'table' and found.err or found} end

LUA;

    public function write(array $data, int $limit, int $now): mixed
    {
        $field = $valueField = json_encode($data['labelValues']);
        $bucket = '';

        if ($data['type'] === Histogram::TYPE) {
            $data['command'] = self::COMMAND_INCREMENT_FLOAT;
            $le = '"+Inf"';
            foreach ($data['buckets'] as $upper) {
                if ($data['value'] <= $upper) {
                    $le = Number::encode($upper);
                    break;
                }
            }
            $bucket = '{"b":'.$le.',"labelValues":'.$field.'}';
            $valueField = json_encode(['b' => 'sum', 'labelValues' => $data['labelValues']]);
        }

        $meta = $data;
        unset($meta['value'], $meta['labelValues'], $meta['command'], $meta['buckets']);
        $meta = json_encode($meta);

        if ($data['type'] === Histogram::TYPE) {
            $meta = substr($meta, 0, -1).',"buckets":['.implode(',', array_map(Number::encode(...), $data['buckets'])).']}';
        }

        return $this->script(self::CHECK_LAYOUT.<<<'LUA'
local stored = redis.call('HGET', KEYS[1], '__meta')
if stored and stored ~= ARGV[8] then
    local ok, old = pcall(cjson.decode, stored)
    if not ok or type(old) ~= 'table' then return -1 end
    local new = cjson.decode(ARGV[8])
    for _, field in ipairs({'labelNames', 'buckets'}) do
        local a, b = type(old[field]) == 'table' and old[field] or {}, new[field] or {}
        if #a ~= #b then return -1 end
        for i = 1, #a do if a[i] ~= b[i] then return -1 end end
    end
end
local limit = tonumber(ARGV[1])
if limit > 0 and not redis.call('ZSCORE', KEYS[3], ARGV[3]) and redis.call('ZCARD', KEYS[3]) >= limit then return 0 end
redis.call('ZADD', KEYS[3], ARGV[2], ARGV[3])
redis.call(ARGV[4], KEYS[1], ARGV[5], ARGV[6])
if ARGV[7] ~= '' then redis.call('HINCRBY', KEYS[1], ARGV[7], 1) end
redis.call('HSETNX', KEYS[1], '__meta', ARGV[8])
redis.call('SADD', KEYS[2], KEYS[1])
redis.call('SETNX', KEYS[4], '1')
return 1
LUA, [
            $this->toMetricKey($data),
            self::$prefix.$data['type'].self::PROMETHEUS_METRIC_KEYS_SUFFIX,
            $this->seriesKey($data['name']),
            $this->layoutKey(),
        ], [$limit, $now, $field, $this->getRedisCommand($data['command']), $valueField, Number::encode($data['value']), $bucket, $meta]);
    }

    public function prune(int $before): int
    {
        $types = [Counter::TYPE, Gauge::TYPE, Histogram::TYPE];
        $pruned = 0;

        foreach (array_unique(array_column($this->metricKeys(), 0)) as $name) {
            $series = $this->seriesKey($name);
            $stale = array_flip($this->script("return redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', '(' .. ARGV[1])", [$series], [$before]));

            if ($stale === []) {
                continue;
            }

            $emptied = [];

            foreach ($types as $type) {
                $key = $this->toMetricKey(['type' => $type, 'name' => $name]);
                $fields = [];
                $cursor = '0';

                do {
                    [$cursor, $page] = $this->script("return redis.call('HSCAN', KEYS[1], ARGV[1], 'COUNT', 1000)", [$key], [$cursor]);

                    for ($i = 0; $i < count($page); $i += 2) {
                        $at = strpos($page[$i], ',"labelValues":');
                        $member = $at === false ? $page[$i] : substr($page[$i], $at + 15, -1);

                        if (isset($stale[$member])) {
                            $fields[$member][] = $page[$i];
                        }
                    }
                } while ((string) $cursor !== '0');

                foreach (array_chunk($fields, 100, true) as $chunk) {
                    $args = [$before];
                    foreach ($chunk as $member => $names) {
                        array_push($args, $member, count($names), ...$names);
                    }

                    $this->script(<<<'LUA'
local i = 2
while i <= #ARGV do
    local score = redis.call('ZSCORE', KEYS[1], ARGV[i])
    local count = tonumber(ARGV[i + 1])
    if score and tonumber(score) < tonumber(ARGV[1]) then
        redis.call('HDEL', KEYS[2], unpack(ARGV, i + 2, i + 1 + count))
    end
    i = i + 2 + count
end
LUA, [$series, $key], $args);
                }

                $emptied[] = $fields === [] ? 0 : 1;
            }

            $pruned += (int) $this->script(<<<'LUA'
for i = 2, 4 do
    if ARGV[i] == '1' and redis.call('HLEN', KEYS[i]) == 1 and redis.call('HEXISTS', KEYS[i], '__meta') == 1 then
        redis.call('DEL', KEYS[i])
        redis.call('SREM', KEYS[i + 3], KEYS[i])
    end
end
return redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', '(' .. ARGV[1])
LUA, [
                $series,
                ...array_map(fn ($type) => $this->toMetricKey(['type' => $type, 'name' => $name]), $types),
                ...array_map(fn ($type) => self::$prefix.$type.self::PROMETHEUS_METRIC_KEYS_SUFFIX, $types),
            ], [$before, ...$emptied]);
        }

        return $pruned;
    }

    public function collect(bool $sortMetrics = true): array
    {
        $this->redis->ensureOpenConnection();
        $this->checkLayout();

        return array_map(
            fn (array $metric) => new MetricFamilySamples($metric),
            array_merge($this->collectHistograms(), $this->collectGauges($sortMetrics), $this->collectCounters($sortMetrics)),
        );
    }

    public function families(): iterable
    {
        $keys = $this->metricKeys();
        usort($keys, fn (array $a, array $b) => strcmp($a[0], $b[0]));

        return $this->read($keys);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $keys
     * @return \Generator<int, array{name: string, help: string, type: string, labelNames: list<string>, buckets?: list<mixed>, series: list<array{0: list<mixed>, 1: mixed, 2?: mixed}>}>
     */
    private function read(array $keys): \Generator
    {
        foreach ($keys as [, $type, $key]) {
            $raw = $this->redis->hGetAll($key);

            if (! isset($raw['__meta'])) {
                continue;
            }

            $family = json_decode($raw['__meta'], true);
            unset($raw['__meta']);

            if ($type !== Histogram::TYPE) {
                $series = [];
                foreach ($raw as $field => $value) {
                    $series[] = [(array) json_decode((string) $field, true), $value];
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $this->throwMetricJsonException($key, $family['name']);
                    }
                }
                unset($raw);
                usort($series, fn (array $a, array $b) => strcmp(implode('', $a[0]), implode('', $b[0])));

                yield $family + ['series' => $series];

                continue;
            }

            $values = $labels = [];
            foreach ($raw as $field => $value) {
                $d = json_decode((string) $field, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $this->throwMetricJsonException($key);
                }
                $id = serialize($d['labelValues']);
                $le = substr((string) $field, 5, strpos((string) $field, ',"labelValues":') - 5);
                $values[$id][$le] = $value;
                if ($d['b'] != 'sum') {
                    $labels[$id] ??= $d['labelValues'];
                }
            }
            unset($raw);

            $family['buckets'] = array_map(Number::encode(...), $family['buckets']);
            $buckets = [...$family['buckets'], '"+Inf"'];
            $family['buckets'][] = '+Inf';
            $labels = array_values($labels);
            sort($labels);
            $series = [];

            foreach ($labels as $labelValues) {
                $value = $values[serialize($labelValues)];
                $count = 0;
                $counts = [];
                foreach ($buckets as $bucket) {
                    $counts[] = $count += $value[$bucket] ?? 0;
                }
                $series[] = [$labelValues, $counts, $value['"sum"'] ?? null];
            }

            yield $family + ['series' => $series];
        }
    }

    /** @return list<array{0: string, 1: string, 2: string}> name, type and unprefixed key of each stored metric */
    private function metricKeys(): array
    {
        $this->redis->ensureOpenConnection();
        $this->checkLayout();
        $keys = [];

        foreach ([Histogram::TYPE, Gauge::TYPE, Counter::TYPE] as $type) {
            $offset = strlen($this->toMetricKey(['type' => $type, 'name' => '']));
            foreach ($this->redis->sMembers(self::$prefix.$type.self::PROMETHEUS_METRIC_KEYS_SUFFIX) as $key) {
                $key = $this->removePrefixFromKey($key);
                $keys[] = [substr($key, $offset), $type, $key];
            }
        }

        return $keys;
    }

    public function wipeStorage(): void
    {
        $this->redis->ensureOpenConnection();
        $keys = [self::$prefix.'otlp_start', $this->layoutKey()];

        foreach ([Counter::TYPE, Gauge::TYPE, Histogram::TYPE] as $type) {
            $offset = strlen($this->toMetricKey(['type' => $type, 'name' => '']));
            $members = $this->script(<<<'LUA'
local members = redis.call('SMEMBERS', KEYS[1])
redis.call('UNLINK', KEYS[1])
return members
LUA, [self::$prefix.$type.self::PROMETHEUS_METRIC_KEYS_SUFFIX], []);

            foreach ((array) $members as $key) {
                $key = $this->removePrefixFromKey($key);
                array_push($keys, $key, $this->seriesKey(substr($key, $offset)));
            }
        }

        foreach (array_chunk(array_values(array_unique($keys)), 100) as $chunk) {
            $this->script("return redis.call('UNLINK', unpack(KEYS))", $chunk, []);
        }
    }

    public function forget(string $name): bool
    {
        $this->redis->ensureOpenConnection();
        $this->checkLayout();

        $types = [Counter::TYPE, Gauge::TYPE, Histogram::TYPE];
        $found = array_filter($types, fn ($type) => (bool) $this->redis->hGetAll($this->toMetricKey(['type' => $type, 'name' => $name])));

        $this->redis->eval(
            <<<'LUA'
for i = 1, #KEYS / 2 do
    redis.call('DEL', KEYS[i])
    redis.call('SREM', KEYS[i + #KEYS / 2], KEYS[i])
end
LUA,
            array_merge(
                array_map(fn ($type) => $this->toMetricKey(['type' => $type, 'name' => $name]), $types),
                array_map(fn ($type) => self::$prefix.$type.self::PROMETHEUS_METRIC_KEYS_SUFFIX, $types),
            ),
            count($types) * 2
        );
        $this->redis->del($this->seriesKey($name));

        return $found !== [];
    }

    public function replaceGauge(array $data, array $rows): void
    {
        $this->redis->ensureOpenConnection();
        unset($data['value'], $data['labelValues'], $data['command']);

        $args = [json_encode($data)];
        foreach ($rows as [$labelValues, $value]) {
            $args[] = json_encode($labelValues);
            $args[] = Number::encode($value);
        }

        $result = $this->script(self::CHECK_LAYOUT.<<<'LUA'
redis.call('DEL', KEYS[1])
redis.call('HSET', KEYS[1], '__meta', ARGV[1])
for i = 2, #ARGV, 2 do
    redis.call('HSET', KEYS[1], ARGV[i], ARGV[i + 1])
end
redis.call('SADD', KEYS[2], KEYS[1])
redis.call('SETNX', KEYS[3], '1')
LUA, [
            $this->toMetricKey($data),
            self::$prefix.Gauge::TYPE.self::PROMETHEUS_METRIC_KEYS_SUFFIX,
            $this->layoutKey(),
        ], $args);

        if (is_array($result)) {
            throw MetricsException::unsupportedLayout($result[1]);
        }
    }

    private function checkLayout(): void
    {
        $result = $this->script(self::CHECK_LAYOUT.'return 1', [$this->layoutKey()], []);

        if (is_array($result)) {
            throw MetricsException::unsupportedLayout($result[1]);
        }
    }

    private function layoutKey(): string
    {
        return self::$prefix.'layout';
    }

    private function seriesKey(string $name): string
    {
        return self::$prefix.'series:'.$name;
    }
}

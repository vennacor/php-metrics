<?php

namespace Vennacor\Metrics\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use Vennacor\Metrics\MetricsException;
use Vennacor\Metrics\Tests\TestCase;

class WriteCasesTest extends TestCase
{
    public static function cases(): array
    {
        $json = file_get_contents(__DIR__.'/../Fixtures/layout/writes.json');
        $typed = json_decode($json, flags: JSON_THROW_ON_ERROR);
        $cases = [];

        foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $i => $case) {
            foreach (['phpredis', 'predis'] as $client) {
                $cases["{$case['name']} {$client}"] = [$client, $case, $typed[$i]->store];
            }
        }

        return $cases;
    }

    #[DataProvider('cases')]
    public function test_a_write_case_stores_exactly_what_it_lists(string $client, array $case, \stdClass $store): void
    {
        foreach ($case['before'] as $command) {
            $this->client('predis')->executeRaw($command);
        }

        $writers = $reported = [];
        $config = $case['settings'] + [
            'clock' => fn () => $case['now'],
            'report' => function (\Throwable $e) use (&$reported) {
                $reported[] = $e->getMessage();
            },
        ];

        foreach ($case['steps'] as $i => $step) {
            $writer = $writers[$step['writer']] ??= $this->registry($config, $client);
            $refused = $step['refused'] ?? false;
            $before = $this->stored();
            $reported = [];

            try {
                match ($step['op']) {
                    'counter' => $writer->counter($step['name'], $step['help'], $step['labels']),
                    'histogram' => $writer->histogram($step['name'], $step['help'], $step['labels'], $step['buckets']),
                    'inc' => $writer->inc($step['name'], $step['labels'], $step['value']),
                    'observe' => $writer->observe($step['name'], $step['value'], $step['labels']),
                };
            } catch (MetricsException $e) {
                $reported[] = $e->getMessage();
            }

            $this->assertSame($refused, $reported !== [], "step {$i} refused: ".implode(', ', $reported));

            if ($refused) {
                $this->assertSame($before, $this->stored(), "step {$i} changed the store");
            }
        }

        $this->assertStore((array) $store, $this->stored());
    }

    /** @return array<string, array{0: string, 1: mixed}> every key with its type and content */
    private function stored(): array
    {
        $redis = $this->client('predis');
        $stored = [];

        foreach ($redis->keys('*') as $key) {
            $type = (string) $redis->type($key);
            $content = match ($type) {
                'string' => $redis->get($key),
                'set' => $redis->smembers($key),
                'zset' => $redis->zrange($key, 0, -1, ['withscores' => true]),
                'hash' => $redis->hgetall($key),
            };

            if ($type === 'set') {
                sort($content, SORT_STRING);
            } elseif (is_array($content)) {
                ksort($content, SORT_STRING);
            }

            $stored[$key] = [$type, $content];
        }

        ksort($stored, SORT_STRING);

        return $stored;
    }

    /** @param array<string, mixed> $expected */
    private function assertStore(array $expected, array $stored): void
    {
        ksort($expected, SORT_STRING);
        $this->assertSame(array_keys($expected), array_keys($stored));

        foreach ($expected as $key => $want) {
            [$type, $got] = $stored[$key];
            $this->assertSame(match (true) {
                is_string($want) => 'string',
                is_array($want) => 'set',
                property_exists($want, '__meta') => 'hash',
                default => 'zset',
            }, $type, $key);

            if ($type === 'set') {
                sort($want, SORT_STRING);
            } elseif ($type !== 'string') {
                $want = (array) $want;
                ksort($want, SORT_STRING);
            }

            if ($type === 'zset') {
                $this->assertSame([], array_filter($want, is_string(...)), $key);
                $want = array_map(floatval(...), $want);
                $got = array_map(floatval(...), $got);
            }

            if ($type === 'hash') {
                $want['__meta'] = $this->canonical($want['__meta']);
                $this->assertArrayHasKey('__meta', $got, $key);
                $got['__meta'] = $this->canonical(json_decode($got['__meta'], flags: JSON_THROW_ON_ERROR));
            }

            $this->assertSame($want, $got, $key);
        }
    }

    private function canonical(mixed $json): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if ($value instanceof \stdClass) {
                $members = (array) $value;
                ksort($members, SORT_STRING);

                return (object) array_map($sort, $members);
            }

            return match (true) {
                is_array($value) => array_map($sort, $value),
                is_int($value), is_float($value) => $value + 0.0,
                default => $value,
            };
        };

        return json_encode($sort($json), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}

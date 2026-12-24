# php-metrics

[![tests](https://github.com/vennacor/php-metrics/actions/workflows/tests.yml/badge.svg)](https://github.com/vennacor/php-metrics/actions/workflows/tests.yml)

Records Prometheus metrics from plain PHP into a shared Redis using [promphp/prometheus_client_php](https://github.com/PromPHP/prometheus_client_php). Every PHP-FPM worker, cron script and app writes to the same Redis, and one `/metrics` response exposes the totals. It needs no framework. laravel-metrics and django-metrics share its Redis layout, so apps built on any of them can write to the same series.

## Requirements

- PHP 8.2+ with `ext-mbstring`
- phpredis or Predis 3.8.1 or later
- Redis 6 or later, or Valkey 8; single-node or Redis Cluster
- Optional: `ext-apcu`, see [Errors](#errors)

## Installation

Until the package is on Packagist, add the repository first:

```bash
composer config repositories.php-metrics '{"type": "vcs", "url": "https://github.com/vennacor/php-metrics", "no-api": true}'
composer require vennacor/php-metrics:~1.0.0@rc
```

Install either `ext-redis` or `predis/predis`; the package requires neither.

## Quick start

```php
use Vennacor\Metrics\Registry;

$metrics = Registry::connect($redis, [
    'namespace' => 'shop',
    'prefix' => 'shop_metrics_',
    'default_labels' => ['environment' => 'production', 'app' => 'portal'],
    'report' => fn (\Throwable $e) => \Sentry\captureException($e),
]);

$metrics->counter('orders_total', 'Orders by state', ['state']);
$metrics->inc('orders_total', ['state' => 'cart_started']);

echo $metrics->render();
```

`$redis` is a `\Redis`, `\RedisCluster` or `Predis\Client`, or a closure that returns one. With a closure the connection opens on the first write, so a request that records nothing never touches Redis.

`render()` returns the Prometheus text for everything stored under the prefix, including metrics this process never defined:

```
shop_orders_total{state="cart_started",environment="production",app="portal"} 1
```

There is no facade and no static accessor. Keep the `Registry` wherever you keep your other services.

## Configuration

Passed as the second argument of `Registry::connect()`. Only `namespace` and `prefix` are required. Unknown keys throw `InvalidArgumentException`, so a typo fails at boot.

| Key | Default | Meaning |
| --- | --- | --- |
| `namespace` | required | prefix of exported names, `<namespace>_<name>`; must match `[a-zA-Z_:][a-zA-Z0-9_:]*`, otherwise `connect()` throws |
| `prefix` | required | Redis key prefix; apps sharing series use the same value |
| `default_labels` | `[]` | appended to every metric's labels |
| `buffer` | `false` | buffer writes in memory; see [Buffering](#buffering) |
| `histogram_buckets` | `null` | default buckets; `null` means promphp's defaults |
| `buckets` | `[]` | buckets per metric name; wins over the `histogram()` argument |
| `max_series` | `1000` | series limit per metric; `0` turns it off |
| `series_limits` | `[]` | series limit per metric name, falling back to `max_series` |
| `strict` | `false` | throw `MetricsException` on definition and label errors instead of reporting them |
| `report` | writes the message with `error_log()` | called with a `\Throwable` for reported errors; must not throw, and anything it throws is swallowed |
| `clock` | `time(...)` | returns the current Unix time |

Exported names are `<namespace>_<name>`. Counters get no `_total` suffix, which keeps output compatible with spatie/promphp. `default_labels` are appended after each metric's own labels.

Use one prefix per PHP process. The storage keeps the Redis prefix in a static, so two registries with different prefixes in one process share the last one set.

The Redis client must not use a phpredis `serializer` or `compression` option; they corrupt the values promphp stores. Use a dedicated Redis connection with short timeouts so a slow Redis cannot hold up a request. Reads and writes both run Lua scripts, so a Redis user with restricted commands needs `EVAL` and `GET`, even if it only calls `render()`. On Redis 7 and later its key pattern must also allow reading and writing (`~{<prefix>}*`, not `%R~{<prefix>}*`), because Redis counts every key passed to `EVAL` as written. If the client has its own key prefix, put it before the brace. The user still cannot write if it has no write commands.

For Redis Cluster, pass a `\RedisCluster` or a Predis client configured for the cluster. Keys are named `{<prefix>}...`, with any braces removed from the prefix and `metrics` used for an empty one, so all metrics under a prefix hash to one slot: the cluster gives failover, not sharding of metrics.

Changing labels:

The first definition of a metric wins. A write with other label names or buckets than the stored ones is dropped and reported like the [errors](#errors) below.

- Adding, removing, renaming or reordering a label, and changing buckets, needs `forget('name')`. Run it once the old workers are gone, or one of them can write the old labels back first. Until then the new workers' values are dropped.
- A process that was refused starts recording again within a minute of `forget()`. Pruning a metric's last series has the same effect as `forget()`.
- `replace()` is not refused, because it replaces every series of the gauge. It can change labels without `forget()`.
- Changed help text appears after `forget()`.
- Changing a metric's type under the same name exports it twice, which Prometheus rejects. Forget the metric after the rollout.
- Changing the names in `default_labels` refuses every metric until `wipe()`. Changing only their values needs nothing, but a running process keeps the values each metric was first defined with.

## Defining metrics

Define metrics on every request or process that records them, after `connect()`:

```php
$metrics->counter('orders_total', 'Orders placed', ['channel']);
$metrics->gauge('queue_depth', 'Jobs waiting', ['queue']);
$metrics->histogram('checkout_seconds', 'Checkout duration', ['method'], [0.1, 0.5, 1, 5]);
```

Arguments are `name`, `help`, `labels`; `histogram()` takes optional buckets as the fourth argument, falling back to `histogram_buckets`. Buckets set for the metric's name in `buckets` win over both.

Defining a name again in the same process returns the first definition. A second definition with another type, labels or buckets is also reported as an error.

Each call returns a `Definition`. `definition($name)` and `definitions()` return what has been defined in this process.

## Recording

```php
$metrics->inc('orders_total', ['channel' => 'web']);
$metrics->inc('orders_total', ['channel' => 'api'], by: 5);

$metrics->set('queue_depth', 42, ['queue' => 'default']);
$metrics->inc('queue_depth', ['queue' => 'default']);   // inc works on counters and gauges, dec on gauges
$metrics->dec('queue_depth', ['queue' => 'default']);

$metrics->observe('checkout_seconds', 0.42, ['method' => 'card']);

$result = $metrics->time('checkout_seconds', fn () => $checkout->run(), ['method' => 'card']);
```

`time()` returns the callback's result. If the callback throws, the duration is still observed and the exception is rethrown.

Label values are cast to strings: `true`/`false`, `''` for `null`, `->value` for backed enums. A value longer than 200 characters is cut to its first 200, so two values that differ only after that share a series.

### Errors

Definition and label errors (unknown metric, missing or unknown label, wrong type, negative counter increment, a value that is `NAN` or infinite) throw `MetricsException` when `strict` is on and when faked. Otherwise they are reported once per message per hour and the call is dropped.

Redis failures never throw from recording calls or `flush()`. The first is reported, then recording pauses for 30 seconds. `render()`, `prune()`, `forget()` and `wipe()` do throw when Redis is down.

With the [APCu](https://www.php.net/apcu) extension enabled, the pause and the once-per-message reporting are shared by all PHP-FPM workers on a server. Without it they are kept per process, and since PHP-FPM discards in-process state after each request, every request during a Redis outage waits for the connection timeout and reports the failure again. Install APCu on PHP-FPM servers, and keep the connection timeouts short either way.

### Series limit

Each metric stores at most `max_series` label combinations (1000 by default) in Redis. Past the limit, new combinations are dropped and reported like the errors above, while existing ones keep updating. This stops a label filled with user IDs or URLs from growing the shared Redis without bound. `forget()` resets the count.

Combinations already stored always keep updating. Series that stopped updating hold their slot until [`prune()`](#pruning) removes them. A dropped combination is remembered for a minute per process, so writes to it skip Redis.

`series_limits` sets the limit per metric name and falls back to `max_series`. The check runs in the same Redis script as the write, so it costs no extra round trip. The script also records when the combination was last written, which `prune()` uses. `replace()` rows are not limited, because each call replaces the gauge's whole series set.

## Gauges from a cron script

A gauge whose values come from somewhere else, such as a queue length or a count of rows in a table, is written by a script you run on a schedule. `set()` writes one series:

```php
$metrics->gauge('queue_depth', 'Jobs waiting', ['queue']);
$metrics->set('queue_depth', 42, ['queue' => 'default']);
```

`replace()` replaces the gauge's whole series set, for a gauge whose label values come and go. `$rows` is a list of `[value, labels]`:

```php
$metrics->gauge('jobs_by_state', 'Jobs by state', ['state']);
$metrics->replace('jobs_by_state', [
    [12, ['state' => 'pending']],
    [3, ['state' => 'running']],
]);
```

A state missing from the rows disappears, whichever app wrote it. When several apps share a prefix, call `replace()` for a given gauge from one of them only, or each call erases the other app's rows.

Invalid rows follow the same policy as other recording calls: they throw when strict or faked, otherwise they are reported and the whole replacement is dropped, never a partial one.

## Buffering

By default every call writes to Redis immediately. Set `'buffer' => true` to aggregate in memory and write in one flush, a single pipeline (one command per series on a phpredis cluster connection). The buffer flushes:

- at PHP shutdown, through a shutdown function that `connect()` registers
- automatically every 1000 buffered entries
- when you call `flush()`

A long-running process, such as a queue worker or a daemon, does not shut down between units of work. Call `$metrics->flush()` at the end of each one.

The package does not call `fastcgi_finish_request()`. If you want the flush to happen after the response is sent, call it yourself before shutdown.

Labels or buckets that differ from the stored ones, and the series limit, are checked in Redis, so with buffering they come up at the flush, not at the call that recorded the value. They are then reported, even when `strict` is on. The exception is a call that fills the buffer: it flushes by itself, and with `strict` on it throws the first of these errors, whichever metric it is about.

A process that crashes loses its unflushed values. That is the trade-off for fewer Redis round trips.

## Serving /metrics

`render()` returns the exposition text. Serve it with the Prometheus content type:

```php
<?php

require __DIR__.'/vendor/autoload.php';

$metrics = require __DIR__.'/metrics.php';

header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
echo $metrics->render();
```

The package does not authorize requests. Restrict access to Prometheus yourself, for example by IP in the web server or with a token check before `render()`.

## Pruning

`prune(int $olderThanSeconds)` deletes series not written in that many seconds, such as removed routes or queues, and metrics left with no series. It returns the number of series deleted. Run it daily from cron:

```php
$deleted = $metrics->prune(90 * 86400);
```

Keep the window longer than your least frequent writes: a gauge set once and then left alone, such as the last success of a quarterly task, is pruned too. Gauges written with `replace()` are not, since each call replaces their series.

`forget('name')` deletes one stored metric by its short name, without the namespace, and returns whether it existed. `wipe()` deletes every metric under the prefix.

## Sharing series between apps

Two apps write to the same series when they use the same:

- `namespace`
- `prefix`
- label names for the metric, in the same order
- default label names
- buckets, for a histogram
- series limits, for the metric

Each app defines the metrics it writes. For a metric both apps write, such as `orders_total{state}`, each app increments its own states and Prometheus sees one metric.

Every app must use the same label names, default label names and buckets for a shared metric. The app that writes it first sets them, and writes from an app that differs are refused. Default label values can differ, which is how an `app` label tells the apps apart.

`wipe()` clears every app on the prefix. Use a different prefix for metrics that should stay separate.

## Testing

`fake()` records calls in memory instead of Redis, turns `strict` on, and returns the fake. The assertions need PHPUnit:

```php
$metrics->fake();
$metrics->counter('orders_total', 'Orders placed', ['channel']);

$checkout->run();

$metrics->assertIncremented('orders_total', ['channel' => 'web']);
$metrics->assertIncremented('orders_total', ['channel' => 'web'], by: 1);
```

Available assertions: `assertIncremented($name, $labels = null, $by = null)`, `assertSet($name, $value, $labels = null)`, `assertObserved($name, $labels = null, $times = null)` and `assertNothingRecorded()`. Label arguments match as a subset. Metrics must be defined before asserting. `replace()` rows count as `assertSet()` calls.

## Versioning

Releases follow [semantic versioning](https://semver.org/). Classes and methods marked `@internal` are not covered by semantic versioning and can change in any release; laravel-metrics is built on them and is released alongside. Besides the PHP API, the Redis key layout and the exported text are public API: changing them breaks apps that share series, so it only happens in a major release. The layout is described in [redis-layout.md](https://github.com/vennacor/metrics-spec/blob/main/redis-layout.md) in metrics-spec. It has a version, held in the `{<prefix>}layout` key. A store whose layout this release does not support is left unchanged: writes are dropped and reported, and `render()`, `prune()` and `forget()` throw. `wipe()` still works. Each release's changes are in [CHANGELOG.md](CHANGELOG.md).

| php-metrics | PHP |
| --- | --- |
| 1.x | 8.2 to 8.5 |

Support for a PHP version is dropped only in a major release.

## License

MIT. See [LICENSE](LICENSE).

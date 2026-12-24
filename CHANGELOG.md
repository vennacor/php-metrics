# Changelog

## [Unreleased]

## [1.0.0-rc.3] - 2026-12-24

### Added

- The Redis layout has a version, held in the `{<prefix>}layout` key. It is `1`, and a store without the key is version 1. On any other value, writes and `replace()` change nothing and report it, and `render()`, `prune()` and `forget()` throw `MetricsException`. `wipe()` still works. The [layout document](https://github.com/vennacor/metrics-spec/blob/main/redis-layout.md) is in metrics-spec.
- Shared write cases in metrics-spec say what each recording call must store, and the tests run them.

### Changed

- Every number written to Redis has one spelling, whatever the client, the argument type and the `precision` and `serialize_precision` settings are. Bucket bounds are floats, so `1` and `1.0` are the same bucket, and values keep every digit.
- The `le` label and gauge values print `1.0e-7` instead of `1.0E-7`, and a gauge set to `-0.0` prints `0` instead of `-0`.
- The first definition of a metric wins. Defining a name again in one process returns the first definition, and reports an error if type, labels or buckets differ.
- A write whose label names or buckets differ from the stored ones is dropped and reported. Call `forget()` to change them. `replace()` is not affected.

### Upgrading

- Before deploying, check the permissions of any Redis user that only reads metrics. `render()` now runs a Lua script, so the user also needs `EVAL` and `GET`. On Redis 7 and later its key pattern must allow reading and writing (`~{<prefix>}*`, not `%R~{<prefix>}*`), because Redis counts every key passed to `EVAL` as written. If the client has its own key prefix, put it before the brace. The user still cannot write if it has no write commands.
- Stores written by earlier release candidates are wiped once with `wipe()`, after the last old worker has stopped.
- A label or bucket change now needs `forget('name')` once the old workers are gone. Changing the names in `default_labels` needs `wipe()`.

## [1.0.0-rc.2] - 2026-12-20

### Changed

- Label values longer than 200 characters are cut to the first 200.
- `max_series` and `series_limits` must be whole numbers, 0 or more. Anything else fails at `connect()`, where it used to turn the limit off.

### Fixed

- A value that is `NAN` or infinite is rejected like other recording errors. It used to take a series slot without storing a value, and on Predis it paused recording for 30 seconds.
- Histogram buckets must be finite.
- Help text with invalid UTF-8 no longer breaks every scrape of the prefix.
- Metric, label and namespace names ending in a newline are rejected.
- The prefix `0` is used as given, where it used to fall back to `metrics`.
- With buffering on, label values containing a NUL byte no longer merge two series.

## [1.0.0-rc.1] - 2026-12-20

### Added

- `Registry`, the entry point: `connect()` builds it from a `\Redis`, `\RedisCluster` or `Predis\Client`, or a closure returning one.
- Counters, gauges and histograms with `inc()`, `dec()`, `set()`, `observe()` and `time()`.
- `replace()` for gauges whose series come and go.
- `render()` for the Prometheus exposition text, and `families()`.
- `prune()`, `forget()` and `wipe()` for stored metrics.
- Optional in-memory buffering with a shutdown flush and `flush()`.
- A per-metric series limit, checked in the same Redis script as the write.
- Error reporting through a `report` callback, with a pause after Redis failures shared across PHP-FPM workers when APCu is enabled.
- `fake()` and the `assertIncremented()`, `assertSet()`, `assertObserved()` and `assertNothingRecorded()` assertions.
- Validation of `default_labels`, `report` and `clock` when `connect()` is called, so a bad value fails at boot.
- Phpredis, Predis and Redis Cluster support, with the same Redis layout as laravel-metrics and django-metrics.

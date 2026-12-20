# Changelog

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

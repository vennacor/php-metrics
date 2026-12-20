<?php

namespace Vennacor\Metrics;

/** @internal */
final class ArraySettings implements Settings
{
    private const KEYS = [
        'namespace', 'prefix', 'default_labels', 'buffer', 'histogram_buckets',
        'buckets', 'max_series', 'series_limits', 'strict', 'report', 'clock',
    ];

    public readonly bool $buffer;

    private readonly string $namespace;

    private readonly string $prefix;

    /** @var array<string, mixed> */
    private readonly array $config;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        foreach (array_keys($config) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                throw new \InvalidArgumentException("Unknown metrics setting [{$key}].");
            }
        }

        foreach (['namespace', 'prefix'] as $key) {
            if (! isset($config[$key])) {
                throw new \InvalidArgumentException("Missing required metrics setting [{$key}].");
            }
        }

        if (! preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*\z/', $config['namespace'])) {
            throw new \InvalidArgumentException("Invalid metrics namespace [{$config['namespace']}].");
        }

        $labels = $config['default_labels'] ?? [];
        if (! is_array($labels)) {
            throw new \InvalidArgumentException('Metrics setting [default_labels] must be an array.');
        }

        foreach (array_keys($labels) as $label) {
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\z/', (string) $label) || str_starts_with((string) $label, '__')) {
                throw new \InvalidArgumentException("Invalid default label name [{$label}].");
            }
        }

        $limits = $config['series_limits'] ?? [];
        if (! is_array($limits)) {
            throw new \InvalidArgumentException('Metrics setting [series_limits] must be an array.');
        }

        foreach (['max_series' => [$config['max_series'] ?? null], 'series_limits' => $limits] as $key => $values) {
            foreach ($values as $limit) {
                if ($limit !== null && (is_bool($limit) || filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false)) {
                    throw new \InvalidArgumentException("Metrics setting [{$key}] must be a whole number, 0 or more.");
                }
            }
        }

        foreach (['report', 'clock'] as $key) {
            if (isset($config[$key]) && ! is_callable($config[$key])) {
                throw new \InvalidArgumentException("Metrics setting [{$key}] must be callable.");
            }
        }

        $this->namespace = $config['namespace'];
        $this->prefix = $config['prefix'];
        $this->buffer = (bool) ($config['buffer'] ?? false);
        $this->config = $config;
    }

    public function namespace(): string
    {
        return $this->namespace;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function defaultLabels(): array
    {
        return $this->config['default_labels'] ?? [];
    }

    public function buckets(string $name): ?array
    {
        return $this->config['buckets'][$name] ?? null;
    }

    public function histogramBuckets(): ?array
    {
        return $this->config['histogram_buckets'] ?? null;
    }

    public function seriesLimit(string $name): int
    {
        return (int) ($this->config['series_limits'][$name] ?? $this->config['max_series'] ?? 1000);
    }

    public function strict(): bool
    {
        return (bool) ($this->config['strict'] ?? false);
    }

    public function now(): int
    {
        return isset($this->config['clock']) ? (int) ($this->config['clock'])() : time();
    }

    public function report(\Throwable $e): void
    {
        try {
            isset($this->config['report'])
                ? ($this->config['report'])($e)
                : error_log('php-metrics: '.$e->getMessage());
        } catch (\Throwable) {
        }
    }
}

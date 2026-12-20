<?php

namespace Vennacor\Metrics;

/** @internal */
final class Guard
{
    const COOLDOWN_SECONDS = 30;

    /** @var array<string, int> */
    private array $until = [];

    public function __construct(private readonly Settings $settings) {}

    public function run(\Closure $fn): mixed
    {
        if ($this->until('cooldown') > $this->settings->now()) {
            return null;
        }

        try {
            return $fn();
        } catch (\Throwable $e) {
            if ($this->once('cooldown', self::COOLDOWN_SECONDS)) {
                try {
                    $this->settings->report($e);
                } catch (\Throwable) {
                }
            }

            return null;
        }
    }

    public function once(string $key, int $seconds): bool
    {
        $now = $this->settings->now();

        if ($this->until($key) > $now) {
            return false;
        }

        if (self::shared()) {
            $old = apcu_fetch($shared = $this->sharedKey($key));

            return $old === false ? apcu_add($shared, $now + $seconds, $seconds) : apcu_cas($shared, $old, $now + $seconds);
        }

        $this->until[$key] = $now + $seconds;

        return true;
    }

    private static function shared(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    private function until(string $key): int
    {
        return (int) (self::shared() ? apcu_fetch($this->sharedKey($key)) : ($this->until[$key] ?? 0));
    }

    private function sharedKey(string $key): string
    {
        return 'php-metrics:'.$this->settings->prefix().':'.$key;
    }
}

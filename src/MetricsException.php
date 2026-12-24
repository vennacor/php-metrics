<?php

namespace Vennacor\Metrics;

final class MetricsException extends \RuntimeException
{
    /** @internal */
    public static function unsupportedLayout(string $found): self
    {
        return new self("The store has layout [{$found}], but this version of php-metrics supports only layout [1].");
    }
}

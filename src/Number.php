<?php

namespace Vennacor\Metrics;

/** @internal */
final class Number
{
    public static function encode(float $value): string
    {
        // Adding 0.0 turns -0.0 into 0.0.
        return sprintf('%.*h', -1, $value + 0.0);
    }
}

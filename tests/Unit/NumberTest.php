<?php

namespace Vennacor\Metrics\Tests\Unit;

use Vennacor\Metrics\Number;
use Vennacor\Metrics\Tests\TestCase;

class NumberTest extends TestCase
{
    public function test_every_pair_encodes_to_its_text(): void
    {
        $pairs = json_decode(file_get_contents(__DIR__.'/../Fixtures/numbers.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($pairs);
        foreach ($pairs as [$number, $text]) {
            $this->assertSame($text, Number::encode($number), $text);
        }
    }
}

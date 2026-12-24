<?php

namespace Vennacor\Metrics\Tests\Unit;

use Vennacor\Metrics\Tests\TestCase;

class SharedFixturesTest extends TestCase
{
    public function test_copies_match_their_source(): void
    {
        $source = json_decode(file_get_contents(__DIR__.'/../Fixtures/source.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($source['files']);
        foreach ($source['files'] as $file => $origin) {
            $this->assertSame($origin['sha256'], hash_file('sha256', __DIR__.'/../Fixtures/'.$file), $file);
        }
    }
}

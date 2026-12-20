<?php

namespace Vennacor\Metrics\Tests\Storage;

use PHPUnit\Framework\TestCase;
use Vennacor\Metrics\Storage\StorageFactory;

class StorageFactoryTest extends TestCase
{
    public function test_prefix_becomes_a_non_empty_hash_tag(): void
    {
        $this->assertSame('{app_metrics_}', StorageFactory::tag('app_metrics_'));
        $this->assertSame('{metrics}', StorageFactory::tag(''));
        $this->assertSame('{metrics}', StorageFactory::tag('{}'));
        $this->assertSame('{ab}', StorageFactory::tag('a}b'));
        $this->assertSame('{0}', StorageFactory::tag('0'));
    }
}

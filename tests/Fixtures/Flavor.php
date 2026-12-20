<?php

namespace Vennacor\Metrics\Tests\Fixtures;

enum Flavor: string
{
    case Foo = 'foo';
    case Broken = "caf\xE9";
}

<?php

namespace Vennacor\Metrics\Tests\Unit;

use Vennacor\Metrics\ArraySettings;
use Vennacor\Metrics\Guard;
use Vennacor\Metrics\Tests\TestCase;

class GuardTest extends TestCase
{
    private const BASE = ['namespace' => 'app', 'prefix' => 'app_metrics_'];

    private int $now = 1000;

    /** @var list<\Throwable> */
    private array $reported = [];

    private function guard(array $extra = []): Guard
    {
        return new Guard(new ArraySettings(self::BASE + $extra + [
            'clock' => fn () => $this->now,
            'report' => function (\Throwable $e) {
                $this->reported[] = $e;
            },
        ]));
    }

    private function throwing(): \Closure
    {
        return function () {
            throw new \RuntimeException('redis down');
        };
    }

    public function test_failure_reports_once_and_skips_during_cooldown(): void
    {
        $guard = $this->guard();
        $count = 0;
        $counting = function () use (&$count) {
            $count++;
        };

        $guard->run($this->throwing());
        for ($i = 0; $i < 999; $i++) {
            $guard->run($counting);
        }

        $this->assertCount(1, $this->reported);
        $this->assertSame(0, $count);
    }

    public function test_resumes_after_cooldown(): void
    {
        $guard = $this->guard();
        $count = 0;

        $guard->run($this->throwing());
        $this->now += 31;
        $guard->run(function () use (&$count) {
            $count++;
        });

        $this->assertSame(1, $count);
    }

    public function test_failure_after_cooldown_reports_again(): void
    {
        $guard = $this->guard();

        $guard->run($this->throwing());
        $this->now += 31;
        $guard->run($this->throwing());

        $this->assertCount(2, $this->reported);
    }

    public function test_throwing_exception_handler_does_not_escape_and_sets_cooldown(): void
    {
        $guard = $this->guard(['report' => fn () => throw new \LogicException('handler broke')]);
        $count = 0;

        $guard->run($this->throwing());
        $guard->run(function () use (&$count) {
            $count++;
        });

        $this->assertSame(0, $count);
    }

    public function test_never_throws(): void
    {
        $this->guard()->run($this->throwing());

        $this->assertTrue(true);
    }

    public function test_cooldown_and_reports_are_shared_between_processes_with_apcu(): void
    {
        if (! (function_exists('apcu_enabled') && apcu_enabled())) {
            $this->markTestSkipped('APCu is not enabled for the CLI.');
        }

        $count = 0;

        $this->guard()->run($this->throwing());
        $this->guard()->run($this->throwing());
        $this->guard()->run(function () use (&$count) {
            $count++;
        });

        $this->assertCount(1, $this->reported);
        $this->assertSame(0, $count);
        $this->assertFalse($this->guard()->once('key', 60) && $this->guard()->once('key', 60));
    }
}

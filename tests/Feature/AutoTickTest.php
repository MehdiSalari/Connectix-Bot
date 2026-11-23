<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AutoTick\AutoTickService;
use App\Services\Broadcast\BroadcastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AutoTickTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $property = new \ReflectionProperty(AutoTickService::class, 'registered');
        $property->setValue(null, false);
        $running = new \ReflectionProperty(AutoTickService::class, 'running');
        $running->setValue(null, false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_webhook_trigger_skips_when_response_cannot_be_flushed(): void
    {
        $ran = false;
        $registered = app(AutoTickService::class)->registerForWebhook(
            runner: static function () use (&$ran): void {
                $ran = true;
            },
            canFlush: false,
        );

        $this->assertFalse($registered);
        app()->terminate();
        $this->assertFalse($ran);
    }

    public function test_webhook_flush_callback_completes_before_background_jobs_start(): void
    {
        $events = [];
        $registered = app(AutoTickService::class)->registerForWebhook(
            finishRequest: static function () use (&$events): void {
                $events[] = 'flush';
            },
            runner: static function () use (&$events): void {
                $events[] = 'job';
            },
            canFlush: true,
        );

        $this->assertTrue($registered);
        app()->terminate();
        $this->assertSame(['flush', 'job'], $events);
    }

    public function test_panel_trigger_runs_only_during_termination(): void
    {
        $ran = false;
        $registered = app(AutoTickService::class)->registerForPanel(
            static function () use (&$ran): void {
                $ran = true;
            },
        );

        $this->assertTrue($registered);
        $this->assertFalse($ran);
        app()->terminate();
        $this->assertTrue($ran);
    }

    public function test_only_one_termination_callback_is_registered_per_request(): void
    {
        $runs = 0;
        $tick = app(AutoTickService::class);
        $this->assertTrue($tick->registerForPanel(static function () use (&$runs): void {
            $runs++;
        }));
        $this->assertFalse($tick->registerForPanel(static function () use (&$runs): void {
            $runs += 100;
        }));

        app()->terminate();
        $this->assertSame(1, $runs);
    }

    public function test_reentrant_runner_returns_before_claiming_another_tick(): void
    {
        $running = new \ReflectionProperty(AutoTickService::class, 'running');
        $running->setValue(null, true);

        app(AutoTickService::class)->run();

        $this->assertFalse(Cache::has('connectix:autotick:last-run'));
        $running->setValue(null, false);
    }

    public function test_tick_slot_enforces_a_minimum_fifteen_second_cadence(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-23 10:00:00'));
        $tick = app(AutoTickService::class);

        $this->assertTrue($tick->claimTickSlot());
        $this->assertFalse($tick->claimTickSlot());

        Carbon::setTestNow(Carbon::parse('2026-11-23 10:00:14'));
        $this->assertFalse($tick->claimTickSlot());

        Carbon::setTestNow(Carbon::parse('2026-11-23 10:00:15'));
        $this->assertTrue($tick->claimTickSlot());
    }

    public function test_one_job_failure_does_not_prevent_later_jobs(): void
    {
        $completed = [];
        $result = app(AutoTickService::class)->runJobs([
            'broken' => static function (): void {
                throw new \RuntimeException('expected fixture failure');
            },
            'healthy' => static function () use (&$completed): void {
                $completed[] = 'healthy';
            },
        ]);

        $this->assertSame(['healthy'], $completed);
        $this->assertFalse($result['ok']);
        $this->assertSame(1, $result['failed']);
        $this->assertFalse($result['jobs']['broken']['ok']);
    }

    public function test_scheduler_and_termination_use_the_same_distributed_job_lock(): void
    {
        $schedulerLock = Cache::lock('connectix:scheduled-job:bundle-sync', 60);
        $this->assertTrue($schedulerLock->get());
        $ran = false;

        AutoTickService::runShared('bundle-sync', static function () use (&$ran): void {
            $ran = true;
        });
        $this->assertFalse($ran, 'A request tick must not overlap the scheduler-owned run.');

        $schedulerLock->release();
        AutoTickService::runShared('bundle-sync', static function () use (&$ran): void {
            $ran = true;
        });
        $this->assertTrue($ran);
    }

    public function test_autotick_includes_the_durable_broadcast_lifecycle_job(): void
    {
        $broadcast = \Mockery::mock(BroadcastService::class);
        $broadcast->shouldReceive('runLifecycleTick')->once()->andReturn(['resumed' => 0, 'scheduled' => 0]);
        $this->app->instance(BroadcastService::class, $broadcast);

        app(AutoTickService::class)->run();
    }
}

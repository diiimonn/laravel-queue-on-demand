<?php

namespace Diiimonn\QueueOnDemand\Tests\Feature;

use Diiimonn\QueueOnDemand\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Workbench\App\Jobs\RecordJob;

class CommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();

        config()->set('queue-on-demand.groups', [
            'web' => ['queues' => ['high', 'default'], 'max' => 2],
            'reports' => ['queues' => ['reports'], 'max' => 1],
        ]);
    }

    public function test_dry_run_shows_the_plan_without_starting_workers(): void
    {
        Queue::connection('database')->push(new RecordJob('/dev/null'));
        Queue::connection('database')->push(new RecordJob('/dev/null'));
        Queue::connection('database')->push(new RecordJob('/dev/null'), queue: 'reports');

        $this->artisan('queue:on-demand', ['--once' => true, '--dry-run' => true])
            ->expectsOutputToContain('would start a worker for [web]')
            ->expectsOutputToContain('would start a worker for [reports]')
            ->assertSuccessful();

        $this->assertSame(3, DB::table('jobs')->whereNull('reserved_at')->count());
    }

    public function test_warns_about_queues_no_group_serves(): void
    {
        Queue::connection('database')->push(new RecordJob('/dev/null'), queue: 'forgotten');

        $this->artisan('queue:on-demand', ['--once' => true, '--dry-run' => true])
            ->expectsOutputToContain('Queue [forgotten] has jobs, but no group')
            ->assertSuccessful();
    }

    public function test_paused_queues_get_no_worker(): void
    {
        if (! method_exists(app('queue'), 'pause')) {
            $this->markTestSkipped('queue:pause needs a newer Laravel.');
        }

        Queue::connection('database')->push(new RecordJob('/dev/null'), queue: 'reports');
        app('queue')->pause('database', 'reports');

        $this->artisan('queue:on-demand', ['--once' => true, '--dry-run' => true])
            ->doesntExpectOutputToContain('would start')
            ->assertSuccessful();
    }

    public function test_sync_driver_is_rejected(): void
    {
        config()->set('queue.connections.sync', ['driver' => 'sync']);

        $this->artisan('queue:on-demand', ['--connection' => 'sync', '--once' => true])
            ->expectsOutputToContain('cannot serve')
            ->assertFailed();
    }

    public function test_warns_when_retry_after_is_too_short_for_renewal(): void
    {
        config()->set('queue.connections.database.retry_after', 20);

        $this->artisan('queue:on-demand', ['--once' => true, '--dry-run' => true])
            ->expectsOutputToContain('shorter than two renewal intervals')
            ->assertSuccessful();
    }

    public function test_status_lists_groups_and_ready_jobs(): void
    {
        Queue::connection('database')->push(new RecordJob('/dev/null'), queue: 'high');
        Queue::connection('database')->push(new RecordJob('/dev/null'));

        $this->artisan('queue:on-demand:status')
            ->expectsOutputToContain('No dispatcher is serving [database]')
            ->expectsTable(['group', 'queues', 'ready', 'workers', 'max'], [
                ['web', 'high, default', 2, '-', 2],
                ['reports', 'reports', 0, '-', 1],
            ])
            ->assertSuccessful();
    }
}

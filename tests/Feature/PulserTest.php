<?php

namespace Diiimonn\QueueOnDemand\Tests\Feature;

use Diiimonn\QueueOnDemand\Counters\ReadyCounter;
use Diiimonn\QueueOnDemand\Drivers;
use Diiimonn\QueueOnDemand\Renewal\Pulser;
use Diiimonn\QueueOnDemand\Renewal\Renewal;
use Diiimonn\QueueOnDemand\Tests\TestCase;
use Illuminate\Contracts\Queue\Job;
use Mockery;

class PulserTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = $this->workdir . '/pulses.log';
        $log = $this->log;

        config()->set('queue.connections.fake', ['driver' => 'fake']);
        config()->set('queue-on-demand.renewal.interval', 1);

        app(Drivers::class)->extend(
            'fake',
            fn (): ReadyCounter => Mockery::mock(ReadyCounter::class),
            fn (): Renewal => new class ($log) implements Renewal {
                public function __construct(private string $log)
                {
                }

                public function renew(): void
                {
                    file_put_contents($this->log, getmypid() . "\n", FILE_APPEND);
                }
            },
        );
    }

    private function job(string $queue = 'default'): Job
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('getQueue')->andReturn($queue);

        return $job;
    }

    /** @return list<string> */
    private function pulses(): array
    {
        return is_file($this->log) ? file($this->log, FILE_IGNORE_NEW_LINES) : [];
    }

    public function test_renews_from_another_process_until_stopped(): void
    {
        $pulser = app(Pulser::class);
        $pulser->start('fake', $this->job());

        $this->assertTrue($pulser->running());

        usleep(2_600_000);
        $pulser->stop();

        $pulses = $this->pulses();
        $this->assertGreaterThanOrEqual(2, count($pulses));
        $this->assertNotContains((string) getmypid(), $pulses);

        usleep(1_500_000);
        $this->assertSame($pulses, $this->pulses(), 'no pulse after stop');
    }

    public function test_excepted_queues_and_disabled_renewal_start_nothing(): void
    {
        config()->set('queue-on-demand.renewal.except_queues', ['fast']);

        $pulser = app(Pulser::class);
        $pulser->start('fake', $this->job('fast'));
        $this->assertFalse($pulser->running());

        config()->set('queue-on-demand.renewal.enabled', false);
        $pulser->start('fake', $this->job());
        $this->assertFalse($pulser->running());
    }

    public function test_drivers_without_renewal_start_nothing(): void
    {
        config()->set('queue.connections.sync', ['driver' => 'sync']);

        $pulser = app(Pulser::class);
        $pulser->start('sync', $this->job());

        $this->assertFalse($pulser->running());
    }
}

<?php

namespace Diiimonn\QueueOnDemand\Tests\Feature;

use Diiimonn\QueueOnDemand\Drivers;
use Diiimonn\QueueOnDemand\Tests\TestCase;
use Illuminate\Support\Facades\Queue;
use Workbench\App\Jobs\RecordJob;

/**
 * Needs a beanstalkd server: QOD_BEANSTALKD_HOST.
 */
class BeanstalkdDriverTest extends TestCase
{
    private string $tube;

    protected function setUp(): void
    {
        if (! getenv('QOD_BEANSTALKD_HOST')) {
            $this->markTestSkipped('QOD_BEANSTALKD_HOST is not set.');
        }

        $this->tube = 'qod-' . bin2hex(random_bytes(4));

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.connections.beanstalkd', [
            'driver' => 'beanstalkd',
            'host' => getenv('QOD_BEANSTALKD_HOST'),
            'queue' => $this->tube,
            'retry_after' => 60,
        ]);
    }

    public function test_counts_ready_jobs_only(): void
    {
        $queue = Queue::connection('beanstalkd');
        $queue->push(new RecordJob('/dev/null'));
        $queue->push(new RecordJob('/dev/null'));
        $queue->later(600, new RecordJob('/dev/null'));

        $counter = app(Drivers::class)->counter('beanstalkd');

        $this->assertSame([$this->tube => 2, 'never-used' => 0], $counter->count([$this->tube, 'never-used']));

        $job = $queue->pop();

        $this->assertSame(1, $counter->count([$this->tube])[$this->tube], 'a reserved job is not ready');

        $job->delete();
    }

    public function test_has_no_renewal(): void
    {
        $this->assertFalse(app(Drivers::class)->supportsRenewal('beanstalkd'));
    }
}

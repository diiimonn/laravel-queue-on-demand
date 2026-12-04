<?php

namespace Diiimonn\QueueOnDemand\Tests\Feature;

use Aws\Sqs\SqsClient;
use Diiimonn\QueueOnDemand\Drivers;
use Diiimonn\QueueOnDemand\Renewal\SqsRenewal;
use Diiimonn\QueueOnDemand\Tests\TestCase;
use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Support\Facades\Queue;
use Workbench\App\Jobs\RecordJob;

/**
 * Needs an SQS-compatible endpoint (ElasticMQ in CI): QOD_SQS_ENDPOINT.
 */
class SqsDriverTest extends TestCase
{
    private string $queue;

    protected function setUp(): void
    {
        if (! getenv('QOD_SQS_ENDPOINT')) {
            $this->markTestSkipped('QOD_SQS_ENDPOINT is not set.');
        }

        $this->queue = 'qod-' . bin2hex(random_bytes(4));

        parent::setUp();

        $this->client()->createQueue(['QueueName' => $this->queue]);
        $this->client()->createQueue(['QueueName' => $this->queue . '-other']);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $endpoint = rtrim((string) getenv('QOD_SQS_ENDPOINT'), '/');

        $app['config']->set('queue.connections.sqs', [
            'driver' => 'sqs',
            'key' => 'x',
            'secret' => 'x',
            'region' => 'elasticmq',
            'endpoint' => $endpoint,
            'prefix' => $endpoint . '/000000000000',
            'queue' => $this->queue,
            'retry_after' => 60,
        ]);
    }

    private function client(): SqsClient
    {
        return Queue::connection('sqs')->getSqs();
    }

    public function test_counts_visible_messages_only(): void
    {
        $queue = Queue::connection('sqs');
        $queue->push(new RecordJob('/dev/null'));
        $queue->push(new RecordJob('/dev/null'));
        $queue->later(600, new RecordJob('/dev/null'));

        $counter = app(Drivers::class)->counter('sqs');

        $this->assertSame([$this->queue => 2, $this->queue . '-other' => 0], $counter->count([$this->queue, $this->queue . '-other']));

        $queue->pop();

        $this->assertSame(1, $counter->count([$this->queue])[$this->queue], 'a message in flight is not ready');
    }

    public function test_renewal_changes_the_visibility_timeout(): void
    {
        Queue::connection('sqs')->push(new RecordJob('/dev/null'));
        $job = Queue::connection('sqs')->pop();
        $this->assertInstanceOf(SqsJob::class, $job);

        $renewal = app(Drivers::class)->renewal('sqs', $job);
        $this->assertInstanceOf(SqsRenewal::class, $renewal);

        $counter = app(Drivers::class)->counter('sqs');
        $config = config('queue.connections.sqs');
        $receipt = $job->getSqsJob()['ReceiptHandle'];

        (new SqsRenewal($config, $job->getQueue(), $receipt, 1))->renew();
        sleep(2);
        $this->assertSame(1, $counter->count([$this->queue])[$this->queue], 'a short lease lets the message go');

        $job = Queue::connection('sqs')->pop();
        app(Drivers::class)->renewal('sqs', $job)->renew();
        sleep(2);
        $this->assertSame(0, $counter->count([$this->queue])[$this->queue], 'a renewed lease keeps it');
    }
}

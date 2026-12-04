<?php

namespace Diiimonn\QueueOnDemand\Tests\Feature;

use Diiimonn\QueueOnDemand\Drivers;
use Diiimonn\QueueOnDemand\Renewal\RedisRenewal;
use Diiimonn\QueueOnDemand\Tests\TestCase;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Workbench\App\Jobs\RecordJob;

/**
 * Needs a Redis server: QOD_REDIS_HOST (and QOD_REDIS_PORT).
 */
class RedisDriverTest extends TestCase
{
    private string $client = 'phpredis';

    protected function setUp(): void
    {
        if (! getenv('QOD_REDIS_HOST')) {
            $this->markTestSkipped('QOD_REDIS_HOST is not set.');
        }

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.redis', [
            'client' => $this->client,
            'options' => ['prefix' => 'qod-test:'],
            'default' => [
                'host' => getenv('QOD_REDIS_HOST'),
                'port' => (int) (getenv('QOD_REDIS_PORT') ?: 6379),
                'database' => 3,
            ],
        ]);
        $app['config']->set('queue.default', 'redis');
        $app['config']->set('queue.connections.redis', [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => 'default',
            'retry_after' => 60,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function clients(): array
    {
        $clients = ['phpredis' => ['phpredis']];

        if (class_exists(\Predis\Client::class)) {
            $clients['predis'] = ['predis'];
        }

        return $clients;
    }

    private function useClient(string $client): void
    {
        if ($client === 'phpredis' && ! extension_loaded('redis')) {
            $this->markTestSkipped('phpredis is not installed.');
        }

        $this->client = $client;
        $this->refreshApplication();
        Redis::connection()->flushdb();
    }

    #[DataProvider('clients')]
    public function test_counts_pending_due_delayed_and_expired_reservations(string $client): void
    {
        $this->useClient($client);
        $queue = Queue::connection('redis');

        $queue->push(new RecordJob('/dev/null'));
        $queue->push(new RecordJob('/dev/null'));
        $queue->later(600, new RecordJob('/dev/null'));
        $queue->push(new RecordJob('/dev/null'), queue: 'reports');

        $counter = app(Drivers::class)->counter('redis');

        $this->assertSame(['default' => 2, 'reports' => 1, 'mail' => 0], $counter->count(['default', 'reports', 'mail']));

        // A delayed job that became due is still in the delayed set until a worker
        // migrates it: it must count, or with no worker it would wait forever.
        Redis::connection()->zadd('queues:default:delayed', time() - 1, Redis::connection()->zrange('queues:default:delayed', 0, 0)[0]);

        $this->assertSame(3, $counter->count(['default'])['default']);

        $job = $queue->pop('default');
        $this->assertSame(2, $counter->count(['default'])['default'], 'a running job is not ready');

        Redis::connection()->zadd('queues:default:reserved', time() - 1, $job->getReservedJob());
        $this->assertSame(3, $counter->count(['default'])['default'], 'an expired reservation is ready');
    }

    #[DataProvider('clients')]
    public function test_renewal_moves_the_reservation_forward_and_keeps_delete_working(string $client): void
    {
        $this->useClient($client);
        $queue = Queue::connection('redis');
        $queue->push(new RecordJob('/dev/null'));

        $job = $queue->pop('default');
        $this->assertInstanceOf(RedisJob::class, $job);

        $redis = Redis::connection();
        $redis->zadd('queues:default:reserved', time() - 1, $job->getReservedJob());

        $renewal = app(Drivers::class)->renewal('redis', $job);
        $this->assertInstanceOf(RedisRenewal::class, $renewal);

        $renewal->renew();

        $score = (int) $redis->zscore('queues:default:reserved', $job->getReservedJob());
        $this->assertEqualsWithDelta(time() + 60, $score, 2);
        $this->assertSame(0, app(Drivers::class)->counter('redis')->count(['default'])['default']);

        $job->delete();
        $renewal->renew();

        $this->assertSame(0, (int) $redis->zcard('queues:default:reserved'), 'renewal never brings a deleted job back');
    }
}

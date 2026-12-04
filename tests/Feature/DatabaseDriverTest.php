<?php

namespace Diiimonn\QueueOnDemand\Tests\Feature;

use Diiimonn\QueueOnDemand\Drivers;
use Diiimonn\QueueOnDemand\Renewal\DatabaseRenewal;
use Diiimonn\QueueOnDemand\Tests\TestCase;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Workbench\App\Jobs\RecordJob;

class DatabaseDriverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
    }

    private function insert(string $queue, ?int $reservedAt = null, ?int $availableAt = null): int
    {
        return (int) DB::table('jobs')->insertGetId([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => $reservedAt === null ? 0 : 1,
            'reserved_at' => $reservedAt,
            'available_at' => $availableAt ?? time(),
            'created_at' => time(),
        ]);
    }

    public function test_counts_pending_due_and_expired_but_not_delayed_or_running(): void
    {
        $now = time();

        $this->insert('default');
        $this->insert('default', availableAt: $now - 10);
        $this->insert('default', availableAt: $now + 600);
        $this->insert('default', reservedAt: $now - 5);
        $this->insert('default', reservedAt: $now - 61);
        $this->insert('reports', reservedAt: $now - 600);
        $this->insert('mail', availableAt: $now + 600);

        $ready = app(Drivers::class)->counter('database')->count(['default', 'mail']);

        $this->assertSame(3, $ready['default']);
        $this->assertSame(1, $ready['reports'], 'queues nobody asked for are reported too');
        $this->assertArrayNotHasKey('mail', $ready);
    }

    public function test_renewal_moves_the_reservation_forward(): void
    {
        Queue::connection('database')->push(new RecordJob('/dev/null'));

        $job = Queue::connection('database')->pop('default');
        $this->assertInstanceOf(DatabaseJob::class, $job);

        DB::table('jobs')->where('id', $job->getJobId())->update(['reserved_at' => time() - 100]);
        $this->assertSame(1, app(Drivers::class)->counter('database')->count(['default'])['default'] ?? 0);

        $renewal = app(Drivers::class)->renewal('database', $job);
        $this->assertInstanceOf(DatabaseRenewal::class, $renewal);

        $renewal->renew();

        $reservedAt = (int) DB::table('jobs')->where('id', $job->getJobId())->value('reserved_at');
        $this->assertEqualsWithDelta(time(), $reservedAt, 2);
        $this->assertSame(0, app(Drivers::class)->counter('database')->count(['default'])['default'] ?? 0);

        $job->delete();
        $renewal->renew();

        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_renewal_leaves_a_released_job_alone(): void
    {
        $id = $this->insert('default', availableAt: time() + 300);

        $renewal = new DatabaseRenewal(app('db.factory'), config('database.connections.testing'), 'testing', 'jobs', $id);
        $renewal->renew();

        $this->assertNull(DB::table('jobs')->where('id', $id)->value('reserved_at'));
    }

    public function test_renewal_uses_its_own_connection(): void
    {
        $before = DB::connection('testing')->getPdo();

        (new DatabaseRenewal(app('db.factory'), config('database.connections.testing'), 'testing', 'jobs', 1))->renew();

        $this->assertSame($before, DB::connection('testing')->getPdo());
        $this->assertSame(['testing'], array_keys(DB::getConnections()));
    }
}

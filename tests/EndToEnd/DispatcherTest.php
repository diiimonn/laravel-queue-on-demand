<?php

namespace Diiimonn\QueueOnDemand\Tests\EndToEnd;

use Diiimonn\QueueOnDemand\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Workbench\App\Jobs\RecordJob;

/**
 * Runs the real dispatcher in a subprocess (vendor/bin/testbench) against a
 * shared database: workers are forked, jobs run, workers exit.
 */
class DispatcherTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private string $record;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
        $this->record = $this->workdir . '/record.log';
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $options
     */
    private function dispatcher(array $config = [], array $options = []): Process
    {
        $config += [
            'database.default' => 'testing',
            'database.connections.testing' => $this->databaseConfig(),
            'queue.default' => 'database',
            'queue.connections.database' => config('queue.connections.database'),
            'queue.failed.driver' => 'null',
            'cache.default' => 'file',
            'cache.stores.file' => ['driver' => 'file', 'path' => $this->workdir . '/cache'],
            'queue-on-demand.interval' => 1,
            'queue-on-demand.idle_restart' => 0,
            'queue-on-demand.groups' => ['default' => ['queues' => ['default'], 'max' => 2, 'timeout' => 60]],
            'queue-on-demand.worker.stop_when_empty_for' => 0,
            'queue-on-demand.renewal.interval' => 1,
        ];

        $process = new Process(
            [PHP_BINARY, 'vendor/bin/testbench', 'queue:on-demand', '-v', ...$options],
            self::ROOT,
            ['QOD_TEST_CONFIG' => json_encode($config)],
            null,
            120,
        );

        $process->start();

        return $process;
    }

    private function retryAfter(int $seconds): void
    {
        config()->set('queue.connections.database.retry_after', $seconds);
    }

    /** @return list<array{pid: int, attempt: int, queue: string}> */
    private function records(): array
    {
        if (! is_file($this->record)) {
            return [];
        }

        return array_map(
            fn (string $line): array => json_decode($line, true),
            file($this->record, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        );
    }

    private function waitFor(callable $condition, int $seconds, Process $process): void
    {
        $deadline = microtime(true) + $seconds;

        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $process->stop(0);
                $this->fail("Timed out.\n" . $process->getOutput() . $process->getErrorOutput());
            }

            usleep(100_000);
        }
    }

    private function stop(Process $process): void
    {
        $process->signal(SIGTERM);
        $process->wait();
    }

    public function test_once_runs_all_jobs_and_leaves_no_workers(): void
    {
        foreach (range(1, 5) as $ignored) {
            Queue::connection('database')->push(new RecordJob($this->record));
        }

        $process = $this->dispatcher(options: ['--once']);
        $process->wait();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertCount(5, $this->records());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertLessThanOrEqual(2, count(array_unique(array_column($this->records(), 'pid'))));
    }

    public function test_exec_mode_runs_jobs_in_fresh_processes(): void
    {
        Queue::connection('database')->push(new RecordJob($this->record));

        $process = $this->dispatcher([
            'queue-on-demand.spawn' => 'exec',
            'queue-on-demand.artisan' => realpath(self::ROOT . '/vendor/bin/testbench'),
        ], ['--once']);
        $process->wait();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertCount(1, $this->records());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /**
     * A long job plus a short one: the second worker finishes early and keeps
     * polling, so it would take the long job the moment its reservation expires.
     */
    private function longJobWithAnIdleNeighbour(array $config): Process
    {
        $this->retryAfter(3);
        Queue::connection('database')->push(new RecordJob($this->record, sleep: 8));
        Queue::connection('database')->push(new RecordJob($this->workdir . '/short.log'));

        return $this->dispatcher($config + [
            'queue-on-demand.worker.stop_when_empty_for' => 15,
            'queue-on-demand.worker.tries' => 3,
        ]);
    }

    public function test_a_long_job_outlives_retry_after_without_running_twice(): void
    {
        $process = $this->longJobWithAnIdleNeighbour([]);
        $this->waitFor(fn (): bool => DB::table('jobs')->count() === 0, 20, $process);
        $this->stop($process);

        $this->assertSame([1], array_column($this->records(), 'attempt'), $process->getOutput());
    }

    public function test_without_renewal_the_same_job_runs_twice(): void
    {
        // The stock behaviour the package fixes: proves the test above can fail.
        $process = $this->longJobWithAnIdleNeighbour(['queue-on-demand.renewal.enabled' => false]);
        $this->waitFor(fn (): bool => count($this->records()) >= 2, 20, $process);
        $this->stop($process);

        $this->assertSame([1, 2], array_column($this->records(), 'attempt'));
        $this->assertNotSame($this->records()[0]['pid'], $this->records()[1]['pid']);
    }

    public function test_the_job_of_a_killed_worker_runs_again_after_the_lease(): void
    {
        $this->retryAfter(3);
        Queue::connection('database')->push(new RecordJob($this->record, sleep: 60));

        $process = $this->dispatcher(['queue-on-demand.worker.tries' => 2]);
        $this->waitFor(fn (): bool => count($this->records()) === 1, 15, $process);

        posix_kill($this->records()[0]['pid'], SIGKILL);

        $this->waitFor(fn (): bool => DB::table('jobs')->count() === 0, 20, $process);
        $this->stop($process);

        $this->assertSame([1, 2], array_column($this->records(), 'attempt'));
    }

    public function test_the_lock_of_a_killed_worker_does_not_block_the_retry(): void
    {
        // WithoutOverlapping without expireAfter(): the dead attempt's lock never expires.
        $this->retryAfter(3);
        Queue::connection('database')->push(new RecordJob($this->record, sleep: 60, lock: 'only-one'));

        $process = $this->dispatcher(['queue-on-demand.worker.tries' => 2]);
        $this->waitFor(fn (): bool => count($this->records()) === 1, 15, $process);

        posix_kill($this->records()[0]['pid'], SIGKILL);

        $this->waitFor(fn (): bool => DB::table('jobs')->count() === 0, 20, $process);
        $this->stop($process);

        $this->assertSame([1, 2], array_column($this->records(), 'attempt'), $process->getOutput());
    }

    public function test_without_lock_release_the_retry_bounces_off_the_dead_lock(): void
    {
        $this->retryAfter(3);
        Queue::connection('database')->push(new RecordJob($this->record, sleep: 60, lock: 'only-one'));

        $process = $this->dispatcher([
            'queue-on-demand.worker.tries' => 2,
            'queue-on-demand.release_stale_locks' => false,
        ]);
        $this->waitFor(fn (): bool => count($this->records()) === 1, 15, $process);

        posix_kill($this->records()[0]['pid'], SIGKILL);

        $this->waitFor(fn (): bool => DB::table('jobs')->count() === 0, 20, $process);
        $this->stop($process);

        $this->assertSame([1], array_column($this->records(), 'attempt'), 'the retry never ran');
    }

    public function test_queue_restart_makes_the_dispatcher_exit(): void
    {
        $process = $this->dispatcher();
        usleep(2_500_000);
        $this->assertTrue($process->isRunning(), $process->getOutput() . $process->getErrorOutput());

        $restart = new Process(
            [PHP_BINARY, 'vendor/bin/testbench', 'queue:restart'],
            self::ROOT,
            ['QOD_TEST_CONFIG' => json_encode([
                'cache.default' => 'file',
                'cache.stores.file' => ['driver' => 'file', 'path' => $this->workdir . '/cache'],
            ])],
        );
        $restart->mustRun();

        $this->waitFor(fn (): bool => ! $process->isRunning(), 10, $process);
        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('Restart signal received', $process->getOutput());
    }

    public function test_an_idle_dispatcher_restarts_itself(): void
    {
        $process = $this->dispatcher(['queue-on-demand.idle_restart' => 2]);

        $this->waitFor(fn (): bool => ! $process->isRunning(), 10, $process);
        $this->assertSame(0, $process->getExitCode());
    }

    public function test_sigterm_lets_the_running_job_finish(): void
    {
        Queue::connection('database')->push(new RecordJob($this->record, sleep: 3));

        $process = $this->dispatcher();
        $this->waitFor(fn (): bool => count($this->records()) === 1, 15, $process);

        $this->stop($process);

        $this->assertSame(0, $process->getExitCode());
        $this->assertSame(0, DB::table('jobs')->count(), 'the job finished and was deleted');
    }
}

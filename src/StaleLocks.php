<?php

namespace Diiimonn\QueueOnDemand;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A worker killed in the middle of a job never releases the job's WithoutOverlapping
 * lock. When the job is taken again after its lease, it would bounce off its own dead
 * predecessor's lock until that lock expires, which without expireAfter() is never.
 *
 * Every running job leaves a marker that is removed when the attempt ends. A job that
 * starts while its marker is still there had an attempt that never ended: its
 * WithoutOverlapping locks are released before the job's middleware runs.
 */
final class StaleLocks
{
    private const TTL = 7 * 86400;

    public function __construct(private readonly Application $app)
    {
    }

    public function starting(string $connection, Job $job): void
    {
        $key = $this->key($connection, $job);

        if ($key === null) {
            return;
        }

        try {
            $markers = $this->markers();

            if ($markers->get($key)) {
                $this->release($job);
            }

            $markers->put($key, 1, self::TTL);
        } catch (Throwable $e) {
            Log::warning('queue-on-demand: stale lock check failed', ['error' => $e->getMessage()]);
        }
    }

    public function finished(string $connection, Job $job): void
    {
        $key = $this->key($connection, $job);

        if ($key === null) {
            return;
        }

        try {
            $this->markers()->forget($key);
        } catch (Throwable) {
        }
    }

    private function release(Job $job): void
    {
        $command = $this->command($job);

        if (! is_object($command)) {
            return;
        }

        $middleware = array_merge(
            method_exists($command, 'middleware') ? (array) $command->middleware() : [],
            property_exists($command, 'middleware') ? (array) $command->middleware : [],
        );

        foreach ($middleware as $item) {
            if (! $item instanceof WithoutOverlapping) {
                continue;
            }

            // The same store and key as the middleware itself.
            $key = $item->getLockKey($command);
            $this->app['cache']->store()->lock($key)->forceRelease();

            Log::warning('queue-on-demand: released the lock of a job whose worker died', [
                'job' => $job->resolveName(),
                'lock' => $key,
            ]);
        }
    }

    private function command(Job $job): mixed
    {
        $command = $job->payload()['data']['command'] ?? null;

        if (! is_string($command)) {
            return null;
        }

        if (! str_starts_with($command, 'O:')) {
            $command = $this->app->make(Encrypter::class)->decrypt($command);
        }

        return unserialize($command);
    }

    private function key(string $connection, Job $job): ?string
    {
        if (! $this->app['config']->get('queue-on-demand.release_stale_locks', true)) {
            return null;
        }

        if ($this->app['config']->get("queue.connections.{$connection}.driver") === 'sync') {
            return null;
        }

        $id = $job->getJobId() ?: $job->uuid();

        return $id ? "queue-on-demand:running:{$connection}:{$id}" : null;
    }

    private function markers(): \Illuminate\Contracts\Cache\Repository
    {
        return $this->app['cache']->store($this->app['config']->get('queue-on-demand.cache_store'));
    }
}

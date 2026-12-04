<?php

namespace Diiimonn\QueueOnDemand;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Snapshot of a running dispatcher, for queue:on-demand:status.
 */
final class Status
{
    public function __construct(
        private readonly Application $app,
        private readonly string $connection,
    ) {
    }

    /**
     * @param  array<string, int>  $running  group => workers
     * @param  array<string, int>  $ready  queue => jobs
     */
    public function write(int $startedAt, array $running, array $ready): void
    {
        $interval = max(1, (int) $this->app['config']->get('queue-on-demand.interval', 2));

        try {
            $this->store()->put($this->key(), [
                'pid' => getmypid(),
                'started_at' => $startedAt,
                'ticked_at' => time(),
                'interval' => $interval,
                'running' => $running,
                'ready' => $ready,
            ], max(60, 5 * $interval));
        } catch (Throwable) {
            // The status is informational; the dispatcher keeps working without it.
        }
    }

    public function forget(): void
    {
        try {
            $this->store()->forget($this->key());
        } catch (Throwable) {
        }
    }

    /**
     * @return array{pid: int, started_at: int, ticked_at: int, interval: int, running: array<string, int>, ready: array<string, int>}|null
     */
    public function read(): ?array
    {
        $status = $this->store()->get($this->key());

        return is_array($status) ? $status : null;
    }

    private function store(): Repository
    {
        return $this->app['cache']->store($this->app['config']->get('queue-on-demand.cache_store'));
    }

    private function key(): string
    {
        return 'queue-on-demand:status:' . $this->connection;
    }
}

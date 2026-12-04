<?php

namespace Diiimonn\QueueOnDemand\Counters;

use Illuminate\Database\ConnectionResolverInterface;

final class DatabaseCounter implements ReadyCounter
{
    public function __construct(
        private readonly ConnectionResolverInterface $db,
        private readonly ?string $connection,
        private readonly string $table,
        private readonly int $retryAfter,
    ) {
    }

    public function count(array $queues): array
    {
        $now = time();
        $expired = $now - $this->retryAfter;

        // One grouped query over all queues: it also reveals queues with jobs that
        // no group serves.
        $rows = $this->db->connection($this->connection)
            ->table($this->table)
            ->where(function ($query) use ($now, $expired): void {
                $query->where(function ($query) use ($now): void {
                    $query->whereNull('reserved_at')->where('available_at', '<=', $now);
                })->orWhere('reserved_at', '<=', $expired);
            })
            ->selectRaw('queue, count(*) as aggregate')
            ->groupBy('queue')
            ->get();

        $ready = [];

        foreach ($rows as $row) {
            $ready[(string) $row->queue] = (int) $row->aggregate;
        }

        return $ready;
    }
}

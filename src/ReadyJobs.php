<?php

namespace Diiimonn\QueueOnDemand;

use Diiimonn\QueueOnDemand\Counters\ReadyCounter;
use Illuminate\Contracts\Foundation\Application;

/**
 * Ready jobs of the configured queues, with queue forwarding (Laravel 13+)
 * applied the way the stock queue applies it.
 */
final class ReadyJobs
{
    public function __construct(
        private readonly Application $app,
        private readonly ReadyCounter $counter,
        private readonly string $connection,
    ) {
    }

    /**
     * @param  list<string>  $queues
     * @return array{0: array<string, int>, 1: array<string, int>}  ready jobs of the given
     *                                                              queues, and of queues found but not asked for
     */
    public function count(array $queues): array
    {
        $physical = [];

        foreach ($queues as $queue) {
            $physical[$queue] = $this->physical($queue);
        }

        $counts = $this->counter->count(array_values(array_unique($physical)));
        $ready = [];

        foreach ($physical as $queue => $name) {
            $ready[$queue] = max(0, (int) ($counts[$name] ?? 0));
        }

        $others = array_filter(
            array_diff_key($counts, array_flip($physical)),
            fn (int $count): bool => $count > 0
        );

        return [$ready, $others];
    }

    private function physical(string $queue): string
    {
        if (! $this->app->bound('queue.routes')) {
            return $queue;
        }

        $routes = $this->app->make('queue.routes');

        return method_exists($routes, 'forwardedQueue')
            ? (string) $routes->forwardedQueue($queue, $this->connection)
            : $queue;
    }
}

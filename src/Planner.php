<?php

namespace Diiimonn\QueueOnDemand;

/**
 * Decides how many workers to start on this tick. Pure: no forks, no I/O.
 */
final class Planner
{
    public function __construct(
        private readonly int $maxWorkers,
        private readonly int $spawnPerTick,
    ) {
    }

    /**
     * @param  array<string, Group>  $groups
     * @param  array<string, int>  $ready  queue => ready jobs
     * @param  array<string, int>  $running  group => live workers
     * @return array<string, int>  group => workers to start
     */
    public function plan(array $groups, array $ready, array $running): array
    {
        $budget = min(
            max(0, $this->spawnPerTick),
            max(0, $this->maxWorkers - array_sum($running))
        );

        $depth = [];

        foreach ($groups as $name => $group) {
            $sum = 0;

            foreach ($group->queues as $queue) {
                $sum += max(0, $ready[$queue] ?? 0);
            }

            if ($sum > 0) {
                $depth[$name] = $sum;
            }
        }

        $plan = [];

        // First pass: one worker for every busy group that has none, so a flood in
        // one group cannot starve the others.
        foreach ($depth as $name => $sum) {
            if ($budget <= 0) {
                return $plan;
            }

            if (($running[$name] ?? 0) > 0) {
                continue;
            }

            $plan[$name] = 1;
            $budget--;
        }

        // Second pass: fill groups up to their cap. A worker drains its queues, so
        // there is no point in more workers than ready jobs.
        foreach ($depth as $name => $sum) {
            if ($budget <= 0) {
                break;
            }

            $alive = ($running[$name] ?? 0) + ($plan[$name] ?? 0);
            $spawn = min(min($groups[$name]->max, $sum) - $alive, $budget);

            if ($spawn <= 0) {
                continue;
            }

            $plan[$name] = ($plan[$name] ?? 0) + $spawn;
            $budget -= $spawn;
        }

        return $plan;
    }
}

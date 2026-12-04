<?php

namespace Diiimonn\QueueOnDemand\Counters;

interface ReadyCounter
{
    /**
     * Jobs a worker could take right now, by queue: pending, delayed jobs that are
     * due, and reservations that have expired. A counter may return queues that were
     * not asked for; the dispatcher uses them to warn about queues no group serves.
     *
     * @param  list<string>  $queues
     * @return array<string, int>
     */
    public function count(array $queues): array;
}

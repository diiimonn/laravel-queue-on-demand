<?php

return [

    /*
    | Queue connection to serve. null = queue.default.
    */
    'connection' => env('QUEUE_ON_DEMAND_CONNECTION'),

    /*
    | Seconds between counts of ready jobs. With sqs every count is an API
    | request: 10–20 seconds is a sensible value there.
    */
    'interval' => (int) env('QUEUE_ON_DEMAND_INTERVAL', 2),

    /*
    | Hard limit on concurrent workers across all groups: the main memory guard.
    */
    'max_workers' => (int) env('QUEUE_ON_DEMAND_MAX_WORKERS', 4),

    /*
    | Workers started per tick at most, so a sudden spike does not fork a burst.
    */
    'spawn_per_tick' => (int) env('QUEUE_ON_DEMAND_SPAWN_PER_TICK', 4),

    /*
    | Groups of queues served together. Inside a group the order of queues is the
    | priority, as in `queue:work --queue=high,default`. `max` caps the group's
    | workers (0 disables the group), `timeout` is passed to the worker, and
    | `options` adds any other `queue:work` options, e.g. ['--backoff' => 10].
    */
    'groups' => [
        'default' => [
            'queues' => ['default'],
            'max' => 4,
            'timeout' => 60,
        ],
    ],

    /*
    | Lifetime of each worker. A worker exits after `stop_when_empty_for`
    | seconds without work (0 = as soon as the queue is empty), or after
    | `max_jobs` jobs, `max_time` seconds or `memory` MB, whichever comes first.
    */
    'worker' => [
        'stop_when_empty_for' => 5,
        'max_jobs' => 100,
        'max_time' => 300,
        'memory' => 192,
        'tries' => 1,
    ],

    /*
    | Lease renewal. While a job runs, a tiny forked process renews its
    | reservation every `interval` seconds, so `retry_after` can be a short
    | lease instead of "longer than the longest job". Set the connection's
    | `retry_after` to 3–4 × interval. Queues listed in `except_queues` are not
    | renewed (very short, very frequent jobs).
    */
    'renewal' => [
        'enabled' => (bool) env('QUEUE_ON_DEMAND_RENEWAL', true),
        'interval' => (int) env('QUEUE_ON_DEMAND_RENEWAL_INTERVAL', 15),
        'except_queues' => [],
    ],

    /*
    | A worker killed in the middle of a job never releases the job's
    | WithoutOverlapping lock. With this on, the lock is released when the job
    | is taken again, instead of blocking it until the lock expires.
    */
    'release_stale_locks' => (bool) env('QUEUE_ON_DEMAND_RELEASE_STALE_LOCKS', true),

    /*
    | How workers are started. `fork` clones the dispatcher (fast start, shared
    | memory pages). `exec` starts a fresh `php artisan queue:work` process
    | (always fresh code, nothing inherited) at the cost of a full boot.
    */
    'spawn' => env('QUEUE_ON_DEMAND_SPAWN', 'fork'),

    /*
    | For `exec`: PHP binary and artisan script. null = the current PHP binary
    | and base_path('artisan').
    */
    'php' => null,
    'artisan' => null,

    /*
    | The idle dispatcher exits after this many seconds (0 = never) and the
    | process manager starts it again with fresh code and config.
    */
    'idle_restart' => (int) env('QUEUE_ON_DEMAND_IDLE_RESTART', 3600),

    /*
    | Cache store for the status snapshot and the running-job markers.
    | null = the default store. Prefer a store without eviction.
    */
    'cache_store' => null,

];

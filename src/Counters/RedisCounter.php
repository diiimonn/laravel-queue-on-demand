<?php

namespace Diiimonn\QueueOnDemand\Counters;

use Illuminate\Contracts\Redis\Factory as RedisFactory;

final class RedisCounter implements ReadyCounter
{
    // Delayed jobs that are due and expired reservations are moved back to the list
    // only by a worker's pop. With no worker running they would wait forever, so they
    // count as ready too.
    private const SCRIPT = <<<'LUA'
return redis.call('llen', KEYS[1])
    + redis.call('zcount', KEYS[2], '-inf', ARGV[1])
    + redis.call('zcount', KEYS[3], '-inf', ARGV[1])
LUA;

    public function __construct(
        private readonly RedisFactory $redis,
        private readonly ?string $connection,
    ) {
    }

    public function count(array $queues): array
    {
        $redis = $this->redis->connection($this->connection);
        $now = time();
        $ready = [];

        foreach ($queues as $queue) {
            $key = 'queues:' . $queue;

            $ready[$queue] = (int) $redis->eval(self::SCRIPT, 3, $key, $key . ':delayed', $key . ':reserved', $now);
        }

        return $ready;
    }
}

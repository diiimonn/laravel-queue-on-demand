<?php

namespace Diiimonn\QueueOnDemand\Renewal;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\RedisManager;

final class RedisRenewal implements Renewal
{
    // Moves the expiry of the reserved member forward, only while it is still
    // reserved: after delete or release there is nothing to renew.
    private const SCRIPT = <<<'LUA'
if redis.call('zscore', KEYS[1], ARGV[1]) then
    redis.call('zadd', KEYS[1], ARGV[2], ARGV[1])
    return 1
end
return 0
LUA;

    /**
     * @param  array<string, mixed>  $redisConfig  the whole database.redis config
     */
    public function __construct(
        private readonly Application $app,
        private readonly array $redisConfig,
        private readonly string $connection,
        private readonly string $key,
        private readonly string $member,
        private readonly int $lease,
    ) {
    }

    public function renew(): void
    {
        $config = $this->redisConfig;

        // A persistent connection would hand back the socket inherited from the worker.
        $config[$this->connection]['persistent'] = false;
        $config['options']['persistent'] = false;

        $manager = new RedisManager($this->app, $config['client'] ?? 'phpredis', $config);
        $redis = $manager->connection($this->connection);

        try {
            $redis->eval(self::SCRIPT, 1, $this->key, $this->member, time() + $this->lease);
        } finally {
            $redis->disconnect();
        }
    }
}

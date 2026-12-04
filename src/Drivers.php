<?php

namespace Diiimonn\QueueOnDemand;

use Closure;
use Diiimonn\QueueOnDemand\Counters\BeanstalkdCounter;
use Diiimonn\QueueOnDemand\Counters\DatabaseCounter;
use Diiimonn\QueueOnDemand\Counters\ReadyCounter;
use Diiimonn\QueueOnDemand\Counters\RedisCounter;
use Diiimonn\QueueOnDemand\Counters\SqsCounter;
use Diiimonn\QueueOnDemand\Renewal\DatabaseRenewal;
use Diiimonn\QueueOnDemand\Renewal\RedisRenewal;
use Diiimonn\QueueOnDemand\Renewal\Renewal;
use Diiimonn\QueueOnDemand\Renewal\SqsRenewal;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\Jobs\SqsJob;
use InvalidArgumentException;

/**
 * What the package needs from each queue driver: a ready-job counter for the
 * dispatcher and, optionally, a lease renewal for running jobs.
 */
final class Drivers
{
    /** @var array<string, Closure(array<string, mixed>, string, Application): ReadyCounter> */
    private array $counters = [];

    /** @var array<string, Closure(Job, array<string, mixed>, int, Application): ?Renewal> */
    private array $renewals = [];

    public function __construct(private readonly Application $app)
    {
        $this->registerDefaults();
    }

    /**
     * Add or replace support for a queue driver.
     *
     * @param  Closure(array<string, mixed> $config, string $connection, Application $app): ReadyCounter  $counter
     * @param  (Closure(Job $job, array<string, mixed> $config, int $lease, Application $app): ?Renewal)|null  $renewal
     */
    public function extend(string $driver, Closure $counter, ?Closure $renewal = null): void
    {
        $this->counters[$driver] = $counter;

        if ($renewal === null) {
            unset($this->renewals[$driver]);
        } else {
            $this->renewals[$driver] = $renewal;
        }
    }

    public function counter(string $connection): ReadyCounter
    {
        $config = $this->config($connection);
        $driver = (string) ($config['driver'] ?? '');

        if (! isset($this->counters[$driver])) {
            throw new InvalidArgumentException(
                "Queue connection [{$connection}] uses the [{$driver}] driver, which queue-on-demand cannot serve."
            );
        }

        return ($this->counters[$driver])($config, $connection, $this->app);
    }

    public function supportsRenewal(string $connection): bool
    {
        return isset($this->renewals[(string) ($this->config($connection)['driver'] ?? '')]);
    }

    /**
     * Seconds a renewal extends the reservation by: the connection's retry_after.
     */
    public function lease(string $connection): int
    {
        return max(1, (int) ($this->config($connection)['retry_after'] ?? 60));
    }

    public function renewal(string $connection, Job $job): ?Renewal
    {
        $config = $this->app['config']->get("queue.connections.{$connection}");

        if (! is_array($config)) {
            return null;
        }

        $renewal = $this->renewals[(string) ($config['driver'] ?? '')] ?? null;

        return $renewal === null ? null : $renewal($job, $config, $this->lease($connection), $this->app);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(string $connection): array
    {
        $config = $this->app['config']->get("queue.connections.{$connection}");

        if (! is_array($config)) {
            throw new InvalidArgumentException("Queue connection [{$connection}] is not configured.");
        }

        return $config;
    }

    private function registerDefaults(): void
    {
        $this->extend(
            'database',
            fn (array $config, string $connection, Application $app): ReadyCounter => new DatabaseCounter(
                $app['db'],
                $config['connection'] ?? null,
                $config['table'] ?? 'jobs',
                max(1, (int) ($config['retry_after'] ?? 60)),
            ),
            function (Job $job, array $config, int $lease, Application $app): ?Renewal {
                if (! $job instanceof DatabaseJob) {
                    return null;
                }

                $name = $config['connection'] ?? $app['config']->get('database.default');

                return new DatabaseRenewal(
                    $app['db.factory'],
                    (array) $app['config']->get("database.connections.{$name}"),
                    $name,
                    $config['table'] ?? 'jobs',
                    $job->getJobId(),
                );
            },
        );

        $this->extend(
            'redis',
            fn (array $config, string $connection, Application $app): ReadyCounter => new RedisCounter(
                $app['redis'],
                $config['connection'] ?? null,
            ),
            function (Job $job, array $config, int $lease, Application $app): ?Renewal {
                if (! $job instanceof RedisJob) {
                    return null;
                }

                return new RedisRenewal(
                    $app,
                    (array) $app['config']->get('database.redis'),
                    $config['connection'] ?? 'default',
                    $job->getRedisQueue()->getQueue($job->getQueue()) . ':reserved',
                    $job->getReservedJob(),
                    $lease,
                );
            },
        );

        $this->extend(
            'sqs',
            fn (array $config): ReadyCounter => new SqsCounter($config),
            function (Job $job, array $config, int $lease): ?Renewal {
                if (! $job instanceof SqsJob) {
                    return null;
                }

                return new SqsRenewal($config, (string) $job->getQueue(), $job->getSqsJob()['ReceiptHandle'], $lease);
            },
        );

        // beanstalkd can only touch a job over the connection that reserved it, which
        // a separate process cannot share safely: no renewal there.
        $this->extend('beanstalkd', fn (array $config): ReadyCounter => new BeanstalkdCounter($config));
    }
}

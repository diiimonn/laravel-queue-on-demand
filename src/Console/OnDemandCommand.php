<?php

namespace Diiimonn\QueueOnDemand\Console;

use Diiimonn\QueueOnDemand\Drivers;
use Diiimonn\QueueOnDemand\Group;
use Diiimonn\QueueOnDemand\Planner;
use Diiimonn\QueueOnDemand\ReadyJobs;
use Diiimonn\QueueOnDemand\Spawner;
use Diiimonn\QueueOnDemand\Status;
use Diiimonn\QueueOnDemand\WorkerArguments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'queue:on-demand')]
class OnDemandCommand extends Command
{
    protected $signature = 'queue:on-demand
                            {--connection= : Queue connection to serve (default: config, then queue.default)}
                            {--once : Run one tick, wait for the started workers and exit}
                            {--dry-run : Show which workers would start, start none}';

    protected $description = 'Start queue workers on demand: they run while there is work and exit when the queue is empty';

    /** @var array<int, string> pid => group */
    private array $children = [];

    private bool $quit = false;

    private bool $force = false;

    private bool $draining = false;

    /** @var array<string, true> */
    private array $reported = [];

    private int $lastCountError = 0;

    public function handle(Drivers $drivers): int
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->components->error('queue:on-demand needs the pcntl and posix extensions.');

            return self::FAILURE;
        }

        $connection = (string) ($this->option('connection')
            ?: config('queue-on-demand.connection')
            ?: config('queue.default'));

        try {
            $counter = $drivers->counter($connection);
            $groups = Group::fromConfig((array) config('queue-on-demand.groups', []));
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($groups === []) {
            $this->components->error('No enabled queue groups in config/queue-on-demand.php.');

            return self::FAILURE;
        }

        $this->checkRenewal($drivers, $connection);

        $spawner = new Spawner(
            $this->laravel,
            (string) config('queue-on-demand.spawn', 'fork'),
            config('queue-on-demand.php'),
            config('queue-on-demand.artisan'),
        );

        $planner = new Planner(
            (int) config('queue-on-demand.max_workers', 4),
            (int) config('queue-on-demand.spawn_per_tick', 4),
        );

        $jobs = new ReadyJobs($this->laravel, $counter, $connection);
        $status = new Status($this->laravel, $connection);
        $interval = max(1, (int) config('queue-on-demand.interval', 2));
        $idleRestart = (int) config('queue-on-demand.idle_restart', 0);
        $startedAt = time();
        $restart = $this->restartStamp(null);
        $supportsEmptyFor = $this->workerSupportsStopWhenEmptyFor();

        $this->listenForSignals();

        $this->components->info(sprintf(
            'Serving [%s]: %d group(s), up to %d worker(s), checking every %ds.',
            $connection,
            count($groups),
            (int) config('queue-on-demand.max_workers', 4),
            $interval,
        ));

        while (true) {
            $this->reap();

            if ($this->quit) {
                break;
            }

            if (! $this->draining && $this->restartStamp($restart) !== $restart) {
                $this->draining = true;
                $this->components->info('Restart signal received: no new workers, exiting when the running ones finish.');
            }

            if ($this->draining) {
                if ($this->children === []) {
                    break;
                }

                $this->rest($interval);

                continue;
            }

            if ($idleRestart > 0 && $this->children === [] && time() - $startedAt >= $idleRestart) {
                $this->line('Idle restart: exiting so the process manager starts fresh code.', verbosity: 'v');

                break;
            }

            $ready = $this->ready($jobs, $connection, $groups);

            foreach ($planner->plan($groups, $ready, $this->running()) as $name => $count) {
                for ($i = 0; $i < $count; $i++) {
                    $this->start($spawner, $connection, $groups[$name], $supportsEmptyFor);
                }
            }

            $status->write($startedAt, $this->running(), $ready);
            $spawner->closeConnections();

            if ($this->option('once')) {
                while ($this->children !== [] && ! $this->quit) {
                    $this->rest(1);
                }

                break;
            }

            $this->rest($interval);
        }

        $this->shutdown();
        $status->forget();
        $spawner->closeConnections();

        return self::SUCCESS;
    }

    /**
     * @param  array<string, Group>  $groups
     * @return array<string, int>
     */
    private function ready(ReadyJobs $jobs, string $connection, array $groups): array
    {
        try {
            [$ready, $others] = $jobs->count(Group::queuesOf($groups));
        } catch (Throwable $e) {
            if (time() - $this->lastCountError >= 60) {
                $this->lastCountError = time();
                $this->components->warn('Cannot count ready jobs: ' . $e->getMessage());
                Log::warning('queue:on-demand cannot count ready jobs', ['exception' => $e]);
            }

            return [];
        }

        $this->reportUncovered($others);

        foreach ($ready as $queue => $count) {
            if ($count > 0 && $this->paused($connection, $queue)) {
                $ready[$queue] = 0;
            }
        }

        return $ready;
    }

    /**
     * A paused queue is not worked: a worker started for it would find nothing and
     * exit, and the next tick would start it again.
     */
    private function paused(string $connection, string $queue): bool
    {
        $manager = $this->laravel['queue'];

        if (! method_exists($manager, 'isPaused')) {
            return false;
        }

        try {
            return (bool) $manager->isPaused($connection, $queue);
        } catch (Throwable) {
            return false;
        }
    }

    private function start(Spawner $spawner, string $connection, Group $group, bool $supportsEmptyFor): void
    {
        if ($this->option('dry-run')) {
            $this->line("  would start a worker for [{$group->name}]");

            return;
        }

        $arguments = WorkerArguments::for(
            $connection,
            $group,
            (array) config('queue-on-demand.worker', []),
            $supportsEmptyFor,
        );

        $pid = $spawner->spawn($arguments);

        if ($pid === -1) {
            $this->components->error("Cannot fork a worker for [{$group->name}].");

            return;
        }

        $this->children[$pid] = $group->name;
        $this->line("  + {$group->name} (pid {$pid})", verbosity: 'v');
    }

    /**
     * Queues with jobs that no group serves never fail: their jobs just wait.
     *
     * @param  array<string, int>  $others
     */
    private function reportUncovered(array $others): void
    {
        foreach (array_keys($others) as $queue) {
            if (isset($this->reported[$queue])) {
                continue;
            }

            $this->reported[$queue] = true;

            $message = "Queue [{$queue}] has jobs, but no group in config/queue-on-demand.php serves it.";

            $this->components->warn($message);
            Log::warning('queue:on-demand: ' . $message);
        }
    }

    private function checkRenewal(Drivers $drivers, string $connection): void
    {
        if (! config('queue-on-demand.renewal.enabled', true)) {
            return;
        }

        if (! $drivers->supportsRenewal($connection)) {
            $this->components->warn(
                "Lease renewal is not available for [{$connection}]: keep its retry_after above your longest job."
            );

            return;
        }

        $interval = max(1, (int) config('queue-on-demand.renewal.interval', 15));
        $lease = $drivers->lease($connection);

        if ($lease < 2 * $interval) {
            $this->components->warn(sprintf(
                'retry_after of [%s] (%ds) is shorter than two renewal intervals (%ds): running jobs may be released. Use about %ds.',
                $connection,
                $lease,
                2 * $interval,
                4 * $interval,
            ));
        }
    }

    /** @return array<string, int> */
    private function running(): array
    {
        return array_count_values($this->children);
    }

    private function reap(): void
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            unset($this->children[$pid]);
        }
    }

    private function rest(int $seconds): void
    {
        for ($i = 0; $i < $seconds && ! $this->quit; $i++) {
            sleep(1);
            $this->reap();
        }
    }

    private function shutdown(): void
    {
        if ($this->children === []) {
            return;
        }

        // On a normal stop the process manager has already signalled the whole group;
        // repeat it for a dispatcher stopped on its own. Workers finish the current job.
        foreach (array_keys($this->children) as $pid) {
            posix_kill($pid, SIGTERM);
        }

        $this->components->info(sprintf('Waiting for %d worker(s) to finish their jobs.', count($this->children)));

        while ($this->children !== []) {
            if ($this->force) {
                foreach (array_keys($this->children) as $pid) {
                    posix_kill($pid, SIGKILL);
                }
            }

            sleep(1);
            $this->reap();
        }
    }

    private function listenForSignals(): void
    {
        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, function (): void {
                // A second signal stops the workers without waiting.
                $this->force = $this->quit;
                $this->quit = true;
            });
        }
    }

    /**
     * The timestamp `queue:restart` writes, read as the stock worker reads it. A
     * cache failure is not a restart signal: the last known value is kept.
     */
    private function restartStamp(mixed $known): mixed
    {
        try {
            return $this->laravel['cache']->get('illuminate:queue:restart');
        } catch (Throwable) {
            return $known;
        }
    }

    private function workerSupportsStopWhenEmptyFor(): bool
    {
        try {
            return $this->getApplication()?->find('queue:work')->getDefinition()->hasOption('stop-when-empty-for') ?? false;
        } catch (Throwable) {
            return false;
        }
    }
}

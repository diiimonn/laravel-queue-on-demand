<?php

namespace Diiimonn\QueueOnDemand\Console;

use Diiimonn\QueueOnDemand\Drivers;
use Diiimonn\QueueOnDemand\Group;
use Diiimonn\QueueOnDemand\ReadyJobs;
use Diiimonn\QueueOnDemand\Status;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'queue:on-demand:status')]
class StatusCommand extends Command
{
    protected $signature = 'queue:on-demand:status
                            {--connection= : Queue connection (default: config, then queue.default)}';

    protected $description = 'Show queue groups, ready jobs and running on-demand workers';

    public function handle(Drivers $drivers): int
    {
        $connection = (string) ($this->option('connection')
            ?: config('queue-on-demand.connection')
            ?: config('queue.default'));

        try {
            $groups = Group::fromConfig((array) config('queue-on-demand.groups', []));
            $counter = $drivers->counter($connection);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $status = (new Status($this->laravel, $connection))->read();

        if ($status === null || time() - $status['ticked_at'] > 3 * $status['interval'] + 5) {
            $this->components->warn("No dispatcher is serving [{$connection}].");
            $status = null;
        } else {
            $this->components->info(sprintf(
                'Dispatcher pid %d serves [%s], up %s, last check %ds ago.',
                $status['pid'],
                $connection,
                $this->duration(time() - $status['started_at']),
                time() - $status['ticked_at'],
            ));
        }

        try {
            [$ready] = (new ReadyJobs($this->laravel, $counter, $connection))->count(Group::queuesOf($groups));
        } catch (Throwable $e) {
            $this->components->error('Cannot count ready jobs: ' . $e->getMessage());

            return self::FAILURE;
        }

        $rows = [];

        foreach ($groups as $group) {
            $rows[] = [
                $group->name,
                implode(', ', $group->queues),
                array_sum(array_map(fn (string $queue): int => (int) ($ready[$queue] ?? 0), $group->queues)),
                $status === null ? '-' : (int) ($status['running'][$group->name] ?? 0),
                $group->max,
            ];
        }

        $this->table(['group', 'queues', 'ready', 'workers', 'max'], $rows);

        $this->line(sprintf(
            '  Workers: %s of %d.',
            $status === null ? '-' : (string) array_sum($status['running']),
            (int) config('queue-on-demand.max_workers', 4),
        ));

        return self::SUCCESS;
    }

    private function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => $seconds . 's',
            $seconds < 7200 => intdiv($seconds, 60) . 'm',
            default => intdiv($seconds, 3600) . 'h ' . intdiv($seconds % 3600, 60) . 'm',
        };
    }
}

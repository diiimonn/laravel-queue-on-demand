<?php

namespace Diiimonn\QueueOnDemand;

/**
 * Arguments of the stock `queue:work` command started for a group.
 */
final class WorkerArguments
{
    /**
     * @param  array<string, mixed>  $worker  the `worker` config section
     * @return array<string, scalar>  in Artisan::call() form
     */
    public static function for(string $connection, Group $group, array $worker, bool $supportsStopWhenEmptyFor = true): array
    {
        $arguments = [
            'connection' => $connection,
            '--name' => $group->name,
            '--queue' => implode(',', $group->queues),
        ];

        $emptyFor = (int) ($worker['stop_when_empty_for'] ?? 0);

        if ($emptyFor > 0 && $supportsStopWhenEmptyFor) {
            $arguments['--stop-when-empty-for'] = $emptyFor;
            $arguments['--sleep'] = 1;
        } else {
            $arguments['--stop-when-empty'] = true;
        }

        $arguments += [
            '--max-jobs' => (int) ($worker['max_jobs'] ?? 0),
            '--max-time' => (int) ($worker['max_time'] ?? 0),
            '--memory' => (int) ($worker['memory'] ?? 128),
            '--tries' => (int) ($worker['tries'] ?? 1),
            '--timeout' => $group->timeout,
        ];

        foreach ($group->options as $option => $value) {
            $option = '--' . ltrim((string) $option, '-');

            if ($value === false || $value === null) {
                unset($arguments[$option]);

                continue;
            }

            $arguments[$option] = $value;
        }

        return $arguments;
    }

    /**
     * @param  array<string, scalar>  $arguments
     * @return list<string>  command line after `artisan`
     */
    public static function toArgv(array $arguments): array
    {
        $argv = ['queue:work'];

        foreach ($arguments as $name => $value) {
            if (! str_starts_with($name, '--')) {
                $argv[] = (string) $value;

                continue;
            }

            $argv[] = $value === true ? $name : $name . '=' . $value;
        }

        return $argv;
    }
}

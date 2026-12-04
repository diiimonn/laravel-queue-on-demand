<?php

namespace Diiimonn\QueueOnDemand\Renewal;

use Diiimonn\QueueOnDemand\Drivers;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\Job;
use Throwable;

/**
 * Renews the lease of the job a worker is running, from a forked process. A
 * worker runs one job at a time, so one pulser per worker is enough.
 *
 * The pulser exits as soon as the worker is gone and always dies by SIGKILL, so
 * PHP never runs destructors that would close sockets it shares with the worker.
 */
final class Pulser
{
    private ?int $pid = null;

    public function __construct(
        private readonly Drivers $drivers,
        private readonly Repository $config,
    ) {
    }

    public function start(string $connection, Job $job): void
    {
        $this->stop();

        if (! $this->config->get('queue-on-demand.renewal.enabled', true)) {
            return;
        }

        if (in_array($job->getQueue(), (array) $this->config->get('queue-on-demand.renewal.except_queues', []), true)) {
            return;
        }

        if (! function_exists('pcntl_fork') || ! function_exists('posix_getppid')) {
            return;
        }

        try {
            $renewal = $this->drivers->renewal($connection, $job);
        } catch (Throwable) {
            return;
        }

        if ($renewal === null) {
            return;
        }

        $interval = max(1, (int) $this->config->get('queue-on-demand.renewal.interval', 15));
        $worker = getmypid();
        $pid = pcntl_fork();

        if ($pid === -1) {
            return;
        }

        if ($pid === 0) {
            $this->run($renewal, $worker, $interval);
        }

        $this->pid = $pid;
    }

    public function stop(): void
    {
        if ($this->pid === null) {
            return;
        }

        $pid = $this->pid;
        $this->pid = null;

        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
    }

    public function running(): bool
    {
        return $this->pid !== null;
    }

    private function run(Renewal $renewal, int $worker, int $interval): never
    {
        // On a graceful stop the whole process group gets SIGTERM, and the worker
        // finishes its job: the lease must keep being renewed until it is done.
        foreach ([SIGTERM, SIGINT, SIGQUIT, SIGHUP, SIGALRM, SIGUSR2, SIGCONT] as $signal) {
            pcntl_signal($signal, SIG_IGN);
        }

        while (true) {
            for ($i = 0; $i < $interval; $i++) {
                sleep(1);

                if (posix_getppid() !== $worker) {
                    $this->die();
                }
            }

            try {
                $renewal->renew();
            } catch (Throwable) {
                // Skip this pulse; the next one opens a new connection.
            }
        }
    }

    private function die(): never
    {
        posix_kill(getmypid(), SIGKILL);

        exit(0);
    }
}

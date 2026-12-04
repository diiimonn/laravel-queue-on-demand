<?php

namespace Diiimonn\QueueOnDemand;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Console\Output\ConsoleOutput;
use Throwable;

/**
 * Starts one stock `queue:work` process.
 */
final class Spawner
{
    public function __construct(
        private readonly Application $app,
        private readonly string $mode = 'fork',
        private readonly ?string $php = null,
        private readonly ?string $artisan = null,
    ) {
    }

    /**
     * @param  array<string, scalar>  $arguments  queue:work arguments in Artisan::call() form
     * @return int  child pid, or -1 when the fork failed
     */
    public function spawn(array $arguments): int
    {
        // No open connection may cross the fork: a socket shared by two processes
        // mixes their replies, and closing it in one kills it for the other.
        $this->closeConnections();

        $pid = pcntl_fork();

        if ($pid !== 0) {
            return $pid;
        }

        if ($this->mode === 'exec') {
            $this->exec($arguments);
        }

        $this->run($arguments);
    }

    public function closeConnections(): void
    {
        if ($this->app->resolved('db')) {
            foreach (array_keys($this->app['db']->getConnections()) as $name) {
                $this->app['db']->purge($name);
            }
        }

        if ($this->app->resolved('redis')) {
            foreach (array_keys($this->app['redis']->connections() ?? []) as $name) {
                $this->app['redis']->purge($name);
            }
        }
    }

    /**
     * @param  array<string, scalar>  $arguments
     */
    private function exec(array $arguments): never
    {
        $php = $this->php ?: PHP_BINARY;
        $artisan = $this->artisan ?: $this->app->basePath('artisan');

        pcntl_exec($php, [$artisan, ...WorkerArguments::toArgv($arguments)]);

        fwrite(STDERR, "queue-on-demand: cannot exec {$php} {$artisan}\n");
        posix_kill(getmypid(), SIGKILL);

        exit(1);
    }

    /**
     * @param  array<string, scalar>  $arguments
     */
    private function run(array $arguments): never
    {
        // The dispatcher's handlers would only set its own stop flag in this copy.
        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }

        try {
            $code = $this->app->make(Kernel::class)->call('queue:work', $arguments, new ConsoleOutput());
        } catch (Throwable $e) {
            fwrite(STDERR, 'queue-on-demand: worker failed: ' . $e->getMessage() . "\n");
            $code = 1;
        }

        exit($code);
    }
}

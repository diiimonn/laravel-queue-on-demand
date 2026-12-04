<?php

namespace Diiimonn\QueueOnDemand;

use Diiimonn\QueueOnDemand\Console\OnDemandCommand;
use Diiimonn\QueueOnDemand\Console\StatusCommand;
use Diiimonn\QueueOnDemand\Renewal\Pulser;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;

class QueueOnDemandServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/queue-on-demand.php', 'queue-on-demand');

        $this->app->singleton(Drivers::class);
        $this->app->singleton(Pulser::class);
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__ . '/../config/queue-on-demand.php' => config_path('queue-on-demand.php'),
        ], 'queue-on-demand-config');

        $this->commands([OnDemandCommand::class, StatusCommand::class]);

        $events = $this->app['events'];

        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->app->make(Pulser::class)->start($event->connectionName, $event->job);
        });

        $stop = function (): void {
            if ($this->app->resolved(Pulser::class)) {
                $this->app->make(Pulser::class)->stop();
            }
        };

        $events->listen(JobProcessed::class, $stop);
        $events->listen(JobExceptionOccurred::class, $stop);
    }
}

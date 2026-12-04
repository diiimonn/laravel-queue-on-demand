<?php

namespace Diiimonn\QueueOnDemand\Counters;

use Illuminate\Queue\Connectors\BeanstalkdConnector;
use Pheanstalk\Values\TubeName;
use Throwable;

final class BeanstalkdCounter implements ReadyCounter
{
    /**
     * @param  array<string, mixed>  $config  the queue connection config
     */
    public function __construct(private readonly array $config)
    {
    }

    public function count(array $queues): array
    {
        $queue = (new BeanstalkdConnector())->connect($this->config);
        $ready = [];

        foreach ($queues as $name) {
            try {
                $stats = $queue->getPheanstalk()->statsTube(new TubeName($queue->getQueue($name)));
                $ready[$name] = (int) $stats->currentJobsReady;
            } catch (Throwable) {
                // A tube that never had a job does not exist yet.
                $ready[$name] = 0;
            }
        }

        return $ready;
    }
}

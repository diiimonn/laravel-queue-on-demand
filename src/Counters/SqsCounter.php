<?php

namespace Diiimonn\QueueOnDemand\Counters;

use Illuminate\Queue\Connectors\SqsConnector;

final class SqsCounter implements ReadyCounter
{
    /**
     * @param  array<string, mixed>  $config  the queue connection config
     */
    public function __construct(private readonly array $config)
    {
    }

    public function count(array $queues): array
    {
        // A fresh client per count: the dispatcher keeps no sockets between ticks,
        // so a forked worker never shares one with it.
        $queue = (new SqsConnector())->connect($this->config);
        $ready = [];

        foreach ($queues as $name) {
            $response = $queue->getSqs()->getQueueAttributes([
                'QueueUrl' => $queue->getQueue($name),
                'AttributeNames' => ['ApproximateNumberOfMessages'],
            ]);

            $ready[$name] = (int) ($response['Attributes']['ApproximateNumberOfMessages'] ?? 0);
        }

        return $ready;
    }
}

<?php

namespace Diiimonn\QueueOnDemand\Renewal;

use Illuminate\Queue\Connectors\SqsConnector;

final class SqsRenewal implements Renewal
{
    /**
     * @param  array<string, mixed>  $config  the queue connection config
     */
    public function __construct(
        private readonly array $config,
        private readonly string $queueUrl,
        private readonly string $receiptHandle,
        private readonly int $lease,
    ) {
    }

    public function renew(): void
    {
        (new SqsConnector())->connect($this->config)->getSqs()->changeMessageVisibility([
            'QueueUrl' => $this->queueUrl,
            'ReceiptHandle' => $this->receiptHandle,
            'VisibilityTimeout' => $this->lease,
        ]);
    }
}

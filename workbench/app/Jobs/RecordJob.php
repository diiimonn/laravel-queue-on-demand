<?php

namespace Workbench\App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Appends one line per attempt to a file, then sleeps.
 */
class RecordJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public string $file,
        public int $sleep = 0,
        public int $sleepOnRetry = 0,
        public ?string $lock = null,
    ) {
    }

    public function middleware(): array
    {
        return $this->lock === null ? [] : [new WithoutOverlapping($this->lock)];
    }

    public function handle(): void
    {
        file_put_contents($this->file, json_encode([
            'pid' => getmypid(),
            'attempt' => $this->attempts(),
            'queue' => $this->job?->getQueue(),
        ]) . "\n", FILE_APPEND | LOCK_EX);

        sleep($this->attempts() > 1 ? $this->sleepOnRetry : $this->sleep);
    }
}

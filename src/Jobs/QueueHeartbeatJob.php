<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Malsa\TaskOrchestrator\Support\WorkerQueue;

final class QueueHeartbeatJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    // Limit duplicate probes while still recovering from a lost job.
    public int $uniqueFor = 120;

    public function uniqueId(): string
    {
        return (new WorkerQueue($this->queue, $this->connection))->heartbeatKey();
    }

    public function handle(): void
    {
        (new WorkerQueue($this->queue, $this->connection))->recordHeartbeat();
    }
}

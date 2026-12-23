<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\QueueOccupancy;
use Malsa\TaskOrchestrator\Support\WorkerQueue;

final class QueueHeartbeatJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Lifetime of the unique lock, evaluated when the probe is dispatched. While a known job occupies
     * the worker, a waiting probe is expected, so the lock lasts until that job's deadline. Otherwise
     * a lost probe is replaced after one heartbeat window. For database queues the dispatcher also
     * checks the jobs table, so there is never more than one probe per queue.
     */
    public function uniqueFor(): int
    {
        $queue = new WorkerQueue($this->queue, $this->connection);
        $now = CarbonImmutable::now();
        $busyUntil = max(
            TaskRunRecord::latestRunningDeadline($queue->name, $queue->connection, $now)?->getTimestamp() ?? 0,
            (app(QueueOccupancy::class)->current($queue, $now)['until'] ?? null)?->getTimestamp() ?? 0,
        );

        return max(
            (int) config('task-orchestrator.health.queue_worker.heartbeat_max_age_seconds', 300),
            $busyUntil - $now->getTimestamp(),
        );
    }

    public function uniqueId(): string
    {
        return (new WorkerQueue($this->queue, $this->connection))->heartbeatKey();
    }

    public function handle(): void
    {
        (new WorkerQueue($this->queue, $this->connection))->recordHeartbeat();
    }
}

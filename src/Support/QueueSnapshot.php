<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Carbon\CarbonImmutable;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;

/**
 * Everything known about one queue at a point in time. Collected with a fixed number of queries
 * for all queues by the SystemHealthInspector.
 */
final readonly class QueueSnapshot
{
    /**
     * @param  list<TaskRunRecord>  $runs  Running and queued task runs of this queue.
     * @param  array{job_queue: string, since: CarbonImmutable, until: CarbonImmutable}|null  $occupancy
     * @param  QueueBacklog|null  $backlog  Null when the queue driver cannot be inspected.
     */
    public function __construct(
        public WorkerQueue $queue,
        public bool $monitored,
        public ?CarbonImmutable $heartbeatAt,
        public array $runs,
        public ?array $occupancy,
        public ?QueueBacklog $backlog,
    ) {}

    public function heartbeatAge(CarbonImmutable $now): ?int
    {
        return $this->heartbeatAt === null ? null : $now->getTimestamp() - $this->heartbeatAt->getTimestamp();
    }

    /**
     * @return list<TaskRunRecord> Oldest first.
     */
    public function runningTasks(): array
    {
        $running = array_filter($this->runs, fn (TaskRunRecord $run): bool => $run->status === TaskRunStatus::Running->value);
        usort($running, fn (TaskRunRecord $a, TaskRunRecord $b): int => $a->started_at?->getTimestamp() <=> $b->started_at?->getTimestamp());

        return $running;
    }

    /**
     * @return list<TaskRunRecord>
     */
    public function queuedTasks(): array
    {
        return array_values(array_filter($this->runs, fn (TaskRunRecord $run): bool => $run->status === TaskRunStatus::Queued->value));
    }

    public function overdueTask(CarbonImmutable $now): ?TaskRunRecord
    {
        foreach ($this->runningTasks() as $run) {
            if ($run->timeout_at !== null && $run->timeout_at->getTimestamp() <= $now->getTimestamp()) {
                return $run;
            }
        }

        return null;
    }

    /**
     * The longest running task that is still within its deadline.
     */
    public function occupyingTask(CarbonImmutable $now): ?TaskRunRecord
    {
        foreach ($this->runningTasks() as $run) {
            if ($run->timeout_at !== null && $run->timeout_at->getTimestamp() > $now->getTimestamp()) {
                return $run;
            }
        }

        return null;
    }

    /**
     * Waiting business jobs. Falls back to queued task runs when the queue driver cannot be inspected.
     */
    public function waitingJobs(): int
    {
        return $this->backlog?->pendingJobs ?? count($this->queuedTasks());
    }

    public function oldestWaitingAge(CarbonImmutable $now): ?int
    {
        if ($this->backlog !== null) {
            return $this->backlog->oldestPendingAgeSeconds;
        }

        $created = array_map(fn (TaskRunRecord $run): int => (int) $run->created_at?->getTimestamp(), $this->queuedTasks());

        return $created === [] ? null : max(0, $now->getTimestamp() - min($created));
    }
}

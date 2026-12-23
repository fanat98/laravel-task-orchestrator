<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Carbon\CarbonImmutable;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;

/**
 * Classifies one queue. Order of the rules:
 *  1. stuck   - a running task exceeded its deadline (critical when the heartbeat is stale as well)
 *  2. busy    - a task occupies the worker within its deadline, so waiting jobs are expected
 *  3. fresh heartbeat: healthy, busy, or backlog when jobs wait longer than the stuck threshold
 *  4. busy    - a worker serving this queue reported a long job (also from another queue)
 *  5. unmonitored queues have no probe and are rated by their backlog only (warning at most)
 *  6. down    - stale or missing heartbeat (critical when jobs are waiting)
 */
final class QueueHealthEvaluator
{
    public const HEALTHY = 'healthy';

    public const BUSY = 'busy';

    public const BACKLOG = 'backlog';

    public const STUCK = 'stuck';

    public const DOWN = 'down';

    public const WARNING = 'warning';

    public const CRITICAL = 'critical';

    private const UNVERIFIED = 'No orchestrator task uses this queue, so its worker cannot be verified.';

    /**
     * @return array<string, mixed>
     */
    public function evaluate(QueueSnapshot $snapshot, CarbonImmutable $now): array
    {
        $maxAge = (int) config('task-orchestrator.health.queue_worker.heartbeat_max_age_seconds', 300);
        $threshold = (int) config('task-orchestrator.health.queue_stuck_threshold_seconds', 300);
        $heartbeatAge = $snapshot->heartbeatAge($now);
        $fresh = $heartbeatAge !== null && $heartbeatAge <= $maxAge;
        $marker = $this->markerOccupation($snapshot, $now);
        // A fresh heartbeat outranks cache markers: a marker may be left behind by a crashed worker.
        $occupation = $this->taskOccupation($snapshot, $now, $fresh) ?? ($fresh ? null : $marker);
        [$state, $severity, $reason] = $this->classify($snapshot, $now, $fresh, $occupation, $threshold);
        $workerStatus = $fresh || $occupation !== null ? 'running' : self::DOWN;
        $backlog = $snapshot->backlog;

        return [
            'key' => $snapshot->queue->heartbeatKey(),
            'queue' => $snapshot->queue->name,
            'connection' => $snapshot->queue->connection,
            'connection_name' => $snapshot->queue->connectionName(),
            'label' => $snapshot->queue->label(),
            'monitored' => $snapshot->monitored,
            'state' => $state,
            'severity' => $severity,
            'reason' => $reason,
            'worker_status' => $snapshot->monitored ? $workerStatus : null,
            'last_heartbeat_at' => $snapshot->heartbeatAt?->toIso8601String(),
            'heartbeat_age_seconds' => $heartbeatAge,
            'heartbeat_max_age_seconds' => $maxAge,
            'stuck_threshold_seconds' => $threshold,
            'pending_jobs' => $backlog?->pendingJobs,
            'oldest_pending_job_age_seconds' => $backlog?->oldestPendingAgeSeconds,
            'delayed_jobs' => $backlog?->delayedJobs,
            'reserved_jobs' => $backlog?->reservedJobs,
            'heartbeat_jobs' => $backlog?->heartbeatJobs,
            'running_tasks' => count($snapshot->runningTasks()),
            'queued_tasks' => count($snapshot->queuedTasks()),
            'current_task' => $this->taskSummary($snapshot->runningTasks()[0] ?? null, $now),
            'busy_until' => $occupation[1] ?? null,
        ];
    }

    /**
     * @param  array{0: string, 1: string}|null  $occupation
     * @return array{0: string, 1: string, 2: string} State, severity and reason.
     */
    private function classify(QueueSnapshot $snapshot, CarbonImmutable $now, bool $fresh, ?array $occupation, int $threshold): array
    {
        $overdue = $snapshot->overdueTask($now);

        return match (true) {
            $overdue !== null => $this->stuck($overdue, $now, $fresh),
            $occupation !== null => [self::BUSY, self::HEALTHY, $this->withWaiting($occupation[0], $snapshot, $now)],
            $fresh => $this->responsive($snapshot, $now, $threshold),
            ! $snapshot->monitored => $this->unverified($snapshot, $now, $threshold),
            default => $this->down($snapshot, $now),
        };
    }

    /**
     * A task within its deadline explains a stale heartbeat and waiting jobs on its queue.
     *
     * @return array{0: string, 1: string}|null Reason and ISO 8601 deadline.
     */
    private function taskOccupation(QueueSnapshot $snapshot, CarbonImmutable $now, bool $fresh): ?array
    {
        $task = $snapshot->occupyingTask($now);
        if ($task === null) {
            return null;
        }

        $prefix = $fresh ? 'Worker is processing' : 'Worker is processing a long-running task:';

        return [sprintf('%s %s (%s).', $prefix, $this->taskLabel($task), $this->runtime($task, $now)), $task->timeout_at->toIso8601String()];
    }

    /**
     * A worker serving this queue reported a long job, possibly from another queue (mixed worker).
     *
     * @return array{0: string, 1: string}|null Reason and ISO 8601 end of the allowed runtime.
     */
    private function markerOccupation(QueueSnapshot $snapshot, CarbonImmutable $now): ?array
    {
        $marker = $snapshot->occupancy;
        if ($marker === null) {
            return null;
        }

        $remaining = self::duration($marker['until']->getTimestamp() - $now->getTimestamp());
        $reason = $marker['job_queue'] === $snapshot->queue->name
            ? sprintf('Worker is processing a long-running job (allowed for another %s).', $remaining)
            : sprintf('Worker is shared with queue [%s] and busy with a long-running job there (allowed for another %s).', $marker['job_queue'], $remaining);

        return [$reason, $marker['until']->toIso8601String()];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function stuck(TaskRunRecord $task, CarbonImmutable $now, bool $fresh): array
    {
        $reason = sprintf('Task %s exceeded its timeout (%s).', $this->taskLabel($task), $this->runtime($task, $now));

        return $fresh
            ? [self::STUCK, self::WARNING, $reason.' Stale run recovery will mark it as failed.']
            : [self::STUCK, self::CRITICAL, $reason.' The worker appears to be hung or crashed.'];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function unverified(QueueSnapshot $snapshot, CarbonImmutable $now, int $threshold): array
    {
        $waiting = $snapshot->waitingJobs();
        $age = $snapshot->oldestWaitingAge($now);

        return match (true) {
            $age !== null && $age >= $threshold => [self::BACKLOG, self::WARNING, $this->waitingSummary($waiting, $age).'. '.self::UNVERIFIED],
            $waiting > 0 => [self::BUSY, self::HEALTHY, $this->waitingSummary($waiting, $age).'. '.self::UNVERIFIED],
            default => [self::HEALTHY, self::HEALTHY, 'No jobs are waiting. '.self::UNVERIFIED],
        };
    }

    /**
     * A fresh heartbeat proves that the worker picks up probes, but not that it keeps up with the backlog.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function responsive(QueueSnapshot $snapshot, CarbonImmutable $now, int $threshold): array
    {
        $waiting = $snapshot->waitingJobs();
        $age = $snapshot->oldestWaitingAge($now);

        return match (true) {
            $age !== null && $age >= $threshold => [self::BACKLOG, self::WARNING, sprintf(
                '%s, although the worker answers heartbeat probes. The worker is not keeping up or jobs are blocked.',
                $this->waitingSummary($waiting, $age)
            )],
            $waiting > 0 => [self::BUSY, self::HEALTHY, sprintf('Worker is processing jobs: %s.', $this->waitingSummary($waiting, $age))],
            default => [self::HEALTHY, self::HEALTHY, 'Worker is idle and answers heartbeat probes.'],
        };
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function down(QueueSnapshot $snapshot, CarbonImmutable $now): array
    {
        $age = $snapshot->heartbeatAge($now);
        $heartbeat = $age === null
            ? 'No worker heartbeat has been recorded'
            : sprintf('Worker heartbeat is stale (last seen %s ago)', self::duration($age));
        $waiting = $snapshot->waitingJobs();

        return $waiting > 0
            ? [self::DOWN, self::CRITICAL, sprintf(
                '%s while %s. No worker appears to process this queue.',
                $heartbeat,
                lcfirst($this->waitingSummary($waiting, $snapshot->oldestWaitingAge($now)))
            )]
            : [self::DOWN, self::WARNING, $heartbeat.'. No jobs are waiting.'];
    }

    private function withWaiting(string $reason, QueueSnapshot $snapshot, CarbonImmutable $now): string
    {
        $waiting = $snapshot->waitingJobs();

        return $waiting > 0
            ? sprintf('%s %s.', $reason, $this->waitingSummary($waiting, $snapshot->oldestWaitingAge($now)))
            : $reason;
    }

    private function waitingSummary(int $count, ?int $oldestAge): string
    {
        $jobs = $count === 1 ? '1 job' : sprintf('%d jobs', $count);
        if ($oldestAge === null) {
            return sprintf('%s %s waiting', $jobs, $count === 1 ? 'is' : 'are');
        }

        return $count === 1
            ? sprintf('1 job has been waiting for %s', self::duration($oldestAge))
            : sprintf('%s are waiting, the oldest for %s', $jobs, self::duration($oldestAge));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function taskSummary(?TaskRunRecord $run, CarbonImmutable $now): ?array
    {
        if ($run === null) {
            return null;
        }

        $timeoutAt = $run->timeout_at;

        return [
            'id' => $run->id,
            'task_name' => $run->task_name,
            'label' => $this->taskLabel($run),
            'started_at' => $run->started_at?->toIso8601String(),
            'runtime_seconds' => $this->runtimeSeconds($run, $now),
            'timeout_seconds' => $this->timeoutSeconds($run),
            'timeout_at' => $timeoutAt?->toIso8601String(),
            'remaining_seconds' => $timeoutAt === null ? null : max(0, $timeoutAt->getTimestamp() - $now->getTimestamp()),
            'overdue' => $timeoutAt !== null && $timeoutAt->getTimestamp() <= $now->getTimestamp(),
        ];
    }

    private function taskLabel(TaskRunRecord $run): string
    {
        return (string) ($run->task_label ?: $run->task_name);
    }

    private function runtime(TaskRunRecord $run, CarbonImmutable $now): string
    {
        $timeout = $this->timeoutSeconds($run);
        $runtime = self::duration((int) $this->runtimeSeconds($run, $now));

        return $timeout === null ? $runtime : sprintf('%s of %s', $runtime, self::duration($timeout));
    }

    private function runtimeSeconds(TaskRunRecord $run, CarbonImmutable $now): ?int
    {
        return $run->started_at === null ? null : max(0, $now->getTimestamp() - $run->started_at->getTimestamp());
    }

    private function timeoutSeconds(TaskRunRecord $run): ?int
    {
        if ($run->timeout_seconds !== null) {
            return (int) $run->timeout_seconds;
        }

        return $run->started_at === null || $run->timeout_at === null
            ? null
            : $run->timeout_at->getTimestamp() - $run->started_at->getTimestamp();
    }

    public static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return match (true) {
            $seconds < 60 => $seconds.'s',
            $seconds < 3600 => intdiv($seconds, 60).'m',
            default => sprintf('%dh %dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
        };
    }
}

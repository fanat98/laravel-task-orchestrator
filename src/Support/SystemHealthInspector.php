<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Throwable;

final class SystemHealthInspector
{
    private const STATUS = 'status';

    private const QUEUE = 'queue';

    private const LAST_HEARTBEAT_AT = 'last_heartbeat_at';

    private const PENDING_JOBS = 'pending_jobs';

    private const OLDEST_AGE = 'oldest_pending_job_age_seconds';

    public function __construct(
        private readonly HealthStateCalculator $stateCalculator,
        private readonly QueueHealthEvaluator $queueEvaluator,
        private readonly QueueBacklogInspector $backlogInspector,
        private readonly QueueOccupancy $occupancy,
        private readonly TaskOrchestratorManager $tasks,
    ) {}

    /**
     * The keys status, queue, scheduler, queue_worker, pending_jobs, oldest_pending_job_age_seconds and
     * message keep their v1.9 meaning. The per-queue details are available under "queues".
     *
     * @return array<string, mixed>
     */
    public function inspect(): array
    {
        // Cache timestamps have second precision. Compare at that precision, including the boundary.
        $now = CarbonImmutable::now()->startOfSecond();
        $lastHeartbeatAt = $this->getSchedulerHeartbeat();
        $schedulerStatus = $this->stateCalculator->schedulerStatus(
            $lastHeartbeatAt,
            $now,
            (int) config('task-orchestrator.health.scheduler_heartbeat_max_age_seconds', 180)
        );

        $queues = array_map(
            fn (QueueSnapshot $snapshot): array => $this->queueEvaluator->evaluate($snapshot, $now),
            $this->snapshots($now)
        );
        $totals = $this->totals($queues);

        return [
            self::STATUS => $this->stateCalculator->overallFromQueues($schedulerStatus, $queues),
            self::QUEUE => [self::STATUS => $this->stateCalculator->queueStatusFromQueues($queues)] + $totals,
            'scheduler' => [
                self::STATUS => $schedulerStatus,
                self::LAST_HEARTBEAT_AT => $lastHeartbeatAt?->toIso8601String(),
            ],
            'queue_worker' => $this->workerSummary($queues),
            'queues' => $queues,
            // Keep top-level metrics for backward compatibility in the dashboard payload.
            ...$totals,
            'message' => $this->stateCalculator->messageFromQueues($schedulerStatus, $queues),
        ];
    }

    /**
     * Uses one grouped query per queue table, one task run query and two cache reads for all queues.
     *
     * @return list<QueueSnapshot>
     */
    private function snapshots(CarbonImmutable $now): array
    {
        $monitored = WorkerQueue::forTasks($this->tasks->all());
        $monitoredKeys = array_flip(array_map(fn (WorkerQueue $queue): string => $queue->heartbeatKey(), $monitored));
        $entries = $this->backlogInspector->inspect($monitored);
        $queues = array_column(array_values($entries), 0);
        $heartbeats = Cache::many(array_keys($entries));
        $occupancy = $this->occupancy->many($queues, $now);
        $runs = $this->activeRunsByQueue();

        $snapshots = [];
        foreach ($entries as $key => [$queue, $backlog]) {
            $isMonitored = isset($monitoredKeys[$key]);
            $snapshots[] = new QueueSnapshot(
                queue: $queue,
                monitored: $isMonitored,
                heartbeatAt: $isMonitored ? QueueWorkerHealth::parseHeartbeat($heartbeats[$key] ?? null) : null,
                runs: $runs[$key] ?? [],
                occupancy: $occupancy[$key] ?? null,
                backlog: $backlog,
            );
        }

        return $snapshots;
    }

    /**
     * @return array<string, list<TaskRunRecord>>
     */
    private function activeRunsByQueue(): array
    {
        $byQueue = [];
        $runs = TaskRunRecord::query()
            ->whereIn(self::STATUS, [TaskRunStatus::Running->value, TaskRunStatus::Queued->value])
            ->whereNotNull(self::QUEUE)
            ->get();

        foreach ($runs as $run) {
            $byQueue[(new WorkerQueue($run->queue, $run->queue_connection))->heartbeatKey()][] = $run;
        }

        return $byQueue;
    }

    /**
     * @param  list<array<string, mixed>>  $queues
     * @return array{pending_jobs: int|null, oldest_pending_job_age_seconds: int|null}
     */
    private function totals(array $queues): array
    {
        $measured = array_filter($queues, fn (array $queue): bool => $queue[self::PENDING_JOBS] !== null);
        $ages = array_filter(array_column($measured, self::OLDEST_AGE), is_int(...));

        return [
            self::PENDING_JOBS => $measured === [] ? null : array_sum(array_column($measured, self::PENDING_JOBS)),
            self::OLDEST_AGE => $ages === [] ? null : max($ages),
        ];
    }

    /**
     * The v1.9 worker summary of the queues used by registered tasks.
     *
     * @param  list<array<string, mixed>>  $queues
     * @return array{status: string, last_heartbeat_at: string|null, queues: list<array<string, mixed>>}
     */
    private function workerSummary(array $queues): array
    {
        $workers = [];
        foreach ($queues as $queue) {
            if ($queue['monitored']) {
                $workers[] = [
                    self::QUEUE => $queue[self::QUEUE],
                    'connection' => $queue['connection'],
                    self::STATUS => $queue['worker_status'],
                    self::LAST_HEARTBEAT_AT => $queue[self::LAST_HEARTBEAT_AT],
                    'age_seconds' => $queue['heartbeat_age_seconds'],
                    'max_age_seconds' => $queue['heartbeat_max_age_seconds'],
                ];
            }
        }

        $oldest = collect($workers)->sortByDesc(fn (array $worker): int => $worker['age_seconds'] ?? PHP_INT_MAX)->first();

        return [
            self::STATUS => in_array(QueueHealthEvaluator::DOWN, array_column($workers, self::STATUS), true)
                ? QueueHealthEvaluator::DOWN
                : 'running',
            self::LAST_HEARTBEAT_AT => $oldest[self::LAST_HEARTBEAT_AT] ?? null,
            'queues' => $workers,
        ];
    }

    private function getSchedulerHeartbeat(): ?CarbonImmutable
    {
        $heartbeatValue = Cache::get((string) config(
            'task-orchestrator.health.scheduler_heartbeat_cache_key',
            'task-orchestrator:scheduler-heartbeat'
        ));

        if (! is_string($heartbeatValue) || trim($heartbeatValue) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($heartbeatValue);
        } catch (Throwable) {
            return null;
        }
    }
}

<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;

final readonly class QueueWorkerHealth
{
    public function __construct(
        private HealthStateCalculator $calculator,
        private QueueOccupancy $occupancy,
    ) {}

    /**
     * @return array{queue: string, connection: string|null, status: string, last_heartbeat_at: string|null,
     *     age_seconds: int|null, max_age_seconds: int}
     */
    public function inspect(WorkerQueue $queue): array
    {
        $maxAge = (int) config('task-orchestrator.health.queue_worker.heartbeat_max_age_seconds', 300);
        $heartbeat = self::parseHeartbeat(Cache::get($queue->heartbeatKey()));

        // Cache timestamps have second precision. Compare at that precision, including the boundary.
        $now = CarbonImmutable::now()->startOfSecond();
        $status = $this->calculator->queueWorkerStatus($heartbeat, $now, $maxAge);
        if ($status === 'down' && $this->isOccupied($queue, $now)) {
            $status = 'running';
        }

        return [
            'queue' => $queue->name,
            'connection' => $queue->connection,
            'status' => $status,
            'last_heartbeat_at' => $heartbeat?->toIso8601String(),
            'age_seconds' => $heartbeat === null ? null : $now->timestamp - $heartbeat->timestamp,
            'max_age_seconds' => $maxAge,
        ];
    }

    public static function parseHeartbeat(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && CarbonImmutable::hasFormat($value, DATE_ATOM)
            ? CarbonImmutable::parse($value)
            : null;
    }

    /**
     * A busy worker cannot process probes. It counts as running while a task on this queue is within
     * its deadline or while a worker serving this queue runs a long job, also from another queue.
     */
    private function isOccupied(WorkerQueue $queue, CarbonImmutable $now): bool
    {
        return TaskRunRecord::hasRunningTask($queue->name, $queue->connection, $now)
            || $this->occupancy->current($queue, $now) !== null;
    }
}

<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Carbon\CarbonImmutable;

final class HealthStateCalculator
{
    private const SEVERITY = 'severity';

    public function queueStatus(int $pendingJobs, ?int $oldestPendingJobAgeSeconds, int $stuckThresholdSeconds): string
    {
        if ($pendingJobs <= 0) {
            return 'healthy';
        }

        if ($oldestPendingJobAgeSeconds !== null && $oldestPendingJobAgeSeconds >= $stuckThresholdSeconds) {
            return 'stuck';
        }

        return 'busy';
    }

    public function schedulerStatus(?CarbonImmutable $lastHeartbeatAt, CarbonImmutable $now, int $maxAgeSeconds): string
    {
        if ($lastHeartbeatAt === null) {
            return 'down';
        }

        return $lastHeartbeatAt->greaterThanOrEqualTo($now->subSeconds($maxAgeSeconds))
            ? 'running'
            : 'down';
    }

    public function queueWorkerStatus(?CarbonImmutable $lastHeartbeatAt, CarbonImmutable $now, int $maxAgeSeconds): string
    {
        if ($lastHeartbeatAt === null) {
            return 'down';
        }

        return $lastHeartbeatAt->greaterThanOrEqualTo($now->subSeconds($maxAgeSeconds))
            ? 'running'
            : 'down';
    }

    public function overallStatus(
        string $queueStatus,
        string $schedulerStatus,
        string $queueWorkerStatus,
        int $pendingJobs,
    ): string {
        if ($schedulerStatus === 'down' || $queueStatus === 'stuck') {
            return 'critical';
        }

        if ($queueWorkerStatus === 'down' && $pendingJobs > 0) {
            return 'critical';
        }

        if ($queueStatus === 'busy' || $queueWorkerStatus === 'down') {
            return 'warning';
        }

        return 'healthy';
    }

    public function message(
        string $queueStatus,
        string $schedulerStatus,
        string $queueWorkerStatus,
        int $pendingJobs,
    ): string {
        if ($schedulerStatus === 'down') {
            return 'Scheduler heartbeat is stale or missing.';
        }

        if ($queueWorkerStatus === 'down' && $pendingJobs > 0) {
            return 'Queue worker heartbeat is stale or missing while pending jobs exist.';
        }

        if ($queueWorkerStatus === 'down') {
            return 'Queue worker heartbeat is stale or missing.';
        }

        if ($queueStatus === 'stuck') {
            return 'Queue has pending jobs that are older than the configured stuck threshold.';
        }

        if ($queueStatus === 'busy') {
            return 'Queue has pending jobs and is currently processing backlog.';
        }

        return 'Queue and scheduler look healthy.';
    }

    /**
     * Overall status derived from the per-queue evaluations: the worst severity wins.
     *
     * @param  list<array{state: string, severity: string}>  $queues
     */
    public function overallFromQueues(string $schedulerStatus, array $queues): string
    {
        $severities = array_column($queues, self::SEVERITY);

        return match (true) {
            $schedulerStatus === QueueHealthEvaluator::DOWN,
            in_array(QueueHealthEvaluator::CRITICAL, $severities, true) => QueueHealthEvaluator::CRITICAL,
            in_array(QueueHealthEvaluator::WARNING, $severities, true) => QueueHealthEvaluator::WARNING,
            default => QueueHealthEvaluator::HEALTHY,
        };
    }

    /**
     * Backward compatible queue status: stuck when a queue is critical, busy when work is waiting
     * or in progress, otherwise healthy.
     *
     * @param  list<array{state: string, severity: string}>  $queues
     */
    public function queueStatusFromQueues(array $queues): string
    {
        $active = [QueueHealthEvaluator::BUSY, QueueHealthEvaluator::BACKLOG, QueueHealthEvaluator::STUCK];

        return match (true) {
            in_array(QueueHealthEvaluator::CRITICAL, array_column($queues, self::SEVERITY), true) => QueueHealthEvaluator::STUCK,
            array_intersect($active, array_column($queues, 'state')) !== [] => QueueHealthEvaluator::BUSY,
            default => QueueHealthEvaluator::HEALTHY,
        };
    }

    /**
     * Names the most severe queue, so the headline never contradicts the overall status.
     *
     * @param  list<array{label: string, state: string, severity: string, reason: string}>  $queues
     */
    public function messageFromQueues(string $schedulerStatus, array $queues): string
    {
        if ($schedulerStatus === QueueHealthEvaluator::DOWN) {
            return 'Scheduler heartbeat is stale or missing.';
        }

        $notable = array_values(array_filter($queues, fn (array $queue): bool => $this->rank($queue) > 0));
        if ($notable === []) {
            return 'Queue and scheduler look healthy.';
        }

        usort($notable, fn (array $a, array $b): int => $this->rank($b) <=> $this->rank($a));
        $others = count($notable) - 1;

        return sprintf('Queue %s: %s', $notable[0]['label'], $notable[0]['reason'])
            .($others > 0 ? sprintf(' (+%d more)', $others) : '');
    }

    /**
     * @param  array{state: string, severity: string}  $queue
     */
    private function rank(array $queue): int
    {
        return match (true) {
            $queue[self::SEVERITY] === QueueHealthEvaluator::CRITICAL => 3,
            $queue[self::SEVERITY] === QueueHealthEvaluator::WARNING => 2,
            $queue['state'] !== QueueHealthEvaluator::HEALTHY => 1,
            default => 0,
        };
    }
}

<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Cache markers written by queue workers while they run a job that may exceed the heartbeat window.
 * A marker covers every queue the worker serves, so a long job on one queue explains a stale
 * heartbeat on the other queues of a mixed worker (for example --queue=imports,default).
 */
final readonly class QueueOccupancy
{
    private const KEY = 'task_orchestrator.queue_worker_occupied';

    private const JOB_ID = 'job_id';

    private const JOB_QUEUE = 'job_queue';

    private const SINCE = 'since';

    private const UNTIL = 'until';

    public function occupy(WorkerQueue $queue, string $jobId, string $jobQueue, CarbonImmutable $until): void
    {
        $now = CarbonImmutable::now();
        Cache::put($queue->cacheKey(self::KEY), json_encode([
            self::JOB_ID => $jobId,
            self::JOB_QUEUE => $jobQueue,
            self::SINCE => $now->getTimestamp(),
            self::UNTIL => $until->getTimestamp(),
        ]), $until);
    }

    public function release(WorkerQueue $queue, string $jobId): void
    {
        $key = $queue->cacheKey(self::KEY);
        // Another worker may have marked the queue in the meantime; only remove our own marker.
        if (($this->decode(Cache::get($key))[self::JOB_ID] ?? null) === $jobId) {
            Cache::forget($key);
        }
    }

    /**
     * @return array{job_queue: string, since: CarbonImmutable, until: CarbonImmutable}|null
     */
    public function current(WorkerQueue $queue, CarbonImmutable $now): ?array
    {
        return $this->fromValue(Cache::get($queue->cacheKey(self::KEY)), $now);
    }

    /**
     * Reads the markers of several queues with a single cache call.
     *
     * @param  list<WorkerQueue>  $queues
     * @return array<string, array{job_queue: string, since: CarbonImmutable, until: CarbonImmutable}|null>
     */
    public function many(array $queues, CarbonImmutable $now): array
    {
        if ($queues === []) {
            return [];
        }

        $keys = array_map(fn (WorkerQueue $queue): string => $queue->cacheKey(self::KEY), $queues);
        $values = Cache::many($keys);
        $markers = [];
        foreach ($queues as $index => $queue) {
            $markers[$queue->heartbeatKey()] = $this->fromValue($values[$keys[$index]] ?? null, $now);
        }

        return $markers;
    }

    /**
     * @return array{job_queue: string, since: CarbonImmutable, until: CarbonImmutable}|null
     */
    private function fromValue(mixed $value, CarbonImmutable $now): ?array
    {
        $marker = $this->decode($value);
        $since = $marker[self::SINCE] ?? null;
        $until = $marker[self::UNTIL] ?? null;
        if (! is_int($since) || ! is_int($until) || $until <= $now->getTimestamp()) {
            return null;
        }

        return [
            self::JOB_QUEUE => (string) ($marker[self::JOB_QUEUE] ?? ''),
            self::SINCE => $now->setTimestamp($since),
            self::UNTIL => $now->setTimestamp($until),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}

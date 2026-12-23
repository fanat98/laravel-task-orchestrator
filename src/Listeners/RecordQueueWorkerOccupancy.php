<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Malsa\TaskOrchestrator\Support\QueueOccupancy;
use Malsa\TaskOrchestrator\Support\WorkerQueue;

/**
 * Runs inside queue worker processes and is registered as a singleton, because it remembers the
 * queues of the current worker between events. Only jobs with an explicit timeout above the
 * heartbeat window are recorded, so short jobs cause no cache writes.
 *
 * The handlers never return a value: a Looping listener that returns false pauses the worker.
 */
final class RecordQueueWorkerOccupancy
{
    /** @var array<string, string> Queue list of this worker per connection, e.g. "imports,default". */
    private array $servedQueues = [];

    /** @var array<string, list<WorkerQueue>> Queues marked for jobs that are still running. */
    private array $marked = [];

    public function __construct(private readonly QueueOccupancy $occupancy) {}

    public function looping(Looping $event): void
    {
        $this->servedQueues[(string) $event->connectionName] = (string) $event->queue;
    }

    public function processing(JobProcessing $event): void
    {
        $timeout = (int) $event->job->timeout();
        if ($timeout <= (int) config('task-orchestrator.health.queue_worker.heartbeat_max_age_seconds', 300)) {
            return;
        }

        rescue(function () use ($event, $timeout): void {
            $jobId = $this->jobId($event->job);
            $until = CarbonImmutable::now()->addSeconds($timeout);
            $queues = $this->queuesOf((string) $event->connectionName, $event->job);
            foreach ($queues as $queue) {
                $this->occupancy->occupy($queue, $jobId, (string) $event->job->getQueue(), $until);
            }
            $this->marked[$jobId] = $queues;
        });
    }

    public function finished(JobProcessed|JobExceptionOccurred|JobFailed $event): void
    {
        $jobId = $this->jobId($event->job);
        $queues = $this->marked[$jobId] ?? [];
        unset($this->marked[$jobId]);

        rescue(function () use ($queues, $jobId): void {
            foreach ($queues as $queue) {
                $this->occupancy->release($queue, $jobId);
            }
        });
    }

    /**
     * @return list<WorkerQueue>
     */
    private function queuesOf(string $connection, Job $job): array
    {
        // Without a Looping event (queue:work --once) only the queue of the job itself is known.
        $names = array_filter(array_map(
            trim(...),
            explode(',', $this->servedQueues[$connection] ?? (string) $job->getQueue())
        ));

        return array_values(array_map(fn (string $name): WorkerQueue => new WorkerQueue($name, $connection), $names));
    }

    private function jobId(Job $job): string
    {
        return (string) ($job->uuid() ?? $job->getJobId());
    }
}

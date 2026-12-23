<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Concerns;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Malsa\TaskOrchestrator\Actions\StartTaskAction;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Jobs\ExecuteTaskRunJob;
use Malsa\TaskOrchestrator\Listeners\RecordQueueWorkerOccupancy;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\SystemHealthInspector;
use Malsa\TaskOrchestrator\Support\WorkerQueue;

/**
 * Drives a real Laravel database queue and database cache: the scheduler, short worker runs and
 * workers that keep a job reserved to simulate long-running tasks.
 */
trait InteractsWithDatabaseQueue
{
    /** The job most recently reserved by startWorkerOn(). */
    protected ?Job $reservedJob = null;

    protected function useDatabaseQueue(): void
    {
        $this->loadLaravelMigrations();
        config()->set([
            'queue.default' => 'database',
            'cache.default' => 'database',
            'queue.failed.driver' => 'null',
            // Reservations of crashed workers become available again after ten minutes.
            'queue.connections.database.retry_after' => 600,
        ]);
    }

    protected function tickAt(int $hour, int $minute, int $second = 5): void
    {
        $this->travelTo(now()->setTime($hour, $minute, $second));
        $this->artisan('schedule:run')->assertSuccessful();
    }

    /**
     * Processes the next job of the given queues, like a worker with --once.
     */
    protected function work(string $queues, string $connection = 'database'): void
    {
        $this->artisan('queue:work', [
            'connection' => $connection,
            '--queue' => $queues,
            '--once' => true,
            '--sleep' => 0,
            '--tries' => 1,
        ])->assertSuccessful();
    }

    /**
     * A worker reserves the next job of the queue and keeps running it.
     */
    protected function startWorkerOn(string $queue, ?string $servedQueues = null, string $connection = 'database'): Job
    {
        event(new Looping($connection, $servedQueues ?? $queue));
        $job = app('queue')->connection($connection)->pop($queue);
        $this->assertNotNull($job, sprintf('No job is available on queue [%s].', $queue));
        event(new JobProcessing($connection, $job));

        return $this->reservedJob = $job;
    }

    /**
     * Starts a task and lets a worker take it, recording what ExecuteTaskRunJob and
     * ExecuteTaskRunAction record when a task starts.
     */
    protected function startTask(string $task, ?string $servedQueues = null): TaskRunRecord
    {
        $run = app(StartTaskAction::class)->execute($task)['record'];
        $job = $this->startWorkerOn((string) $run->queue, $servedQueues);
        $this->assertSame(ExecuteTaskRunJob::class, $job->resolveName());

        (new WorkerQueue($run->queue, $run->queue_connection))->recordHeartbeat();
        $run->update([
            'status' => TaskRunStatus::Running->value,
            'started_at' => now(),
            'timeout_at' => now()->addSeconds($run->timeout_seconds),
        ]);

        return $run;
    }

    /**
     * A new worker process does not know what the crashed one was doing.
     */
    protected function restartWorker(): void
    {
        app()->forgetInstance(RecordQueueWorkerOccupancy::class);
    }

    protected function probes(string $queue): int
    {
        // Match the displayName only: Laravel may copy the probe's unique lock key into the hidden
        // context of other jobs that are dispatched later by the same process.
        return DB::table('jobs')
            ->where('queue', $queue)
            ->where('payload', 'like', '%"displayName":"Malsa__TaskOrchestrator__Jobs__QueueHeartbeatJob"%')
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    protected function queueHealth(string $queue, ?string $connection = null): array
    {
        $key = (new WorkerQueue($queue, $connection))->heartbeatKey();
        $entry = collect(app(SystemHealthInspector::class)->inspect()['queues'])->firstWhere('key', $key);
        $this->assertNotNull($entry, sprintf('Queue [%s] is not reported.', $queue));

        return $entry;
    }
}

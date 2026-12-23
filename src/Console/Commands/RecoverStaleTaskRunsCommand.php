<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Console\Commands;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\QueueOccupancy;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Support\WorkerQueue;

final class RecoverStaleTaskRunsCommand extends Command
{
    protected $signature = 'task-orchestrator:recover-stale-runs {--minutes= : Override timeout for all tasks}';

    protected $description = 'Marks stale queued or running task runs as failed';

    public function __construct(
        private readonly TaskOrchestratorManager $tasks,
        private readonly QueueOccupancy $occupancy,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $globalOverrideMinutes = $this->option('minutes');
        $defaultMinutes = (int) config('task-orchestrator.stale_run_default_minutes', 10);
        $now = now();

        $runs = TaskRunRecord::query()
            ->whereIn('status', [
                TaskRunStatus::Queued->value,
                TaskRunStatus::Running->value,
            ])
            ->get();

        $recovered = 0;

        foreach ($runs as $run) {
            $timeoutSeconds = $this->resolveTimeoutSeconds($run, $globalOverrideMinutes, $defaultMinutes);
            $deadline = $this->resolveDeadline($run, $timeoutSeconds, $globalOverrideMinutes !== null);

            $isStale = $deadline !== null && $deadline->lessThanOrEqualTo($now);

            if (! $isStale || ($globalOverrideMinutes === null && $this->waitingForWorker($run, $now))) {
                continue;
            }

            $minutes = max((int) ceil($timeoutSeconds / 60), 1);

            $updated = TaskRunRecord::query()->whereKey($run->id)->where('status', $run->status)->update([
                'status' => TaskRunStatus::Failed->value,
                'failure_message' => sprintf(
                    'Run was automatically marked as failed because it remained in status [%s] for more than %d minutes.',
                    $run->status,
                    $minutes
                ),
                'finished_at' => now(),
            ]);

            if (! $updated) {
                continue;
            }

            $this->warn(sprintf(
                'Recovered stale run [%s] for task [%s] using timeout [%d minutes].',
                $run->id,
                $run->task_name,
                $minutes
            ));

            $recovered++;
        }

        if ($recovered === 0) {
            $this->info('No stale runs found.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Recovered %d stale run(s).', $recovered));

        return self::SUCCESS;
    }

    private function waitingForWorker(TaskRunRecord $run, DateTimeInterface $now): bool
    {
        if ($run->status !== TaskRunStatus::Queued->value || $run->queue === null) {
            return false;
        }

        $queue = new WorkerQueue($run->queue, $run->queue_connection);

        // The worker may also be busy with a long job from another queue it serves (mixed worker).
        return TaskRunRecord::hasRunningTask($run->queue, $run->queue_connection, $now)
            || $this->occupancy->current($queue, CarbonImmutable::instance($now)) !== null;
    }

    private function resolveTimeoutSeconds(TaskRunRecord $run, mixed $globalOverrideMinutes, int $defaultMinutes): int
    {
        if ($globalOverrideMinutes !== null) {
            return max((int) $globalOverrideMinutes * 60, 60);
        }

        if ($run->timeout_seconds !== null) {
            return max((int) $run->timeout_seconds, 60);
        }

        $task = $this->tasks->find($run->task_name);

        return max((int) (($task?->timeoutMinutes ?? $defaultMinutes) * 60), 60);
    }

    private function resolveDeadline(TaskRunRecord $run, int $timeoutSeconds, bool $hasGlobalOverride): ?Carbon
    {
        if (! $hasGlobalOverride && $run->timeout_at !== null) {
            return $run->timeout_at;
        }

        $anchor = $run->started_at ?? $run->created_at;

        if ($anchor === null) {
            return null;
        }

        return $anchor->copy()->addSeconds($timeoutSeconds);
    }
}

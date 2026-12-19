<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Malsa\TaskOrchestrator\Actions\StartTaskChainAction;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\QueueWorkerHealth;
use Malsa\TaskOrchestrator\Support\TaskDependencyResolver;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Support\WorkerQueue;
use Throwable;

final class RunScheduledTaskCommand extends Command
{
    protected $signature = 'task-orchestrator:run-scheduled-task {task}';

    protected $description = 'Starts a scheduled task through the Task Orchestrator';

    public function __construct(
        private readonly StartTaskChainAction $startTaskChain,
        private readonly TaskOrchestratorManager $tasks,
        private readonly TaskDependencyResolver $dependencies,
        private readonly QueueWorkerHealth $workerHealth,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $taskName = (string) $this->argument('task');

        try {
            if (! $this->canDispatchChain($taskName)) {
                return self::SUCCESS;
            }

            $this->startTaskChain->execute($taskName, 'scheduled');
        } catch (Throwable $exception) {
            $this->recordSchedulingFailure($taskName, $exception->getMessage());

            report($exception);

            $this->error(sprintf(
                'Scheduled task [%s] failed to start: %s',
                $taskName,
                $exception->getMessage()
            ));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Scheduled task [%s] was dispatched through the orchestrator.',
            $taskName
        ));

        return self::SUCCESS;
    }

    private function canDispatchChain(string $taskName): bool
    {
        $chain = $this->dependencies->resolveWithDependencies($taskName);
        foreach (WorkerQueue::forTasks($chain) as $queue) {
            $health = $this->workerHealth->inspect($queue);
            if ($health['status'] === 'running') {
                continue;
            }

            $age = $health['age_seconds'];
            $max = $health['max_age_seconds'];
            $reason = $age === null
                ? sprintf('Queue worker heartbeat is missing or invalid (max %d s).', $max)
                : sprintf('Queue worker heartbeat is stale (age %d s, max %d s).', $age, $max);
            $warning = sprintf('Scheduled task [%s] failed to start on queue [%s]: %s', $taskName, $queue->name, $reason);
            Log::warning($warning, [
                'task' => $taskName,
                'queue' => $queue->name,
                'connection' => $queue->connection ?? config('queue.default'),
                'heartbeat_age_seconds' => $age,
                'heartbeat_max_age_seconds' => $max,
            ]);
            $this->recordSchedulingFailure($taskName, $reason);
            $this->warn($warning);

            return false;
        }

        return true;
    }

    private function recordSchedulingFailure(string $taskName, string $reason): void
    {
        $definition = $this->tasks->find($taskName);

        if ($definition === null) {
            report(new \RuntimeException(sprintf(
                'Scheduled task [%s] failed to start but is no longer registered. Reason: %s',
                $taskName,
                $reason
            )));

            return;
        }

        $queue = WorkerQueue::forTask($definition);
        TaskRunRecord::query()->create([
            'id' => (string) Str::uuid(),
            'task_name' => $definition->name,
            'task_label' => $definition->label,
            'queue' => $queue->name,
            'queue_connection' => $queue->connection,
            'command' => $definition->command,
            'command_arguments' => $definition->arguments,
            'status' => TaskRunStatus::Failed->value,
            'trigger_type' => 'scheduled',
            'failure_message' => sprintf(
                'Scheduled task was not started. Reason: %s',
                $reason
            ),
            'started_at' => null,
            'finished_at' => now(),
        ]);
    }
}

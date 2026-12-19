<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Integration\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Malsa\TaskOrchestrator\Actions\StartTaskAction;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Jobs\ExecuteTaskRunJob;
use Malsa\TaskOrchestrator\Jobs\QueueHeartbeatJob;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\SystemHealthInspector;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Tests\TestCase;

/**
 * Integration tests for RunScheduledTaskCommand.
 *
 * Validates: Requirement 12.3
 */
class RunScheduledTaskCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'task-orchestrator:run-scheduled-task';

    private const TASK = 'scheduled-task';

    private const IMPORTS = 'imports';

    private const LONG_IMPORT = 'long-import';

    private const NEXT_IMPORT = 'next-import';

    private const DEFAULT_KEY = 'task_orchestrator.queue_worker_heartbeat.default';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->freezeTime();
        app(TaskOrchestratorManager::class)->register(
            TaskDefinition::make(self::TASK)->command('app:scheduled-task')
        );
    }

    public function test_scheduler_and_dashboard_include_the_fallback_boundary(): void
    {
        config()->set('task-orchestrator.health.queue_worker', []);
        Cache::put(self::DEFAULT_KEY, now()->subSeconds(300)->toIso8601String());

        $this->artisan(self::COMMAND, ['task' => self::TASK])->assertSuccessful();

        Queue::assertPushed(ExecuteTaskRunJob::class, 1);
        $run = TaskRunRecord::query()->sole();
        $this->assertSame('scheduled', $run->trigger_type);
        $this->assertSame('default', $run->queue);
        $this->assertSame('running', $this->workerStatus());
        $this->travel(1)->second();
        $this->assertSame('down', $this->workerStatus());
    }

    public function test_stale_heartbeat_is_logged_and_recorded_with_the_configured_limit(): void
    {
        Log::spy();
        config()->set('task-orchestrator.health.queue_worker.heartbeat_max_age_seconds', 60);
        Cache::put(self::DEFAULT_KEY, now()->subSeconds(61)->toIso8601String());

        $this->artisan(self::COMMAND, ['task' => self::TASK])->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame('down', $this->workerStatus());
        $run = TaskRunRecord::query()->sole();
        $this->assertSame(TaskRunStatus::Failed->value, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(
            'Scheduled task was not started. Reason: Queue worker heartbeat is stale (age 61 s, max 60 s).',
            $run->failure_message
        );
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains($message, self::TASK)
                && $context['task'] === self::TASK
                && $context['queue'] === 'default'
                && $context['heartbeat_age_seconds'] === 61
                && $context['heartbeat_max_age_seconds'] === 60
        );
    }

    public function test_another_queue_and_the_legacy_heartbeat_do_not_mask_a_missing_worker(): void
    {
        Log::spy();
        (new QueueHeartbeatJob)->onQueue(self::IMPORTS)->handle();

        $this->artisan(self::COMMAND, ['task' => self::TASK])->assertSuccessful();

        Queue::assertNothingPushed();
        $run = TaskRunRecord::query()->sole();
        $this->assertSame(TaskRunStatus::Failed->value, $run->status);
        $this->assertStringContainsString('missing or invalid (max 300 s)', $run->failure_message);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'missing')
                && $context['heartbeat_age_seconds'] === null
        );
    }

    public function test_a_running_import_keeps_only_its_queue_healthy_until_its_deadline(): void
    {
        $tasks = app(TaskOrchestratorManager::class);
        $tasks->register(TaskDefinition::make(self::LONG_IMPORT)->command('app:import')->queue(self::IMPORTS));
        $tasks->register(TaskDefinition::make(self::NEXT_IMPORT)->command('app:next')->queue(self::IMPORTS));
        $run = app(StartTaskAction::class)->execute(self::LONG_IMPORT)['record'];
        $run->update([
            'status' => TaskRunStatus::Running->value,
            'started_at' => now()->subMinutes(10),
            'timeout_at' => now()->addMinute(),
        ]);
        Cache::put('task_orchestrator.queue_worker_heartbeat.imports', now()->subMinutes(10)->toIso8601String());
        $this->artisan(self::COMMAND, ['task' => self::TASK])->assertSuccessful();
        $this->assertSame('down', $this->workerStatus());
        (new QueueHeartbeatJob)->handle();
        $this->assertSame('running', $this->workerStatus());

        $this->artisan(self::COMMAND, ['task' => self::NEXT_IMPORT])->assertSuccessful();
        $this->assertDatabaseHas('task_runs', ['task_name' => self::NEXT_IMPORT, 'status' => TaskRunStatus::Queued->value]);
        Queue::assertPushed(ExecuteTaskRunJob::class, 2);

        $this->travel(1)->minute();
        $this->assertSame('down', $this->workerStatus());
        $this->artisan(self::COMMAND, ['task' => self::LONG_IMPORT])->assertSuccessful();
        $this->assertDatabaseHas('task_runs', [
            'task_name' => self::LONG_IMPORT,
            'failure_message' => 'Scheduled task was not started. Reason: Queue worker heartbeat is stale (age 660 s, max 300 s).',
        ]);
    }

    public function test_no_partial_dispatch_when_a_dependency_queue_is_down(): void
    {
        app(TaskOrchestratorManager::class)->register(
            TaskDefinition::make('report')->command('app:report')->queue(self::IMPORTS)->dependsOn([self::TASK])
        );
        (new QueueHeartbeatJob)->onQueue(self::IMPORTS)->handle();

        $this->artisan(self::COMMAND, ['task' => 'report'])->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame('report', TaskRunRecord::query()->sole()->task_name);
    }

    private function workerStatus(): string
    {
        return app(SystemHealthInspector::class)->inspect()['queue_worker']['status'];
    }
}

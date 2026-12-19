<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Integration\Console;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Malsa\TaskOrchestrator\Actions\StartTaskAction;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Tests\TestCase;

/**
 * Integration tests for RecoverStaleTaskRunsCommand.
 *
 * Validates: Requirement 12.2
 */
class RecoverStaleTaskRunsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const RECOVER = 'task-orchestrator:recover-stale-runs';

    public function test_recovery_protects_waiting_jobs_only_until_the_busy_workers_deadline(): void
    {
        Queue::fake();
        $this->freezeSecond();
        $tasks = app(TaskOrchestratorManager::class);
        $tasks->register(TaskDefinition::make('first')->command('app:first')->queue('imports')->timeoutMinutes(90));
        $tasks->register(TaskDefinition::make('second')->command('app:second')->queue('imports')->timeoutMinutes(5));
        $tasks->register(TaskDefinition::make('other')->command('app:other')->timeoutMinutes(5));
        $start = app(StartTaskAction::class);
        $busy = $start->execute('first')['record'];
        $busy->update([
            'status' => TaskRunStatus::Running->value,
            'started_at' => now(),
            'timeout_at' => now()->addMinutes(90),
        ]);
        $waiting = $start->execute('second')['record'];
        $other = $start->execute('other')['record'];

        $this->travelTo($busy->timeout_at->copy()->subSecond());
        $this->artisan(self::RECOVER)->assertSuccessful();
        $this->assertSame(TaskRunStatus::Running->value, $busy->refresh()->status);
        $this->assertSame(TaskRunStatus::Queued->value, $waiting->refresh()->status);
        $this->assertSame(TaskRunStatus::Failed->value, $other->refresh()->status);

        $this->travel(1)->second();
        $this->artisan(self::RECOVER)->assertSuccessful();
        $this->assertSame(TaskRunStatus::Failed->value, $busy->refresh()->status);
        $this->assertSame(TaskRunStatus::Failed->value, $waiting->refresh()->status);
    }

    /**
     * Test: marks stale running tasks as failed.
     *
     * Validates: Requirement 12.2
     */
    public function test_marks_stale_running_tasks_as_failed(): void
    {
        // Create a run that started 20 minutes ago (stale with default 10 min timeout)
        $staleRun = TaskRunRecord::query()->create([
            'id' => Str::uuid()->toString(),
            'task_name' => 'stale-task',
            'task_label' => 'Stale Task',
            'command' => 'app:stale-task',
            'status' => TaskRunStatus::Running->value,
            'trigger_type' => 'scheduled',
            'started_at' => Carbon::now()->subMinutes(20),
        ]);

        $this->artisan(self::RECOVER)
            ->assertSuccessful();

        $staleRun->refresh();

        $this->assertSame(TaskRunStatus::Failed->value, $staleRun->status);
        $this->assertNotNull($staleRun->failure_message);
        $this->assertStringContainsString('automatically marked as failed', $staleRun->failure_message);
        $this->assertNotNull($staleRun->finished_at);
    }

    /**
     * Test: does not mark recent running tasks as failed.
     *
     * Validates: Requirement 12.2
     */
    public function test_does_not_mark_recent_running_tasks_as_failed(): void
    {
        // Create a run that started 2 minutes ago (not stale with default 10 min timeout)
        $recentRun = TaskRunRecord::query()->create([
            'id' => Str::uuid()->toString(),
            'task_name' => 'recent-task',
            'task_label' => 'Recent Task',
            'command' => 'app:recent-task',
            'status' => TaskRunStatus::Running->value,
            'trigger_type' => 'scheduled',
            'started_at' => Carbon::now()->subMinutes(2),
        ]);

        $this->artisan(self::RECOVER)
            ->assertSuccessful();

        $recentRun->refresh();

        $this->assertSame(TaskRunStatus::Running->value, $recentRun->status);
        $this->assertNull($recentRun->failure_message);
    }

    /**
     * Test: respects --minutes override for all tasks.
     *
     * Validates: Requirement 12.2
     */
    public function test_respects_minutes_override(): void
    {
        // Create a run that started 6 minutes ago
        $run = TaskRunRecord::query()->create([
            'id' => Str::uuid()->toString(),
            'task_name' => 'override-task',
            'task_label' => 'Override Task',
            'command' => 'app:override-task',
            'status' => TaskRunStatus::Running->value,
            'trigger_type' => 'manual',
            'started_at' => Carbon::now()->subMinutes(6),
        ]);

        // With --minutes=5, the 6-minute-old run should be stale
        $this->artisan(self::RECOVER, ['--minutes' => 5])
            ->assertSuccessful();

        $run->refresh();

        $this->assertSame(TaskRunStatus::Failed->value, $run->status);
    }

    /**
     * Test: outputs "No stale runs found" when nothing to recover.
     *
     * Validates: Requirement 12.2
     */
    public function test_outputs_no_stale_runs_message_when_nothing_to_recover(): void
    {
        $this->artisan(self::RECOVER)
            ->expectsOutput('No stale runs found.')
            ->assertSuccessful();
    }
}

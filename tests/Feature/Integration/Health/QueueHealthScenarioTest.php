<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Integration\Health;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Malsa\TaskOrchestrator\Actions\StartTaskAction;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Jobs\QueueHeartbeatJob;
use Malsa\TaskOrchestrator\Support\QueueWorkerHealth;
use Malsa\TaskOrchestrator\Support\SystemHealthInspector;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Support\WorkerQueue;
use Malsa\TaskOrchestrator\Tests\Concerns\InteractsWithDatabaseQueue;
use Malsa\TaskOrchestrator\Tests\Fixtures\BusinessJob;
use Malsa\TaskOrchestrator\Tests\TestCase;

/**
 * End-to-end health scenarios with a real database queue, database cache and scheduler ticks.
 * One worker serves "default" and one serves "imports", as in a typical deployment.
 */
class QueueHealthScenarioTest extends TestCase
{
    use InteractsWithDatabaseQueue;
    use RefreshDatabase;

    private const IMPORTS = 'imports';

    private const DEFAULT = 'default';

    private const USERS = 'import-users';

    private const CONTROLS = 'import-controls';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseQueue();

        $tasks = app(TaskOrchestratorManager::class);
        $tasks->register(TaskDefinition::make('reports')->command('app:reports'));
        $tasks->register(TaskDefinition::make(self::USERS)->label('Import Users')->command('app:users')
            ->queue(self::IMPORTS)->timeoutMinutes(90));
        $tasks->register(TaskDefinition::make(self::CONTROLS)->label('Import Controls')->command('app:controls')
            ->queue(self::IMPORTS)->timeoutMinutes(90));
        foreach (['app:reports', 'app:users', 'app:controls'] as $command) {
            Artisan::command($command, fn (): int => 0);
        }

        // Both workers answer their first probes at 12:00.
        $this->tickAt(12, 0);
        $this->work(self::DEFAULT);
        $this->work(self::IMPORTS);
    }

    public function test_a_long_import_with_a_waiting_second_import_is_busy_and_not_critical(): void
    {
        $this->startTask(self::USERS);
        app(StartTaskAction::class)->execute(self::CONTROLS);

        for ($minute = 1; $minute <= 15; $minute++) {
            $this->tickAt(12, $minute);
            $this->work(self::DEFAULT);
        }

        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['busy', 'healthy', 'running'], [$imports['state'], $imports['severity'], $imports['worker_status']]);
        $this->assertSame([1, 900, 1, 1], [
            $imports['pending_jobs'],
            $imports['oldest_pending_job_age_seconds'],
            $imports['reserved_jobs'],
            $imports['heartbeat_jobs'],
        ]);
        $this->assertSame(['Import Users', 900, 5400, 4500, false], [
            $imports['current_task']['label'],
            $imports['current_task']['runtime_seconds'],
            $imports['current_task']['timeout_seconds'],
            $imports['current_task']['remaining_seconds'],
            $imports['current_task']['overdue'],
        ]);
        $this->assertSame(
            'Worker is processing a long-running task: Import Users (15m of 1h 30m). 1 job has been waiting for 15m.',
            $imports['reason']
        );
        $this->assertSame('healthy', $this->queueHealth(self::DEFAULT)['state']);

        $health = app(SystemHealthInspector::class)->inspect();
        $this->assertSame('healthy', $health['status']);
        $this->assertSame(['busy', 1, 900], array_values($health['queue']));
        $this->assertStringStartsWith('Queue imports: Worker is processing a long-running task', $health['message']);
    }

    public function test_a_ninety_minute_task_keeps_one_probe_and_is_stuck_after_its_deadline(): void
    {
        $run = $this->startTask(self::USERS);
        app(StartTaskAction::class)->execute(self::CONTROLS);

        for ($minute = 1; $minute <= 89; $minute++) {
            $this->tickAt(12 + intdiv($minute, 60), $minute % 60);
            $this->work(self::DEFAULT);
            $this->assertSame(1, $this->probes(self::IMPORTS), sprintf('Probe count after minute %d.', $minute));
        }
        $this->assertSame('busy', $this->queueHealth(self::IMPORTS)['state']);
        $this->assertSame('healthy', app(SystemHealthInspector::class)->inspect()['status']);

        // The deadline 13:30:05 has passed while the worker still holds the job.
        $this->travelTo(now()->setTime(13, 31));
        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['stuck', 'critical'], [$imports['state'], $imports['severity']]);
        $this->assertTrue($imports['current_task']['overdue']);
        $this->assertStringContainsString('Import Users exceeded its timeout (1h 30m of 1h 30m)', $imports['reason']);
        $this->assertSame('down', app(QueueWorkerHealth::class)->inspect(new WorkerQueue(self::IMPORTS))['status']);

        // Stale run recovery fails the run; the queue stays critical because a job is waiting.
        $this->tickAt(13, 40);
        $this->assertSame(TaskRunStatus::Failed->value, $run->refresh()->status);
        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['down', 'critical'], [$imports['state'], $imports['severity']]);
        $this->assertSame(1, $this->probes(self::IMPORTS));
    }

    public function test_a_stopped_worker_accumulates_no_probes_and_waiting_jobs_make_it_critical(): void
    {
        for ($minute = 1; $minute <= 60; $minute++) {
            $this->tickAt(12 + intdiv($minute, 60), $minute % 60);
        }

        $this->assertSame([1, 1], [$this->probes(self::IMPORTS), $this->probes(self::DEFAULT)]);
        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['down', 'warning', 0], [$imports['state'], $imports['severity'], $imports['pending_jobs']]);
        $this->assertSame('Worker heartbeat is stale (last seen 1h 0m ago). No jobs are waiting.', $imports['reason']);
        $this->assertSame('warning', app(SystemHealthInspector::class)->inspect()['status']);

        BusinessJob::dispatch()->onQueue(self::IMPORTS);

        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['down', 'critical', 1], [$imports['state'], $imports['severity'], $imports['pending_jobs']]);
        $this->assertSame('critical', app(SystemHealthInspector::class)->inspect()['status']);
    }

    public function test_a_crashed_worker_counts_as_busy_until_a_restarted_worker_takes_over(): void
    {
        $run = $this->startTask(self::USERS);
        $next = app(StartTaskAction::class)->execute(self::CONTROLS)['record'];
        // The worker process dies while running the task: it never finishes the job.
        $this->restartWorker();

        $this->tickAt(12, 15);
        $this->assertSame('busy', $this->queueHealth(self::IMPORTS)['state']);
        $this->assertSame('running', app(QueueWorkerHealth::class)->inspect(new WorkerQueue(self::IMPORTS))['status']);

        // The restarted worker retries the expired reservation, which exceeds the allowed attempts.
        $this->work(self::IMPORTS);
        $this->assertSame(TaskRunStatus::Failed->value, $run->refresh()->status);
        $this->work(self::IMPORTS);
        $this->assertSame(TaskRunStatus::Succeeded->value, $next->refresh()->status);
        $this->work(self::IMPORTS);
        $this->assertSame(0, $this->probes(self::IMPORTS));

        // The marker left by the crashed worker does not outrank the fresh heartbeat.
        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['healthy', 'healthy', 'running'], [$imports['state'], $imports['severity'], $imports['worker_status']]);
        $this->tickAt(12, 16);
        $this->assertSame(1, $this->probes(self::IMPORTS));
    }

    public function test_a_fresh_heartbeat_does_not_hide_an_old_blocked_backlog(): void
    {
        BusinessJob::dispatch()->onQueue(self::IMPORTS);
        $this->tickAt(12, 10);
        // The worker answers its probe, but the business job is not processed.
        (new QueueHeartbeatJob)->onQueue(self::IMPORTS)->handle();
        (new QueueHeartbeatJob)->handle();

        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['backlog', 'warning', 'running'], [$imports['state'], $imports['severity'], $imports['worker_status']]);
        $this->assertSame(
            '1 job has been waiting for 10m, although the worker answers heartbeat probes. The worker is not keeping up or jobs are blocked.',
            $imports['reason']
        );
        $this->assertSame('warning', app(SystemHealthInspector::class)->inspect()['status']);
    }

    public function test_a_healthy_default_worker_does_not_hide_a_failed_imports_worker(): void
    {
        BusinessJob::dispatch()->onQueue(self::IMPORTS);

        for ($minute = 1; $minute <= 10; $minute++) {
            $this->tickAt(12, $minute);
            $this->work(self::DEFAULT);
        }

        $this->assertSame('healthy', $this->queueHealth(self::DEFAULT)['state']);
        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['down', 'critical', 'down'], [$imports['state'], $imports['severity'], $imports['worker_status']]);

        $health = app(SystemHealthInspector::class)->inspect();
        $this->assertSame(['critical', 'stuck', 'down'], [$health['status'], $health['queue']['status'], $health['queue_worker']['status']]);
        $this->assertStringStartsWith('Queue imports: Worker heartbeat is stale (last seen 10m ago) while 1 job', $health['message']);
    }

    public function test_parallel_workers_on_one_queue_report_all_running_tasks(): void
    {
        $this->startTask(self::USERS);
        $this->travel(5)->minutes();
        $this->startTask(self::CONTROLS);
        $this->tickAt(12, 20);

        $imports = $this->queueHealth(self::IMPORTS);
        $this->assertSame(['busy', 2, 0], [$imports['state'], $imports['running_tasks'], $imports['pending_jobs']]);
        $this->assertSame(2, $imports['reserved_jobs']);
        $this->assertSame('Import Users', $imports['current_task']['label']);
    }
}

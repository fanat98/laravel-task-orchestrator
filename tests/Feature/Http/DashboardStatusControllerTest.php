<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Tests\Concerns\InteractsWithDatabaseQueue;
use Malsa\TaskOrchestrator\Tests\Fixtures\BusinessJob;
use Malsa\TaskOrchestrator\Tests\TestCase;

/**
 * Feature tests for DashboardStatusController.
 *
 * Validates: Requirement 9.6
 */
class DashboardStatusControllerTest extends TestCase
{
    use InteractsWithDatabaseQueue;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('task-orchestrator.authorization.enabled', false);
        Cache::flush();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('task-orchestrator.middleware', ['web']);
    }

    /**
     * Test: GET returns JSON with health status information.
     *
     * Validates: Requirement 9.6
     */
    public function test_get_returns_json_with_health_status(): void
    {
        $manager = app(TaskOrchestratorManager::class);
        $manager->register(
            TaskDefinition::make('import-users')
                ->label('Import Users')
                ->command('app:import-users')
        );

        // Set scheduler heartbeat so health inspector can report
        Cache::put('task-orchestrator:scheduler-heartbeat', now()->toIso8601String(), 3600);
        Cache::put('task_orchestrator.queue_worker_heartbeat.default', now()->subSeconds(61)->toIso8601String(), 3600);

        $response = $this->getJson(route('task-orchestrator.api.dashboard'));

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'summary' => [
                'registered_tasks',
                'total_runs',
                'running_runs',
                'failed_runs',
            ],
            'health' => [
                'status',
                'queue',
                'scheduler',
                'queue_worker',
                'message',
            ],
            'latest_runs',
            'latest_failed_runs',
            'task_groups',
        ]);

        $response->assertJsonPath('summary.registered_tasks', 1);
        $response->assertJsonPath('health.status', 'healthy');
    }

    public function test_health_keeps_the_v1_9_shape_and_adds_per_queue_details(): void
    {
        $this->useDatabaseQueue();
        $tasks = app(TaskOrchestratorManager::class);
        $tasks->register(TaskDefinition::make('reports')->command('app:reports'));
        $tasks->register(TaskDefinition::make('import-users')->label('Import Users')->command('app:import-users')
            ->queue('imports')->timeoutMinutes(90));
        $this->tickAt(12, 0);
        $this->work('default');
        $this->work('imports');
        $this->startTask('import-users');
        BusinessJob::dispatch()->onQueue('imports');
        $this->tickAt(12, 15);
        $this->work('default');

        $response = $this->getJson(route('task-orchestrator.api.dashboard'))->assertOk();

        $response->assertJsonStructure(['health' => [
            'status',
            'queue' => ['status', 'pending_jobs', 'oldest_pending_job_age_seconds'],
            'scheduler' => ['status', 'last_heartbeat_at'],
            'queue_worker' => ['status', 'last_heartbeat_at', 'queues' => ['*' => [
                'queue', 'connection', 'status', 'last_heartbeat_at', 'age_seconds', 'max_age_seconds',
            ]]],
            'queues' => ['*' => [
                'key', 'queue', 'connection', 'connection_name', 'label', 'monitored', 'state', 'severity',
                'reason', 'worker_status', 'last_heartbeat_at', 'heartbeat_age_seconds', 'pending_jobs',
                'oldest_pending_job_age_seconds', 'delayed_jobs', 'reserved_jobs', 'heartbeat_jobs',
                'running_tasks', 'queued_tasks', 'current_task', 'busy_until',
            ]],
            'pending_jobs',
            'oldest_pending_job_age_seconds',
            'message',
        ]]);
        $response->assertJsonPath('health.status', 'healthy');
        $response->assertJsonPath('health.queue.status', 'busy');
        $response->assertJsonPath('health.queue_worker.status', 'running');
        $response->assertJsonPath('health.pending_jobs', 1);
        $response->assertJsonPath('health.oldest_pending_job_age_seconds', 900);
        $response->assertJsonPath(
            'health.message',
            'Queue imports: Worker is processing a long-running task: Import Users (15m of 1h 30m). 1 job has been waiting for 15m.'
        );
        $response->assertJsonPath('health.queues.0.state', 'healthy');
        $response->assertJsonPath('health.queues.1.state', 'busy');
        $response->assertJsonPath('health.queues.1.current_task.label', 'Import Users');
        $response->assertJsonPath('health.queues.1.current_task.runtime_seconds', 900);
        $response->assertJsonPath('health.queues.1.current_task.remaining_seconds', 4500);
        $this->assertStringNotContainsString('payload', $response->getContent());
    }
}

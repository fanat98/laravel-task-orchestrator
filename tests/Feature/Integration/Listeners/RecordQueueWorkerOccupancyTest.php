<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Integration\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Malsa\TaskOrchestrator\Actions\StartTaskAction;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Support\QueueOccupancy;
use Malsa\TaskOrchestrator\Support\QueueWorkerHealth;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Support\WorkerQueue;
use Malsa\TaskOrchestrator\Tests\Concerns\InteractsWithDatabaseQueue;
use Malsa\TaskOrchestrator\Tests\Fixtures\BusinessJob;
use Malsa\TaskOrchestrator\Tests\TestCase;
use RuntimeException;

/**
 * A worker started with --queue=imports,default cannot answer default probes while it runs a long
 * import. The listener records that occupation for every queue the worker serves.
 */
class RecordQueueWorkerOccupancyTest extends TestCase
{
    use InteractsWithDatabaseQueue;
    use RefreshDatabase;

    private const IMPORTS = 'imports';

    private const DEFAULT = 'default';

    private const MIXED = 'imports,default';

    private const DATABASE = 'database';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseQueue();

        $tasks = app(TaskOrchestratorManager::class);
        $tasks->register(TaskDefinition::make('reports')->command('app:reports')->timeoutMinutes(10));
        $tasks->register(TaskDefinition::make('users')->label('Import Users')->command('app:users')
            ->queue(self::IMPORTS)->timeoutMinutes(90));
        Artisan::command('app:reports', fn (): int => 0);
        Artisan::command('app:users', fn (): int => 0);

        // The mixed worker answers both probes at 12:00.
        $this->tickAt(12, 0);
        $this->work(self::MIXED);
        $this->work(self::MIXED);
    }

    public function test_a_long_import_on_a_mixed_worker_keeps_the_default_queue_busy_until_it_finishes(): void
    {
        $this->startTask('users', self::MIXED);
        $reports = app(StartTaskAction::class)->execute('reports')['record'];

        // Runs recover-stale-runs: the reports run waits for 30 minutes, longer than its timeout.
        $this->tickAt(12, 30);

        $default = $this->queueHealth(self::DEFAULT);
        $this->assertSame(['busy', 'healthy', 'running', 1], [
            $default['state'], $default['severity'], $default['worker_status'], $default['pending_jobs'],
        ]);
        $this->assertStringContainsString('shared with queue [imports]', $default['reason']);
        $this->assertSame('running', app(QueueWorkerHealth::class)->inspect(new WorkerQueue(self::DEFAULT))['status']);
        $this->assertSame(TaskRunStatus::Queued->value, $reports->refresh()->status);

        event(new JobProcessed(self::DATABASE, $this->reservedJob));

        $default = $this->queueHealth(self::DEFAULT);
        $this->assertSame(['down', 'critical', 'down'], [$default['state'], $default['severity'], $default['worker_status']]);
        $this->assertSame(1, $this->probes(self::DEFAULT));
    }

    public function test_short_jobs_are_not_recorded(): void
    {
        BusinessJob::dispatch(300)->onQueue(self::IMPORTS);
        $this->startWorkerOn(self::IMPORTS, self::MIXED);

        $this->assertNull($this->marker(self::IMPORTS));
        $this->assertNull($this->marker(self::DEFAULT));
    }

    public function test_a_worker_without_a_loop_marks_only_the_queue_of_its_job(): void
    {
        $this->restartWorker();
        BusinessJob::dispatch(3600)->onQueue(self::IMPORTS);
        $job = app('queue')->connection(self::DATABASE)->pop(self::IMPORTS);
        event(new JobProcessing(self::DATABASE, $job));

        $this->assertSame(self::IMPORTS, $this->marker(self::IMPORTS)['job_queue']);
        $this->assertEquals(now()->addHour(), $this->marker(self::IMPORTS)['until']);
        $this->assertNull($this->marker(self::DEFAULT));

        event(new JobFailed(self::DATABASE, $job, new RuntimeException('Import failed.')));
        $this->assertNull($this->marker(self::IMPORTS));
    }

    public function test_a_finishing_worker_removes_only_its_own_marker(): void
    {
        $occupancy = app(QueueOccupancy::class);
        $imports = new WorkerQueue(self::IMPORTS);
        $until = CarbonImmutable::now()->addHour();
        $occupancy->occupy($imports, 'first-job', self::IMPORTS, $until);
        $occupancy->occupy($imports, 'second-job', self::IMPORTS, $until);

        $occupancy->release($imports, 'first-job');
        $this->assertNotNull($this->marker(self::IMPORTS));

        $occupancy->release($imports, 'second-job');
        $this->assertNull($this->marker(self::IMPORTS));
    }

    public function test_the_listener_never_pauses_the_worker(): void
    {
        $this->assertNull(Event::until(new Looping(self::DATABASE, self::MIXED)));
    }

    /**
     * @return array{job_queue: string, since: CarbonImmutable, until: CarbonImmutable}|null
     */
    private function marker(string $queue): ?array
    {
        return app(QueueOccupancy::class)->current(new WorkerQueue($queue), CarbonImmutable::now());
    }
}

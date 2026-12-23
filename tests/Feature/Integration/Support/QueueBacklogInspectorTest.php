<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Integration\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Schema;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Jobs\QueueHeartbeatJob;
use Malsa\TaskOrchestrator\Support\QueueBacklog;
use Malsa\TaskOrchestrator\Support\QueueBacklogInspector;
use Malsa\TaskOrchestrator\Support\QueueHeartbeatDispatcher;
use Malsa\TaskOrchestrator\Support\SystemHealthInspector;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Support\WorkerQueue;
use Malsa\TaskOrchestrator\Tests\Concerns\InteractsWithDatabaseQueue;
use Malsa\TaskOrchestrator\Tests\Fixtures\BusinessJob;
use Malsa\TaskOrchestrator\Tests\TestCase;

class QueueBacklogInspectorTest extends TestCase
{
    use InteractsWithDatabaseQueue;
    use RefreshDatabase;

    private const IMPORTS = 'imports';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseQueue();
        $this->freezeSecond();
    }

    public function test_only_available_business_jobs_are_pending(): void
    {
        $imports = new WorkerQueue(self::IMPORTS);
        $inspector = app(QueueBacklogInspector::class);
        BusinessJob::dispatch()->onQueue(self::IMPORTS);
        $this->travel(2)->minutes();
        // Another process copied the probe's unique lock key into the hidden context of this job.
        Context::addHidden('laravel_unique_job_key', 'laravel_unique_job:'.QueueHeartbeatJob::class.':imports');
        BusinessJob::dispatch()->onQueue(self::IMPORTS);
        Context::forgetHidden('laravel_unique_job_key');
        BusinessJob::dispatch()->onQueue(self::IMPORTS)->delay(now()->addHour());
        (new QueueHeartbeatDispatcher($imports))($inspector);
        $this->startWorkerOn(self::IMPORTS);
        $this->travel(3)->minutes();

        [$queue, $backlog] = $inspector->inspect([$imports])[$imports->heartbeatKey()];

        $this->assertSame($imports, $queue);
        $this->assertEquals(new QueueBacklog(
            pendingJobs: 1,
            oldestPendingAgeSeconds: 180,
            delayedJobs: 1,
            reservedJobs: 1,
            heartbeatJobs: 1,
        ), $backlog);
        $this->assertTrue($inspector->hasProbe($imports));
        $this->assertFalse($inspector->hasProbe(new WorkerQueue('default')));
    }

    public function test_other_queues_with_jobs_are_reported_and_leftover_probes_are_not(): void
    {
        $inspector = app(QueueBacklogInspector::class);
        BusinessJob::dispatch()->onQueue('emails');
        (new QueueHeartbeatDispatcher(new WorkerQueue('retired')))($inspector);

        $entries = $inspector->inspect([new WorkerQueue(self::IMPORTS)]);

        $this->assertSame([
            (new WorkerQueue(self::IMPORTS))->heartbeatKey(),
            (new WorkerQueue('emails'))->heartbeatKey(),
        ], array_keys($entries));
        $this->assertSame(1, $entries[(new WorkerQueue('emails'))->heartbeatKey()][1]->pendingJobs);
    }

    public function test_queues_that_cannot_be_inspected_have_no_backlog(): void
    {
        $inspector = app(QueueBacklogInspector::class);
        $sync = new WorkerQueue(self::IMPORTS, 'sync');

        $this->assertNull($inspector->inspect([$sync])[$sync->heartbeatKey()][1]);
        $this->assertNull($inspector->hasProbe($sync));

        Schema::drop('jobs');
        $imports = new WorkerQueue(self::IMPORTS);
        $this->assertNull($inspector->inspect([$imports])[$imports->heartbeatKey()][1]);
        $this->assertNull($inspector->hasProbe($imports));
    }

    public function test_identical_queue_names_on_two_connections_are_rated_separately(): void
    {
        config()->set('queue.connections.reports', [
            'driver' => 'database',
            'table' => 'report_jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
        Schema::create('report_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $tasks = app(TaskOrchestratorManager::class);
        $tasks->register(TaskDefinition::make('local')->command('app:local'));
        $tasks->register(TaskDefinition::make('remote')->command('app:remote')->connection('reports'));
        BusinessJob::dispatch()->onQueue('default');
        BusinessJob::dispatch()->onConnection('reports')->onQueue('default');
        BusinessJob::dispatch()->onConnection('reports')->onQueue('default');
        // Only the worker of the reports connection answers its probe.
        (new QueueHeartbeatJob)->onConnection('reports')->onQueue('default')->handle();

        $queues = collect(app(SystemHealthInspector::class)->inspect()['queues'])->keyBy('key');
        $local = $queues[(new WorkerQueue('default'))->heartbeatKey()];
        $remote = $queues[(new WorkerQueue('default', 'reports'))->heartbeatKey()];

        $this->assertSame(['default', 'database', 1, 'down', 'critical'], [
            $local['label'], $local['connection_name'], $local['pending_jobs'], $local['state'], $local['severity'],
        ]);
        $this->assertSame(['default (reports)', 'reports', 2, 'busy', 'healthy'], [
            $remote['label'], $remote['connection_name'], $remote['pending_jobs'], $remote['state'], $remote['severity'],
        ]);
    }
}

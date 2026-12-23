<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Integration\Jobs;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Jobs\QueueHeartbeatJob;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\QueueBacklogInspector;
use Malsa\TaskOrchestrator\Support\QueueHeartbeatDispatcher;
use Malsa\TaskOrchestrator\Support\QueueOccupancy;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Support\WorkerQueue;
use Malsa\TaskOrchestrator\Tests\Concerns\InteractsWithDatabaseQueue;
use Malsa\TaskOrchestrator\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration tests for QueueHeartbeatJob.
 *
 * Validates: Requirements 8.6, 8.7
 */
class QueueHeartbeatJobTest extends TestCase
{
    use InteractsWithDatabaseQueue;
    use RefreshDatabase;

    private const DEFAULT_KEY = 'task_orchestrator.queue_worker_heartbeat.default';

    private const IMPORTS_KEY = 'task_orchestrator.queue_worker_heartbeat.imports';

    private const IMPORTS = 'imports';

    private const DATABASE = 'database';

    /**
     * Test: handle() writes heartbeat timestamp to cache.
     *
     * Validates: Requirement 8.6
     */
    public function test_writes_heartbeat_timestamp_to_cache(): void
    {
        Cache::flush();

        $job = new QueueHeartbeatJob;
        $job->handle();

        $heartbeat = Cache::get(self::DEFAULT_KEY);

        $this->assertNotNull($heartbeat);
        $this->assertIsString($heartbeat);

        // Verify it's a valid ISO 8601 timestamp
        $parsed = Carbon::parse($heartbeat);
        $this->assertTrue($parsed->isToday());
    }

    /**
     * Test: implements ShouldBeUnique interface.
     *
     * Validates: Requirement 8.7
     */
    public function test_implements_should_be_unique(): void
    {
        $job = new QueueHeartbeatJob;

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
    }

    public static function workers(): array
    {
        return [
            'imports only' => [self::IMPORTS, true, false],
            'default only' => ['default', false, true],
            'priority worker' => ['imports,default', true, true],
        ];
    }

    #[DataProvider('workers')]
    public function test_workers_refresh_only_their_own_queues(string $queues, bool $imports, bool $default): void
    {
        $this->loadLaravelMigrations();
        config()->set(['queue.default' => self::DATABASE, 'cache.default' => self::DATABASE]);
        $tasks = app(TaskOrchestratorManager::class);
        $tasks->register(TaskDefinition::make('reports')->command('app:reports'));
        $tasks->register(TaskDefinition::make('users')->command('app:users')->queue(self::IMPORTS));
        $tasks->register(TaskDefinition::make('orders')->command('app:orders')->queue(self::IMPORTS)->connection(self::DATABASE));

        $this->travelTo(now()->setTime(12, 9, 5));
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 2);

        $probeCount = count(explode(',', $queues));
        for ($i = 0; $i < $probeCount; $i++) {
            $this->artisan('queue:work', ['--queue' => $queues, '--once' => true, '--sleep' => 0])
                ->assertSuccessful();
        }

        $this->assertSame($imports, Cache::has(self::IMPORTS_KEY));
        $this->assertSame($default, Cache::has(self::DEFAULT_KEY));
    }

    public function test_same_queue_name_on_a_different_connection_has_an_independent_probe(): void
    {
        $other = (new QueueHeartbeatJob)->onConnection('other')->onQueue('default');
        $other->handle();

        $this->assertNotSame((new QueueHeartbeatJob)->uniqueId(), $other->uniqueId());
        $this->assertFalse(Cache::has(self::DEFAULT_KEY));
    }

    public function test_a_lost_probe_is_replaced_although_its_unique_lock_is_still_held(): void
    {
        $this->useDatabaseQueue();
        $imports = new WorkerQueue(self::IMPORTS);
        $this->dispatchProbe($imports);
        DB::table('jobs')->delete();

        $this->dispatchProbe($imports);
        $this->dispatchProbe($imports);

        $this->assertSame(1, $this->probes(self::IMPORTS));
    }

    public function test_an_expired_unique_lock_does_not_duplicate_a_waiting_probe(): void
    {
        $this->useDatabaseQueue();
        $imports = new WorkerQueue(self::IMPORTS);
        $this->dispatchProbe($imports);

        $this->travel(2)->hours();
        $this->assertTrue((new UniqueLock(Cache::store()))->acquire($this->probeFor($imports)));
        (new UniqueLock(Cache::store()))->release($this->probeFor($imports));
        $this->dispatchProbe($imports);

        $this->assertSame(1, $this->probes(self::IMPORTS));
    }

    public function test_a_second_scheduler_does_not_dispatch_while_the_first_one_is_checking(): void
    {
        $this->useDatabaseQueue();
        $imports = new WorkerQueue(self::IMPORTS);
        $lock = Cache::lock($imports->cacheKey('task_orchestrator.queue_heartbeat_dispatch'), 30);
        $this->assertTrue($lock->get());

        $this->dispatchProbe($imports);
        $this->assertSame(0, $this->probes(self::IMPORTS));

        $lock->release();
        $this->dispatchProbe($imports);
        $this->assertSame(1, $this->probes(self::IMPORTS));
    }

    public function test_queues_that_cannot_be_inspected_rely_on_the_unique_lock(): void
    {
        Queue::fake();
        config()->set('queue.connections.remote', ['driver' => 'beanstalkd', 'queue' => self::IMPORTS]);
        $remote = new WorkerQueue(self::IMPORTS, 'remote');

        $this->dispatchProbe($remote);
        $this->dispatchProbe($remote);

        Queue::assertPushed(QueueHeartbeatJob::class, 1);
    }

    public function test_the_unique_lock_lasts_until_the_occupying_job_ends(): void
    {
        $this->freezeSecond();
        $imports = new WorkerQueue(self::IMPORTS);
        $this->assertSame(300, $this->probeFor($imports)->uniqueFor());

        TaskRunRecord::query()->create([
            'id' => Str::uuid()->toString(),
            'task_name' => 'users',
            'task_label' => 'Import Users',
            'command' => 'app:users',
            'status' => TaskRunStatus::Running->value,
            'trigger_type' => 'scheduled',
            'queue' => self::IMPORTS,
            'started_at' => now()->subMinutes(15),
            'timeout_at' => now()->addMinutes(75),
        ]);
        $this->assertSame(4500, $this->probeFor($imports)->uniqueFor());

        app(QueueOccupancy::class)->occupy($imports, 'job', self::IMPORTS, CarbonImmutable::now()->addHours(2));
        $this->assertSame(7200, $this->probeFor($imports)->uniqueFor());
        $this->assertSame(300, $this->probeFor(new WorkerQueue('default'))->uniqueFor());
    }

    private function dispatchProbe(WorkerQueue $queue): void
    {
        (new QueueHeartbeatDispatcher($queue))(app(QueueBacklogInspector::class));
    }

    private function probeFor(WorkerQueue $queue): QueueHeartbeatJob
    {
        return (new QueueHeartbeatJob)->onConnection($queue->connection)->onQueue($queue->name);
    }
}

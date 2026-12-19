<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Feature\Integration\Jobs;

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;
use Malsa\TaskOrchestrator\Jobs\QueueHeartbeatJob;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration tests for QueueHeartbeatJob.
 *
 * Validates: Requirements 8.6, 8.7
 */
class QueueHeartbeatJobTest extends TestCase
{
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
}

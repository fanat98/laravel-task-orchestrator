<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Unit\Support;

use Carbon\CarbonImmutable;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;
use Malsa\TaskOrchestrator\Models\TaskRunRecord;
use Malsa\TaskOrchestrator\Support\QueueBacklog;
use Malsa\TaskOrchestrator\Support\QueueHealthEvaluator;
use Malsa\TaskOrchestrator\Support\QueueSnapshot;
use Malsa\TaskOrchestrator\Support\WorkerQueue;
use Malsa\TaskOrchestrator\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class QueueHealthEvaluatorTest extends TestCase
{
    private const RUNNING = 'running';

    private const OVERDUE = 'overdue';

    private const IMPORTS = 'imports';

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-01-15 12:00:00');
    }

    /**
     * Heartbeat age, task, pending jobs, oldest pending age, expected state, severity and worker status.
     * Every backlog also holds one waiting probe and two delayed jobs, which must never change the result.
     */
    public static function matrix(): array
    {
        return [
            'idle worker, fresh heartbeat' => [30, null, 0, null, 'healthy', 'healthy', 'running'],
            'active worker, fresh heartbeat' => [30, self::RUNNING, 0, null, 'busy', 'healthy', 'running'],
            'long task, stale heartbeat, waiting jobs' => [900, self::RUNNING, 1, 900, 'busy', 'healthy', 'running'],
            'long task, stale heartbeat, only probes waiting' => [900, self::RUNNING, 0, null, 'busy', 'healthy', 'running'],
            'failed worker, waiting jobs' => [900, null, 1, 900, 'down', 'critical', 'down'],
            'hung task beyond its deadline' => [900, self::OVERDUE, 1, 900, 'stuck', 'critical', 'down'],
            'idle worker, stale heartbeat' => [900, null, 0, null, 'down', 'warning', 'down'],
            'fresh heartbeat, old backlog' => [30, null, 2, 600, 'backlog', 'warning', 'running'],
            'fresh heartbeat, young backlog' => [30, null, 2, 60, 'busy', 'healthy', 'running'],
            'overdue task, fresh heartbeat' => [30, self::OVERDUE, 1, 900, 'stuck', 'warning', 'running'],
            'no heartbeat yet, waiting jobs' => [null, null, 1, 60, 'down', 'critical', 'down'],
        ];
    }

    #[DataProvider('matrix')]
    public function test_classifies_a_queue(
        ?int $heartbeatAge,
        ?string $task,
        int $pending,
        ?int $oldestAge,
        string $state,
        string $severity,
        string $workerStatus,
    ): void {
        $runs = $task === null ? [] : [$this->runningTask($task === self::OVERDUE ? 95 : 15)];
        $backlog = new QueueBacklog($pending, $oldestAge, delayedJobs: 2, reservedJobs: count($runs), heartbeatJobs: 1);

        $result = $this->evaluate($this->snapshot($heartbeatAge, $runs, $backlog));

        $this->assertSame([$state, $severity, $workerStatus], [$result['state'], $result['severity'], $result['worker_status']]);
        $this->assertSame([$pending, $oldestAge, 2, 1], [
            $result['pending_jobs'], $result['oldest_pending_job_age_seconds'], $result['delayed_jobs'], $result['heartbeat_jobs'],
        ]);
    }

    public function test_describes_the_current_task(): void
    {
        $result = $this->evaluate($this->snapshot(900, [$this->runningTask(15), $this->runningTask(5)], new QueueBacklog(1, 900)));

        $this->assertSame(2, $result['running_tasks']);
        $this->assertSame(
            'Worker is processing a long-running task: Import Users (15m of 1h 30m). 1 job has been waiting for 15m.',
            $result['reason']
        );
        $this->assertSame([900, 5400, 4500, false, '2026-01-15T13:15:00+00:00'], [
            $result['current_task']['runtime_seconds'],
            $result['current_task']['timeout_seconds'],
            $result['current_task']['remaining_seconds'],
            $result['current_task']['overdue'],
            $result['busy_until'],
        ]);
    }

    public function test_a_worker_marker_explains_only_a_stale_heartbeat(): void
    {
        $marker = ['job_queue' => self::IMPORTS, 'since' => $this->now->subHour(), 'until' => $this->now->addMinutes(30)];
        $default = new WorkerQueue('default');

        $stale = $this->evaluate($this->snapshot(900, [], new QueueBacklog(1, 900), $marker, $default));
        $fresh = $this->evaluate($this->snapshot(30, [], new QueueBacklog, $marker, $default));

        $this->assertSame(['busy', 'healthy', 'running'], [$stale['state'], $stale['severity'], $stale['worker_status']]);
        $this->assertStringStartsWith('Worker is shared with queue [imports] and busy with a long-running job there (allowed for another 30m).', $stale['reason']);
        $this->assertSame(['healthy', null], [$fresh['state'], $fresh['busy_until']]);
    }

    public function test_unmonitored_queues_are_rated_by_their_backlog_only(): void
    {
        $old = $this->evaluate($this->snapshot(null, [], new QueueBacklog(3, 3600), monitored: false));
        $young = $this->evaluate($this->snapshot(null, [], new QueueBacklog(3, 10), monitored: false));

        $this->assertSame(['backlog', 'warning', null], [$old['state'], $old['severity'], $old['worker_status']]);
        $this->assertSame(['busy', 'healthy'], [$young['state'], $young['severity']]);
        $this->assertStringContainsString('its worker cannot be verified', $old['reason']);
    }

    public function test_queues_without_metrics_fall_back_to_waiting_task_runs(): void
    {
        $queued = (new TaskRunRecord)->forceFill([
            'task_name' => 'import-controls',
            'status' => TaskRunStatus::Queued->value,
            'created_at' => $this->now->subMinutes(10),
        ]);

        $result = $this->evaluate($this->snapshot(900, [$queued], null));

        $this->assertSame(['down', 'critical', null, 1], [
            $result['state'], $result['severity'], $result['pending_jobs'], $result['queued_tasks'],
        ]);
        $this->assertStringContainsString('1 job has been waiting for 10m', $result['reason']);
    }

    /**
     * @param  list<TaskRunRecord>  $runs
     * @param  array{job_queue: string, since: CarbonImmutable, until: CarbonImmutable}|null  $occupancy
     */
    private function snapshot(
        ?int $heartbeatAge,
        array $runs,
        ?QueueBacklog $backlog,
        ?array $occupancy = null,
        ?WorkerQueue $queue = null,
        bool $monitored = true,
    ): QueueSnapshot {
        return new QueueSnapshot(
            queue: $queue ?? new WorkerQueue(self::IMPORTS),
            monitored: $monitored,
            heartbeatAt: $heartbeatAge === null ? null : $this->now->subSeconds($heartbeatAge),
            runs: $runs,
            occupancy: $occupancy,
            backlog: $backlog,
        );
    }

    private function runningTask(int $startedMinutesAgo): TaskRunRecord
    {
        $startedAt = $this->now->subMinutes($startedMinutesAgo);

        return (new TaskRunRecord)->forceFill([
            'task_name' => 'import-users',
            'task_label' => 'Import Users',
            'status' => TaskRunStatus::Running->value,
            'timeout_seconds' => 5400,
            'started_at' => $startedAt,
            'timeout_at' => $startedAt->addMinutes(90),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluate(QueueSnapshot $snapshot): array
    {
        return (new QueueHealthEvaluator)->evaluate($snapshot, $this->now);
    }
}

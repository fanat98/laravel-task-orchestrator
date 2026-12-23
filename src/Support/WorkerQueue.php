<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Illuminate\Support\Facades\Cache;
use Malsa\TaskOrchestrator\Domain\TaskDefinition;

final readonly class WorkerQueue
{
    private const HEARTBEAT_KEY = 'task_orchestrator.queue_worker_heartbeat';

    public string $name;

    public ?string $connection;

    public function __construct(?string $name = null, ?string $connection = null)
    {
        $default = config('queue.default');
        $driver = $connection ?? $default;
        $this->name = $name ?? config("queue.connections.{$driver}.queue") ?? 'default';
        // Explicit and implicit use of the default connection share one heartbeat.
        $this->connection = $connection === $default ? null : $connection;
    }

    public static function forTask(TaskDefinition $task): self
    {
        return new self($task->queue, $task->connection);
    }

    /**
     * @param  iterable<TaskDefinition>  $tasks
     * @return list<self>
     */
    public static function forTasks(iterable $tasks): array
    {
        $queues = [];
        foreach ($tasks as $task) {
            $queue = self::forTask($task);
            $queues[$queue->heartbeatKey()] = $queue;
        }

        return $queues === [] ? [new self] : array_values($queues);
    }

    public function heartbeatKey(): string
    {
        return $this->cacheKey(self::HEARTBEAT_KEY);
    }

    public function cacheKey(string $prefix): string
    {
        if ($this->connection === null) {
            return $prefix.'.'.$this->name;
        }

        return $prefix.':'.rawurlencode($this->connection).':'.$this->name;
    }

    /**
     * The configured queue connection name, also when the default connection is used implicitly.
     */
    public function connectionName(): string
    {
        return (string) ($this->connection ?? config('queue.default'));
    }

    public function label(): string
    {
        return $this->connection === null ? $this->name : sprintf('%s (%s)', $this->name, $this->connection);
    }

    public function recordHeartbeat(): void
    {
        $now = now();
        Cache::putMany([
            $this->heartbeatKey() => $now->toIso8601String(),
            // Older schedulers still read the global key during a rolling deployment.
            self::HEARTBEAT_KEY => $now->toIso8601String(),
        ], $now->copy()->addDay());
    }
}

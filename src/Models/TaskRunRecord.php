<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Malsa\TaskOrchestrator\Domain\Enums\TaskRunStatus;

final class TaskRunRecord extends OrchestratorModel
{
    protected $table = 'task_runs';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public static function hasRunningTask(string $queue, ?string $connection, DateTimeInterface $now): bool
    {
        return self::runningOn($queue, $connection, $now)->exists();
    }

    /**
     * The latest deadline of the tasks that currently occupy the queue, if any.
     */
    public static function latestRunningDeadline(string $queue, ?string $connection, DateTimeInterface $now): ?CarbonImmutable
    {
        $deadline = self::runningOn($queue, $connection, $now)->max('timeout_at');

        return $deadline === null ? null : CarbonImmutable::parse($deadline);
    }

    private static function runningOn(string $queue, ?string $connection, DateTimeInterface $now): Builder
    {
        return self::query()
            ->where('queue', $queue)
            ->where('queue_connection', $connection)
            ->where('status', TaskRunStatus::Running->value)
            ->where('timeout_at', '>', $now);
    }

    protected function casts(): array
    {
        return [
            'command_arguments' => 'array',
            'timeout_seconds' => 'integer',
            'started_at' => 'datetime',
            'timeout_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function logs(): HasMany
    {
        return $this->hasMany(TaskRunLog::class, 'task_run_id', 'id')
            ->orderBy('id');
    }
}

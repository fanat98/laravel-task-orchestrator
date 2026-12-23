<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Malsa\TaskOrchestrator\Jobs\QueueHeartbeatJob;

/**
 * Reads per-queue job counts from database queue tables. Payloads are only matched with LIKE
 * inside the database; they are never loaded into PHP or decoded.
 */
final class QueueBacklogInspector
{
    private const AVAILABLE = 'is_probe = 0 AND reserved_at IS NULL AND available_at <= ?';

    private const QUEUE_COLUMN = 'queue';

    private const CONNECTIONS = 'connections';

    /**
     * Returns an entry for every given queue (backlog null when it cannot be measured) and for every
     * other queue that currently has jobs in an inspected table.
     *
     * @param  list<WorkerQueue>  $queues
     * @return array<string, array{0: WorkerQueue, 1: QueueBacklog|null}>
     */
    public function inspect(array $queues): array
    {
        $now = now()->getTimestamp();
        $entries = [];
        foreach ($queues as $queue) {
            $entries[$queue->heartbeatKey()] = [$queue, null];
        }

        foreach ($this->sources($queues) as $source) {
            $backlogs = $this->aggregate($source, $now);
            if ($backlogs !== null) {
                $entries = $this->assign($entries, $source, $backlogs);
            }
        }

        return $entries;
    }

    /**
     * Whether a heartbeat probe for the queue is still waiting or being processed.
     * Null when the queue driver cannot be inspected.
     */
    public function hasProbe(WorkerQueue $queue): ?bool
    {
        $source = $this->sourceFor($queue->connectionName());

        return $source === null ? null : rescue(
            fn (): bool => $this->table($source)
                ->where(self::QUEUE_COLUMN, $queue->name)
                ->where('payload', 'like', self::probePattern())
                ->exists(),
            null,
            false,
        );
    }

    /**
     * Probes are recognised by the displayName in the JSON payload. Each escaped backslash ("\\")
     * is matched with two single-character wildcards to stay portable across database engines.
     */
    private static function probePattern(): string
    {
        return '%"displayName":"'.str_replace('\\', '__', QueueHeartbeatJob::class).'"%';
    }

    /**
     * @param  list<WorkerQueue>  $queues
     * @return array<string, array{db: string|null, table: string, connections: list<string>}>
     */
    private function sources(array $queues): array
    {
        $connections = array_map(fn (WorkerQueue $queue): string => $queue->connectionName(), $queues);
        $connections[] = (string) config('queue.default');

        $sources = [];
        foreach (array_unique($connections) as $connection) {
            $source = $this->sourceFor($connection);
            if ($source !== null) {
                $key = $source['db'].'|'.$source['table'];
                $sources[$key] ??= $source + [self::CONNECTIONS => []];
                $sources[$key][self::CONNECTIONS][] = $connection;
            }
        }

        return $sources;
    }

    /**
     * @return array{db: string|null, table: string}|null
     */
    private function sourceFor(string $connection): ?array
    {
        $config = config("queue.connections.{$connection}");
        if (! is_array($config) || ($config['driver'] ?? null) !== 'database') {
            return null;
        }

        return ['db' => $config['connection'] ?? null, 'table' => (string) ($config['table'] ?? 'jobs')];
    }

    /**
     * @param  array{db: string|null, table: string}  $source
     */
    private function table(array $source): Builder
    {
        return DB::connection($source['db'])->table($source['table']);
    }

    /**
     * One grouped query per table, so the cost does not grow with the number of queues.
     *
     * @param  array{db: string|null, table: string}  $source
     * @return array<string, QueueBacklog>|null
     */
    private function aggregate(array $source, int $now): ?array
    {
        return rescue(function () use ($source, $now): array {
            $jobs = $this->table($source)
                ->select([self::QUEUE_COLUMN, 'reserved_at', 'available_at'])
                ->selectRaw('CASE WHEN payload LIKE ? THEN 1 ELSE 0 END AS is_probe', [self::probePattern()]);

            return DB::connection($source['db'])->query()
                ->fromSub($jobs, 'queue_jobs')
                ->select(self::QUEUE_COLUMN)
                ->selectRaw('SUM(CASE WHEN '.self::AVAILABLE.' THEN 1 ELSE 0 END) AS pending_jobs', [$now])
                ->selectRaw('MIN(CASE WHEN '.self::AVAILABLE.' THEN available_at END) AS oldest_available_at', [$now])
                ->selectRaw('SUM(CASE WHEN is_probe = 0 AND reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) AS delayed_jobs', [$now])
                ->selectRaw('SUM(CASE WHEN is_probe = 0 AND reserved_at IS NOT NULL THEN 1 ELSE 0 END) AS reserved_jobs')
                ->selectRaw('SUM(is_probe) AS heartbeat_jobs')
                ->groupBy(self::QUEUE_COLUMN)
                ->get()
                ->mapWithKeys(fn (object $row): array => [(string) $row->queue => QueueBacklog::fromRow($row, $now)])
                ->all();
        }, null, false);
    }

    /**
     * @param  array<string, array{0: WorkerQueue, 1: QueueBacklog|null}>  $entries
     * @param  array{connections: list<string>}  $source
     * @param  array<string, QueueBacklog>  $backlogs
     * @return array<string, array{0: WorkerQueue, 1: QueueBacklog|null}>
     */
    private function assign(array $entries, array $source, array $backlogs): array
    {
        $matched = [];
        foreach ($entries as $key => [$queue]) {
            if (in_array($queue->connectionName(), $source[self::CONNECTIONS], true)) {
                $entries[$key] = [$queue, $backlogs[$queue->name] ?? new QueueBacklog];
                $matched[$queue->name] = true;
            }
        }

        foreach (array_diff_key($backlogs, $matched) as $name => $backlog) {
            $queue = new WorkerQueue((string) $name, $source[self::CONNECTIONS][0]);
            // Leftover probes alone do not make a queue worth reporting.
            if ($backlog->pendingJobs + $backlog->delayedJobs + $backlog->reservedJobs > 0) {
                $entries[$queue->heartbeatKey()] ??= [$queue, $backlog];
            }
        }

        return $entries;
    }
}

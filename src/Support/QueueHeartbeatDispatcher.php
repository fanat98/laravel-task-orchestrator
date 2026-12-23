<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Malsa\TaskOrchestrator\Jobs\QueueHeartbeatJob;

/**
 * Scheduled every minute per queue. Dispatches a heartbeat probe only when none is outstanding,
 * so a busy or stopped worker never accumulates probes.
 */
final readonly class QueueHeartbeatDispatcher
{
    private const MUTEX = 'task_orchestrator.queue_heartbeat_dispatch';

    private const MUTEX_SECONDS = 30;

    public function __construct(public WorkerQueue $queue) {}

    public function __invoke(QueueBacklogInspector $backlog): void
    {
        // Serialises concurrent schedulers (several pods or servers) for this queue.
        Cache::lock($this->queue->cacheKey(self::MUTEX), self::MUTEX_SECONDS)
            ->get(fn () => $this->dispatch($backlog));
    }

    private function dispatch(QueueBacklogInspector $backlog): void
    {
        $probeExists = $backlog->hasProbe($this->queue);
        if ($probeExists === true) {
            return;
        }

        $job = (new QueueHeartbeatJob)->onConnection($this->queue->connection)->onQueue($this->queue->name);
        if ($probeExists === false) {
            // No probe is waiting, so a remaining unique lock belongs to a lost or already finished probe.
            (new UniqueLock(Cache::store()))->release($job);
        }

        // Other drivers cannot be inspected: the unique lock of the probe prevents duplicates there.
        dispatch($job);
    }
}

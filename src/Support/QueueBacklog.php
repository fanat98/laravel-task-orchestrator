<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Support;

/**
 * Job counts of one queue in a database queue table. Heartbeat probes are counted separately
 * and never included in the pending, delayed or reserved counts.
 */
final readonly class QueueBacklog
{
    public function __construct(
        public int $pendingJobs = 0,
        public ?int $oldestPendingAgeSeconds = null,
        public int $delayedJobs = 0,
        public int $reservedJobs = 0,
        public int $heartbeatJobs = 0,
    ) {}

    public static function fromRow(object $row, int $now): self
    {
        $oldest = $row->oldest_available_at;

        return new self(
            pendingJobs: (int) $row->pending_jobs,
            oldestPendingAgeSeconds: is_numeric($oldest) ? max(0, $now - (int) $oldest) : null,
            delayedJobs: (int) $row->delayed_jobs,
            reservedJobs: (int) $row->reserved_jobs,
            heartbeatJobs: (int) $row->heartbeat_jobs,
        );
    }
}

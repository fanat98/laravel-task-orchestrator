<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A regular application job that is not part of the Task Orchestrator.
 */
final class BusinessJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public ?int $timeout = null) {}

    public function handle(): void
    {
        // Nothing to do: the tests only need a job of another class in the queue.
    }
}

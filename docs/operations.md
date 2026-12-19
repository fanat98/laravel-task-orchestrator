# Operations

This guide covers the runtime pieces Laravel Task Orchestrator needs in a real application: Laravel's scheduler, queue workers, health checks and stale run recovery.

## Scheduler

Task Orchestrator registers discovered schedules with Laravel's scheduler. A task is scheduled when its discovery entry includes a cron expression:

```php
'reports:send-daily' => [
    'name' => 'send-daily-reports',
    'label' => 'Send daily reports',
    'schedule' => [
        'expression' => '0 8 * * *',
        'human' => 'Daily at 08:00',
    ],
],
```

For local development, run:

```bash
php artisan schedule:work
```

For production, run Laravel's scheduler every minute:

```cron
* * * * * cd /path/to/application && php artisan schedule:run >> /dev/null 2>&1
```

The package also registers internal scheduled tasks for scheduler heartbeat, queue heartbeat and stale run recovery.

## Queue Workers

Task runs are executed through Laravel queues. Start a worker for the queues used by your tasks:

```bash
php artisan queue:work
```

If a task uses a custom queue, include it in the worker:

```bash
php artisan queue:work --queue=imports,default
```

In production, manage queue workers with Supervisor, systemd, Laravel Horizon or your hosting platform.

With `--queue=imports,default`, one long import can delay `default` probes. An active import does not prove that `default` is being served. Use separate workers for long imports and time-sensitive jobs. Keep task timeouts at or below the worker timeout and the worker timeout below the queue's `retry_after` to avoid redelivery during execution.

## Deploying queue-specific heartbeats

1. Run `php artisan migrate` from the new release against the orchestrator database before switching traffic. The nullable `task_runs.queue` and `queue_connection` columns keep existing rows readable. A null queue means an older run with unknown routing; a null connection denotes the default connection.
2. Check published config for an explicit 60-second worker limit. Use a shared cache and the same queue configuration in the scheduler, workers and dashboard. Refresh cached configuration and restart workers before switching the scheduler.
3. Switch the scheduler away from critical cron times. Allow at least one minute for workers to process probes, then check `health.queue_worker.queues` in the dashboard response. A cold queue has no heartbeat until its first job runs. The new scheduler deliberately ignores the legacy global key.

For rollback, switch the scheduler and application back and restart workers. New workers still update the legacy key for older schedulers. Leave the additive columns in place until all new processes have stopped. Reversing the migration removes routing history, not the runs themselves.

## Queue And Scheduler Health

The dashboard shows three operational health signals:

- queue state: `healthy`, `busy` or `stuck`
- scheduler state: `running` or `down`
- queue worker state: `running` or `down`

Queue state is based on pending jobs and `health.queue_stuck_threshold_seconds`.

Scheduler state is based on the heartbeat written by `task-orchestrator:record-scheduler-heartbeat`.

The scheduler probes each queue and connection used by registered tasks every minute. Each probe has its own uniqueness lock. On the default connection the cache key is `task_orchestrator.queue_worker_heartbeat.{queue}`. Task jobs refresh the same key when they start and finish. The dashboard reports `down` if any monitored queue is down; scheduled starts check only the queues in their task chain.

| Heartbeat | Running task on the same queue and connection | Scheduled start |
| --- | --- | --- |
| Age at or below the [limit](configuration.md#healthqueue_workerheartbeat_max_age_seconds) | Not required | Dispatch |
| Stale, missing or invalid | `timeout_at` in the future | Dispatch and wait in the queue |
| Stale, missing or invalid | None, no deadline or deadline reached | Skip |

A skip writes a failed run and logs a warning even though the scheduler callback returns success. Check `heartbeat_age_seconds` (null if missing or invalid) and `heartbeat_max_age_seconds`. The task is attempted again only at its next regular schedule time.

## Stale Run Recovery

Queued or running runs can become stale if a worker dies, the process is killed or a task never finishes. The recovery command marks stale runs as failed:

```bash
php artisan task-orchestrator:recover-stale-runs
```

A crash during a long run can look like a busy worker until `timeout_at`. At that instant the run no longer counts as evidence of liveness. Automatic recovery runs every ten minutes. It defers expiring queued runs while a task on the same queue and connection is still within its deadline. The explicit `--minutes` override bypasses this protection.

Timeouts are resolved in this order:

- explicit `--minutes=` command option
- timeout stored on the run
- task-level `timeout_minutes`
- global `stale_run_default_minutes`

You can run recovery manually during an incident:

```bash
php artisan task-orchestrator:recover-stale-runs --minutes=30
```

## Troubleshooting

### Scheduled tasks are not starting

Check that Laravel's scheduler is running and that the task has a valid `schedule.expression` in the discovery file.

### Runs stay queued

Check that a queue worker is running for the queue configured on the task. A task using `queue => imports` needs a worker listening to `imports`.

### Queue worker health is down

Check whether workers are actually processing jobs and whether the application cache is writable. Heartbeat state is stored in cache.

### Scheduler health is down

Check the production cron entry or local `schedule:work` process. The scheduler heartbeat must be refreshed every minute.

### Downstream tasks do not run

Check that upstream dependencies finished with a successful status and that `depends_on` references task names, not command names.

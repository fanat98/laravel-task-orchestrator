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

With `--queue=imports,default`, one long import blocks `default` as well: the worker runs one job at a time. The package records such long jobs for every queue the worker serves (see [long-running jobs](#long-running-tasks-and-jobs)), so `default` is shown as `busy` instead of `down`, but its jobs still wait. Use separate workers for long imports and time-sensitive jobs. Keep task timeouts at or below the worker timeout and the worker timeout below the queue's `retry_after` to avoid redelivery during execution.

### Kubernetes and multiple workers

* Run the scheduler (`schedule:work` or a cron job calling `schedule:run`) and the workers in separate pods. All of them, and the dashboard, need the same cache store and queue configuration. The database cache and database queue are supported.
* Several scheduler replicas are safe: probe dispatch is serialized with a short cache lock per queue and connection, and the jobs table is checked before a probe is queued.
* Any number of workers may serve the same queue. Running tasks are reported individually, the heartbeat is shared per queue and connection.
* Prefer one deployment per queue group (for example `--queue=imports` and `--queue=default`). Mixed workers are supported, but a long job delays every queue of that worker.
* No shell, extra PHP extension or writable filesystem is required at runtime: probes, recovery and heartbeats run as in-process scheduler callbacks and queue event listeners.

## Deploying queue-specific heartbeats

1. Run `php artisan migrate` from the new release against the orchestrator database before switching traffic. The nullable `task_runs.queue` and `queue_connection` columns keep existing rows readable. A null queue means an older run with unknown routing; a null connection denotes the default connection.
2. Check published config for an explicit 60-second worker limit. Use a shared cache and the same queue configuration in the scheduler, workers and dashboard. Refresh cached configuration and restart workers before switching the scheduler.
3. Switch the scheduler away from critical cron times. Allow at least one minute for workers to process probes, then check `health.queue_worker.queues` in the dashboard response. A cold queue has no heartbeat until its first job runs. The new scheduler deliberately ignores the legacy global key.

For rollback, switch the scheduler and application back and restart workers. New workers still update the legacy key for older schedulers. Leave the additive columns in place until all new processes have stopped. Reversing the migration removes routing history, not the runs themselves.

## Upgrading to 1.10

No migration is needed. Deploy the new code to the scheduler, workers and dashboard and restart the workers, so that they register the occupancy listener. Heartbeat probes that older releases queued behind a long job remain in the queue until a worker processes them; they are no longer counted as pending jobs and no new probe is added while one is outstanding. The dashboard API keeps all 1.9 keys and adds `health.queues`.

## Queue And Scheduler Health

The dashboard evaluates every queue and connection separately and shows one card per queue:

- queue name, connection and state with a short reason
- worker status, last heartbeat and its age
- running and queued tasks, with the current task, its runtime, timeout and remaining time
- pending jobs and the age of the oldest pending job; reserved, delayed jobs and waiting heartbeat probes are listed separately

The overall status is the worst severity of all queues and the scheduler. The headline names the most severe queue, so it never contradicts the overall status. A healthy `default` queue cannot hide a failed `imports` queue.

Scheduler state is based on the heartbeat written by `task-orchestrator:record-scheduler-heartbeat`.

### Queue health states

Queue metrics count only **available business jobs**: probes are recognised by their job name, delayed jobs (`available_at` in the future) and reserved jobs are excluded. Rules are applied in this order:

| State | Severity | When |
| --- | --- | --- |
| `stuck` | critical | A running task exceeded its `timeout_at` and the heartbeat is stale: the worker appears to be hung or crashed. |
| `stuck` | warning | A running task exceeded its `timeout_at`, but the worker still answers probes. Stale run recovery will mark the run as failed. |
| `busy` | healthy | A task on this queue runs within its `timeout_at`, or a worker serving this queue reported a long job. Waiting jobs and a stale heartbeat are expected. |
| `backlog` | warning | The heartbeat is fresh, but the oldest available job waits longer than `queue_stuck_threshold_seconds`: the worker is alive, but not keeping up or jobs are blocked. |
| `busy` | healthy | The heartbeat is fresh and jobs are waiting for less than the threshold. |
| `healthy` | healthy | The heartbeat is fresh and no jobs are waiting. |
| `down` | critical | The heartbeat is stale or missing, nothing explains it and business jobs are waiting. |
| `down` | warning | The heartbeat is stale or missing and no jobs are waiting. |

Queues that have jobs but no registered task are shown as well. Their worker cannot be verified, so they reach `backlog` (warning) at most.

For backward compatibility, `health.queue.status` stays `healthy`, `busy` or `stuck` (`stuck` when any queue is critical) and `health.queue_worker.status` stays `running` or `down`. A busy queue keeps the overall status `healthy`.

Job counts are read from database queue tables with one grouped query per table; payloads are matched with `LIKE` in the database and never loaded into PHP. For other drivers (Redis, SQS, ...) job counts are shown as unavailable and queued task runs are used instead.

### Long-running tasks and jobs

A worker processes one job at a time, so it cannot answer heartbeat probes while it runs a long task. This is not a failure:

* A running task within its `timeout_at` counts as worker activity for its queue and connection.
* Workers record jobs whose explicit `timeout` exceeds `heartbeat_max_age_seconds` in the cache for **every** queue they serve until the job ends. Give long-running jobs outside the orchestrator a `$timeout`, otherwise their queue may show `down` while they run.
* A fresh heartbeat takes precedence over such cache records, because a crashed worker may leave one behind.
* While the worker is occupied, the outstanding probe keeps its uniqueness lock until the latest known deadline. The scheduler does not queue additional probes.

If the worker crashes during a long task, the queue stays `busy` until the task's `timeout_at`, then becomes `stuck` (critical). Stale run recovery marks the run as failed and a restarted worker answers the waiting probe. If the probe is lost, for example because its row was deleted, the scheduler detects the missing job, releases the leftover lock and dispatches a new probe.

### Heartbeat probes

The scheduler checks each queue and connection used by registered tasks every minute and dispatches a probe only if none is waiting or running. On the default connection the cache key is `task_orchestrator.queue_worker_heartbeat.{queue}`. Task jobs refresh the same key when they start and finish. Scheduled starts check only the queues in their task chain.

| Heartbeat | Running task or long job on the same queue and connection | Scheduled start |
| --- | --- | --- |
| Age at or below the [limit](configuration.md#healthqueue_workerheartbeat_max_age_seconds) | Not required | Dispatch |
| Stale, missing or invalid | Task with `timeout_at` in the future, or a recorded long job | Dispatch and wait in the queue |
| Stale, missing or invalid | None, no deadline or deadline reached | Skip |

A skip writes a failed run and logs a warning even though the scheduler callback returns success. Check `heartbeat_age_seconds` (null if missing or invalid) and `heartbeat_max_age_seconds`. The task is attempted again only at its next regular schedule time.

## Stale Run Recovery

Queued or running runs can become stale if a worker dies, the process is killed or a task never finishes. The recovery command marks stale runs as failed:

```bash
php artisan task-orchestrator:recover-stale-runs
```

A crash during a long run can look like a busy worker until `timeout_at`. At that instant the run no longer counts as evidence of liveness. Automatic recovery runs every ten minutes. It defers expiring queued runs while a task on the same queue and connection is still within its deadline, or while a worker serving that queue reports a long job. The explicit `--minutes` override bypasses this protection.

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

Check whether workers are actually processing jobs and whether the application cache is writable. Heartbeat state is stored in cache. The queue card names the reason: a missing heartbeat, a stale heartbeat with waiting jobs, or a task that exceeded its timeout.

### A queue shows backlog

The worker answers probes, but business jobs wait longer than `queue_stuck_threshold_seconds`, so the worker does not keep up. Add workers for the queue or move slow jobs to their own queue.

### Scheduler health is down

Check the production cron entry or local `schedule:work` process. The scheduler heartbeat must be refreshed every minute.

### Downstream tasks do not run

Check that upstream dependencies finished with a successful status and that `depends_on` references task names, not command names.

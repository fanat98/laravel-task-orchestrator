<?php

declare(strict_types=1);

namespace Malsa\TaskOrchestrator;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\ServiceProvider;
use Malsa\TaskOrchestrator\Actions\ExecuteTaskRunAction;
use Malsa\TaskOrchestrator\Actions\NotificationEvaluationAction;
use Malsa\TaskOrchestrator\Actions\RetryTaskRunAction;
use Malsa\TaskOrchestrator\Actions\StartDownstreamTasksAction;
use Malsa\TaskOrchestrator\Actions\StartTaskAction;
use Malsa\TaskOrchestrator\Actions\StartTaskChainAction;
use Malsa\TaskOrchestrator\Console\Commands\RecordSchedulerHeartbeatCommand;
use Malsa\TaskOrchestrator\Console\Commands\RecoverStaleTaskRunsCommand;
use Malsa\TaskOrchestrator\Console\Commands\RunScheduledTaskCommand;
use Malsa\TaskOrchestrator\Contracts\TaskRegistry;
use Malsa\TaskOrchestrator\Http\Middleware\AuthorizeTaskOrchestrator;
use Malsa\TaskOrchestrator\Listeners\RecordQueueWorkerOccupancy;
use Malsa\TaskOrchestrator\Registry\InMemoryTaskRegistry;
use Malsa\TaskOrchestrator\Support\CommandDiscoveryRegistrar;
use Malsa\TaskOrchestrator\Support\CurrentTaskRunStore;
use Malsa\TaskOrchestrator\Support\DiscoveredScheduleRegistrar;
use Malsa\TaskOrchestrator\Support\DiscoveredTaskDefinitionFactory;
use Malsa\TaskOrchestrator\Support\ExecutionBlockingGuard;
use Malsa\TaskOrchestrator\Support\HealthStateCalculator;
use Malsa\TaskOrchestrator\Support\NotificationConfigResolver;
use Malsa\TaskOrchestrator\Support\QueueHeartbeatDispatcher;
use Malsa\TaskOrchestrator\Support\RecoveryDetector;
use Malsa\TaskOrchestrator\Support\ScheduledArtisanCallback;
use Malsa\TaskOrchestrator\Support\SystemHealthInspector;
use Malsa\TaskOrchestrator\Support\TaskDependencyCompletionGuard;
use Malsa\TaskOrchestrator\Support\TaskDependencyResolver;
use Malsa\TaskOrchestrator\Support\TaskDependencyValidator;
use Malsa\TaskOrchestrator\Support\TaskDownstreamResolver;
use Malsa\TaskOrchestrator\Support\TaskOrchestratorManager;
use Malsa\TaskOrchestrator\Support\TaskProgressUpdater;
use Malsa\TaskOrchestrator\Support\TaskScheduleCalculator;
use Malsa\TaskOrchestrator\Support\TaskStartBlockingEvaluator;
use Malsa\TaskOrchestrator\Support\WorkerQueue;
use Psr\Log\LoggerInterface;

final class TaskOrchestratorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/task-orchestrator.php',
            'task-orchestrator'
        );

        $this->app->singleton(TaskRegistry::class, InMemoryTaskRegistry::class);

        $this->app->singleton(TaskOrchestratorManager::class, function ($app): TaskOrchestratorManager {
            return new TaskOrchestratorManager(
                $app->make(TaskRegistry::class)
            );
        });

        $this->app->singleton(StartTaskAction::class, function ($app): StartTaskAction {
            return new StartTaskAction(
                $app->make(TaskOrchestratorManager::class),
                $app->make(ExecutionBlockingGuard::class)
            );
        });

        $this->app->singleton(TaskStartBlockingEvaluator::class, function (): TaskStartBlockingEvaluator {
            return new TaskStartBlockingEvaluator;
        });

        $this->app->singleton(ExecutionBlockingGuard::class, function ($app): ExecutionBlockingGuard {
            return new ExecutionBlockingGuard(
                $app->make(TaskStartBlockingEvaluator::class)
            );
        });

        $this->app->singleton(RetryTaskRunAction::class, function ($app): RetryTaskRunAction {
            return new RetryTaskRunAction(
                $app->make(StartTaskAction::class)
            );
        });

        $this->app->singleton(DiscoveredTaskDefinitionFactory::class, function (): DiscoveredTaskDefinitionFactory {
            return new DiscoveredTaskDefinitionFactory;
        });

        $this->app->singleton(CommandDiscoveryRegistrar::class, function ($app): CommandDiscoveryRegistrar {
            return new CommandDiscoveryRegistrar(
                $app->make(TaskOrchestratorManager::class),
                $app->make(DiscoveredTaskDefinitionFactory::class)
            );
        });

        $this->app->singleton(ExecuteTaskRunAction::class, function ($app): ExecuteTaskRunAction {
            return new ExecuteTaskRunAction(
                $app->make(Kernel::class),
                $app->make(CurrentTaskRunStore::class),
                $app->make(StartDownstreamTasksAction::class),
                $app->bound('mail.manager') ? $app->make(NotificationEvaluationAction::class) : null,
            );
        });

        $this->app->singleton(CurrentTaskRunStore::class, function (): CurrentTaskRunStore {
            return new CurrentTaskRunStore;
        });

        $this->app->singleton(TaskProgressUpdater::class, function ($app): TaskProgressUpdater {
            return new TaskProgressUpdater(
                $app->make(CurrentTaskRunStore::class)
            );
        });

        $this->app->singleton('task-orchestrator.progress', function ($app): TaskProgressUpdater {
            return $app->make(TaskProgressUpdater::class);
        });

        $this->app->singleton(SystemHealthInspector::class);

        // Remembers the queues of the current worker process between queue events.
        $this->app->singleton(RecordQueueWorkerOccupancy::class);

        $this->app->singleton(HealthStateCalculator::class, function (): HealthStateCalculator {
            return new HealthStateCalculator;
        });

        $this->app->singleton(TaskScheduleCalculator::class, function (): TaskScheduleCalculator {
            return new TaskScheduleCalculator;
        });

        $this->app->singleton(DiscoveredScheduleRegistrar::class, function () {
            return new DiscoveredScheduleRegistrar;
        });

        $this->app->singleton(TaskDependencyResolver::class, function ($app): TaskDependencyResolver {
            return new TaskDependencyResolver(
                $app->make(TaskOrchestratorManager::class)
            );
        });

        $this->app->singleton(StartTaskChainAction::class, function ($app): StartTaskChainAction {
            return new StartTaskChainAction(
                $app->make(TaskDependencyResolver::class),
                $app->make(StartTaskAction::class),
            );
        });

        $this->app->singleton(TaskDownstreamResolver::class, function ($app): TaskDownstreamResolver {
            return new TaskDownstreamResolver(
                $app->make(TaskOrchestratorManager::class)
            );
        });

        $this->app->singleton(StartDownstreamTasksAction::class, function ($app): StartDownstreamTasksAction {
            return new StartDownstreamTasksAction(
                $app->make(TaskDownstreamResolver::class),
                $app->make(TaskDependencyCompletionGuard::class),
                $app->make(StartTaskAction::class),
            );
        });

        $this->app->singleton(TaskDependencyCompletionGuard::class, function (): TaskDependencyCompletionGuard {
            return new TaskDependencyCompletionGuard;
        });

        // Register notification services — these have no hard dependency on mail.
        // The ExecuteTaskRunAction checks mail.manager availability at resolution time
        // and injects null if mail is not available, ensuring graceful degradation.
        $this->app->singleton(NotificationConfigResolver::class, function ($app): NotificationConfigResolver {
            return new NotificationConfigResolver(
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->singleton(RecoveryDetector::class, function (): RecoveryDetector {
            return new RecoveryDetector;
        });

        $this->app->singleton(NotificationEvaluationAction::class, function ($app): NotificationEvaluationAction {
            return new NotificationEvaluationAction(
                $app->make(NotificationConfigResolver::class),
                $app->make(RecoveryDetector::class),
                $app->make(LoggerInterface::class),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/task-orchestrator.php' => config_path('task-orchestrator.php'),
        ], 'task-orchestrator-config');

        $this->publishes([
            __DIR__.'/../public/build' => public_path('vendor/task-orchestrator/build'),
        ], 'task-orchestrator-assets');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/task-orchestrator'),
        ], 'task-orchestrator-views');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'task-orchestrator');

        $this->app['router']->aliasMiddleware(
            'task-orchestrator.auth',
            AuthorizeTaskOrchestrator::class
        );

        $this->registerDiscoveredCommands();
        $this->registerRoutes();
        $this->registerWorkerListeners();

        if ($this->app->runningInConsole()) {
            $this->commands([
                RunScheduledTaskCommand::class,
                RecoverStaleTaskRunsCommand::class,
                RecordSchedulerHeartbeatCommand::class,
            ]);
        }

        $this->app->booted(function () {
            if (! $this->app->runningInConsole()) {
                return;
            }

            $this->app->afterResolving(
                Schedule::class,
                function (Schedule $schedule) {
                    $tasks = $this->app->make(TaskOrchestratorManager::class);
                    $registrar = $this->app->make(DiscoveredScheduleRegistrar::class);

                    $registrar->register($schedule, $tasks);

                    // In-process callbacks instead of Schedule::command(): no shell is required.
                    $schedule->call(new ScheduledArtisanCallback('task-orchestrator:recover-stale-runs'))
                        ->name('task-orchestrator:recover-stale-runs')
                        ->everyTenMinutes()
                        ->withoutOverlapping();

                    $schedule->call(new ScheduledArtisanCallback('task-orchestrator:record-scheduler-heartbeat'))
                        ->name('task-orchestrator:record-scheduler-heartbeat')
                        ->everyMinute();

                    foreach (WorkerQueue::forTasks($tasks->all()) as $queue) {
                        // Dispatches a probe only when none is outstanding for this queue.
                        $schedule->call(new QueueHeartbeatDispatcher($queue))
                            ->name($queue->heartbeatKey())
                            ->everyMinute();
                    }
                }
            );
        });

        $this->app->singleton(TaskDependencyValidator::class, function (): TaskDependencyValidator {
            return new TaskDependencyValidator;
        });

    }

    protected function registerRoutes(): void
    {
        $middleware = config('task-orchestrator.middleware', ['web']);

        $middleware[] = 'task-orchestrator.auth';

        $this->app['router']
            ->middleware($middleware)
            ->prefix(config('task-orchestrator.route_prefix', 'task-orchestrator'))
            ->as('task-orchestrator.')
            ->group(__DIR__.'/../routes/web.php');
    }

    private function registerWorkerListeners(): void
    {
        $events = $this->app['events'];
        $events->listen(Looping::class, [RecordQueueWorkerOccupancy::class, 'looping']);
        $events->listen(JobProcessing::class, [RecordQueueWorkerOccupancy::class, 'processing']);
        foreach ([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class] as $event) {
            $events->listen($event, [RecordQueueWorkerOccupancy::class, 'finished']);
        }
    }

    /**
     * @throws BindingResolutionException
     */
    private function registerDiscoveredCommands(): void
    {
        $discoveryFile = config('task-orchestrator.discovery_path');

        if (! is_string($discoveryFile) || ! is_file($discoveryFile)) {
            return;
        }

        $config = require $discoveryFile;

        if (! is_array($config)) {
            return;
        }

        $commands = $config['commands'] ?? [];

        if (! is_array($commands) || $commands === []) {
            return;
        }

        $this->app->make(CommandDiscoveryRegistrar::class)
            ->register($commands);

        try {
            $this->app->make(TaskDependencyValidator::class)
                ->validate(
                    $this->app->make(TaskOrchestratorManager::class)->all()
                );
        } catch (\Throwable $exception) {
            if (config('task-orchestrator.fail_on_invalid_dependencies', false)) {
                throw $exception;
            }

            report($exception);
        }
    }
}

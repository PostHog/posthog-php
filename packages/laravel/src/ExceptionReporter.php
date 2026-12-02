<?php

namespace PostHog\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Queue\MaxAttemptsExceededException;
use PostHog\Laravel\Delivery\DeliveryFailed;
use PostHog\Laravel\Jobs\DeliverEvents;
use Throwable;
use WeakMap;

/** @internal */
final class ExceptionReporter
{
    private WeakMap $snapshots;
    private WeakMap $reported;

    public function __construct(private Container $app)
    {
        $this->snapshots = new WeakMap();
        $this->reported = new WeakMap();
    }

    public function ignore(Throwable $exception): void
    {
        $this->reported[$exception] = true;
    }

    public function rememberContext(Throwable $exception): void
    {
        $snapshot = $this->snapshots[$exception] ?? ['data' => $this->app->make(Context::class)->snapshot()];
        // A failure seen while PostHog was disabled stays unreported after its scope restores the caller.
        $snapshot['disabled'] = ($snapshot['disabled'] ?? false) || !$this->app->make(PostHog::class)->enabled();
        $this->snapshots[$exception] = $snapshot;
    }

    public function remember(Throwable $exception, string $mechanism, ?string $source = null): void
    {
        $this->rememberContext($exception);
        $snapshot = $this->snapshots[$exception];
        $snapshot['options'] ??= ['handled' => false, 'mechanism' => $mechanism];
        if ($source !== null) {
            $snapshot['options']['source'] ??= $source;
        }
        $this->snapshots[$exception] = $snapshot;
    }

    private function reportOptions(): array
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            $method = $frame['function'] ?? '';
            // Laravel's routing pipeline consumes failures before outer middleware can catch them.
            if (
                ($method === 'handleException' && is_a($class, \Illuminate\Routing\Pipeline::class, true))
                || ($method === 'reportException' && is_a($class, \Illuminate\Foundation\Http\Kernel::class, true))
            ) {
                return ['handled' => false, 'mechanism' => 'middleware'];
            }
            if (
                ($method === 'reportException' && is_a($class, \Illuminate\Foundation\Console\Kernel::class, true))
                || ($method === 'handle' && is_a($class, 'Laravel\\Octane\\Listeners\\ReportException', true))
            ) {
                return ['handled' => false, 'mechanism' => 'runtime'];
            }
        }
        return ['handled' => true, 'mechanism' => 'generic'];
    }

    public function report(Throwable $exception, ?string $source = null): void
    {
        if (
            $exception instanceof DeliveryFailed || isset($this->reported[$exception])
            || ($exception instanceof MaxAttemptsExceededException
                && $exception->job?->resolveQueuedJobClass() === DeliverEvents::class)
            || !$this->app['config']->get('posthog.capture_exceptions', true)
        ) {
            return;
        }
        $this->reported[$exception] = true;
        $snapshot = $this->snapshots[$exception] ?? ['data' => $this->app->make(Context::class)->snapshot()];
        if ($snapshot['disabled'] ?? false) {
            return;
        }
        $options = $snapshot['options'] ?? $this->reportOptions();
        if ($source !== null) {
            $options['source'] ??= $source;
        }
        $manager = $this->app->make(PostHog::class);
        try {
            $manager->withContext(
                $snapshot['data'],
                fn () => $manager->captureException($exception, options: $options),
                ['fresh' => true],
            );
        } catch (Throwable) {
            // Reporting must never replace the application's original failure.
        }
    }
}

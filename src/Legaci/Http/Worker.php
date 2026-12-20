<?php

namespace Legaci\Http;

use Closure;
use Legaci\Core\Application;
use Legaci\Telemetry\Telemetry;
use RuntimeException;

/**
 * Serves requests from a booted application in a FrankenPHP worker. By
 * default the app boots once and stays in memory, and the HTTP kernel clears
 * each request's state when it finishes. In fresh-app mode the worker boots a
 * new app after every request instead, so no object outlives a request.
 */
final class Worker
{
    /**
     * @param  Closure(): Application  $boot  Builds the application, usually by requiring bootstrap/app.php.
     * @param  int  $maxRequests  Restart the worker after this many requests,
     *                            to contain slow memory leaks. 0 means never.
     * @param  bool  $freshApp  Boot a new application after every request.
     */
    public function __construct(
        private Closure $boot,
        private int $maxRequests = 0,
        private bool $freshApp = false,
    ) {
    }

    /**
     * True when this script runs as a FrankenPHP worker.
     */
    public static function detected(): bool
    {
        return function_exists('frankenphp_handle_request') && ! empty($_SERVER['FRANKENPHP_WORKER']);
    }

    public function run(): void
    {
        if (! function_exists('frankenphp_handle_request')) {
            throw new RuntimeException('Worker mode needs FrankenPHP.');
        }

        $app = ($this->boot)();
        $handler = function () use (&$app) {
            $app->handleRequest(Request::capture());
        };
        // PHP's OpenTelemetry SDK exports metrics only when the process ends,
        // which a worker rarely does, so export them on the SDK's interval.
        $metrics = $app->make(Telemetry::class)->metrics;
        $flushEvery = (int) ($_SERVER['OTEL_METRIC_EXPORT_INTERVAL'] ?? getenv('OTEL_METRIC_EXPORT_INTERVAL') ?: 60000) * 1_000_000;
        $nextFlush = hrtime(true) + $flushEvery;

        for ($handled = 0; $this->maxRequests === 0 || $handled < $this->maxRequests; $handled++) {
            $keepRunning = \frankenphp_handle_request($handler);

            // After the response is sent, so no client waits on the export.
            if ($metrics && hrtime(true) >= $nextFlush) {
                $app->make(Telemetry::class)->flushMetrics();
                $nextFlush = hrtime(true) + $flushEvery;
            }

            if ($this->freshApp) {
                // Boot the next request's app now, while no client is waiting.
                $app = ($this->boot)();
                gc_collect_cycles();
            } elseif (($gc = gc_status())['roots'] >= $gc['threshold'] / 2) {
                // Collect cycles between requests, before PHP does it in the middle of one.
                gc_collect_cycles();
            }

            memory_reset_peak_usage();

            if (! $keepRunning) {
                break;
            }
        }
    }
}

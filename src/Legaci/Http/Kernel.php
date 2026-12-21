<?php

namespace Legaci\Http;

use Legaci\Auth\Auth;
use Legaci\Core\Application;
use Legaci\Core\Exceptions\Handler;
use Legaci\Pipeline\Pipeline;
use Legaci\Routing\Route;
use Legaci\Routing\Router;
use Legaci\Telemetry\Telemetry;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Legaci\Routing\ApiVersions;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class Kernel
{
    public function __construct(
        protected Application $app,
        protected Router $router,
        protected Middleware $middleware,
        protected Telemetry $telemetry,
    ) {
    }

    /** Whether the last response was a stream that hasn't finished sending */
    private bool $unsentStream = false;

    /**
     * Turn a request into a response: bootstrap the app (once), run global
     * middleware, dispatch to the router, and render any exception as a
     * response. Afterwards the app forgets this request's state, so the same
     * kernel can serve many requests in a long-running worker.
     */
    public function handle(Request $request): Response
    {
        return $this->telemetry->on ? $this->observed($request) : $this->respond($request);
    }

    /**
     * Handle the request inside a server span, when tracing is on, and
     * record its duration, when metrics are on. The span continues the
     * caller's trace from its traceparent header and is the active span, so
     * queries and other work inside nest under it. Its scope is detached
     * however the request ends, so the next request in a worker starts with
     * no span.
     */
    protected function observed(Request $request): Response
    {
        $started = hrtime(true);
        // OpenTelemetry names a span with no known method "HTTP".
        $method = $request->getMethod() ?: 'HTTP';
        $span = $this->telemetry->tracing ? $this->telemetry->start($method, SpanKind::KIND_SERVER, [
            'http.request.method' => $method,
            'url.path' => $request->getPathInfo(),
            'url.scheme' => $request->getScheme(),
            'server.address' => $request->getHost(),
            'user_agent.original' => $request->headers->get('User-Agent'),
        ], $this->telemetry->extract($request->headers->all())) : null;
        $scope = $span?->activate();

        try {
            $response = $this->respond($request);
            $status = $response->getStatusCode();
            $route = $request->attributes->get('_legaci_route');
            // Requests that match no route stay out of http.route, so stray paths can't flood the metrics.
            $attributes = ['http.request.method' => $method, 'url.scheme' => $request->getScheme(), 'http.response.status_code' => $status]
                + ($route instanceof Route ? ['http.route' => $route->uri] : [])
                + ($status >= 500 ? ['error.type' => (string) $status] : []);

            if ($span !== null) {
                if ($route instanceof Route) {
                    $span->updateName("$method {$route->uri}")->setAttribute('legaci.route.name', $route->getName());
                }

                $span->setAttributes($attributes);

                if ($status >= 500) {
                    $span->setStatus(StatusCode::STATUS_ERROR);
                }
            }

            $finish = function (?Throwable $failure = null) use ($span, $started, $attributes) {
                if ($span !== null && $failure !== null) {
                    $this->telemetry->fail($span, $failure);
                }

                $span?->end();

                if ($this->telemetry->metrics) {
                    $this->telemetry->record('http.server.request.duration', (hrtime(true) - $started) / 1e9, $attributes);
                }
            };

            if ($response instanceof EventStream) {
                // The request lasts until its last event is sent, and its work nests under its span till then.
                $response->around(function () use ($span): void {
                    $span?->activate();
                }, function (?Throwable $failure) use ($span, $finish) {
                    if ($span !== null) {
                        // Close the scope the stream's start opened.
                        Context::storage()->scope()?->detach();
                    }

                    $finish($failure);
                });
            } else {
                $finish();
            }

            return $response;
        } catch (Throwable $e) {
            $span?->end();

            throw $e;
        } finally {
            $scope?->detach();
        }
    }

    protected function respond(Request $request): Response
    {
        $started = hrtime(true);
        $streaming = false;

        // A stream that was never sent never cleared its request's state.
        if ($this->unsentStream) {
            $this->app->flushRequestState();
        }

        $this->app->instance(Request::class, $request);

        try {
            $this->app->bootstrap();
            $cors = $this->app->make(Cors::class);

            if ($cors->isPreflight($request)) {
                return $cors->preflight($request);
            }

            try {
                $response = (new Pipeline($this->app))
                    ->send($request)
                    ->through($this->middleware->getGlobal())
                    ->then(fn (Request $request) => $this->router->dispatch($request));
            } catch (Throwable $e) {
                $response = $this->renderException($request, $e);
            }

            // Errors too, so a browser on another origin can read a 401 or 422.
            $cors->decorate($request, $response);
            $this->announceDeprecation($request, $response);
            $this->answerConditionally($request, $response);

            if ($this->app->make('config')->get('logging.requests', false)) {
                $this->logRequest($request, $response, $started);
            }

            if ($response instanceof EventStream) {
                // Its generator runs as the response is sent, after this returns, and needs the request's state till it ends.
                $streaming = $this->unsentStream = true;
                $response->around(fn () => null, function () {
                    $this->unsentStream = false;
                    $this->app->flushRequestState();
                });
            }

            return $response;
        } catch (Throwable $e) {
            return $this->renderException($request, $e);
        } finally {
            if (! $streaming) {
                $this->app->flushRequestState();
            }
        }
    }

    /**
     * One info entry per request, such as "GET /notes 200 in 3.1 ms", with
     * the route and the user in its context.
     */
    protected function logRequest(Request $request, Response $response, int $started): void
    {
        $route = $request->route();

        $this->app->make(LoggerInterface::class)->info('{method} {path} {status} in {duration_ms} ms', [
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'status' => $response->getStatusCode(),
            'duration_ms' => round((hrtime(true) - $started) / 1e6, 1),
            'route' => $route?->getName() ?? $route?->uri,
            'user' => $this->app->make(Auth::class)->id(),
        ]);
    }

    /**
     * Tell clients of a deprecated route or API version so, with the
     * Deprecation (RFC 9745) and Sunset (RFC 8594) headers, and a Link to
     * what to use instead. When both are deprecated, the earlier dates win.
     */
    protected function announceDeprecation(Request $request, Response $response): void
    {
        $route = $request->route();
        $version = $route?->getVersion();
        $deprecation = $route?->getDeprecation();

        if ($version === null && $deprecation === null) {
            return;
        }

        ['deprecated' => $deprecated, 'sunset' => $sunset] = $version === null
            ? ['deprecated' => null, 'sunset' => null]
            : $this->app->make(ApiVersions::class)->lifecycle($version);

        if ($deprecation !== null) {
            $earliest = fn (?int $date, ?string $day) => $day === null ? $date : min($date ?? PHP_INT_MAX, (int) strtotime("$day UTC"));
            $deprecated = $earliest($deprecated, $deprecation['since']);
            $sunset = $earliest($sunset, $deprecation['sunset']);

            if ($deprecation['link'] !== null) {
                $response->headers->set('Link', "<{$deprecation['link']}>; rel=\"deprecation\"; type=\"text/html\"", false);
            }
        }

        if ($deprecated !== null) {
            $response->headers->set('Deprecation', "@$deprecated");
        }

        if ($sunset !== null) {
            $response->headers->set('Sunset', gmdate('D, d M Y H:i:s', $sunset).' GMT');
        }
    }

    /**
     * Give a successful GET a strong ETag from its body, and answer 304
     * without the body when If-None-Match already names it, so a client
     * re-reads only what changed.
     */
    protected function answerConditionally(Request $request, Response $response): void
    {
        if (! $request->isMethodCacheable() || $response->getStatusCode() !== 200) {
            return;
        }

        if ($response->getEtag() === null && is_string($content = $response->getContent())) {
            $this->setEtag($response, Preconditions::tagFor($content));
        }

        // Only a conditional request can be answered with a 304.
        if ($request->headers->has('If-None-Match') || $request->headers->has('If-Modified-Since')) {
            $response->isNotModified($request);
        }
    }

    /**
     * Write the ETag header as headers->set() does, without the Cache-Control
     * rebuild set() runs for it, which costs about 5 µs and can't change the
     * result: Symfony's Cache-Control never depends on the ETag.
     */
    private function setEtag(Response $response, string $etag): void
    {
        (function (string $etag): void {
            $this->headers['etag'] = [$etag];
            $this->headerNames['etag'] = 'ETag';
        })->call($response->headers, $etag);
    }

    protected function renderException(Request $request, Throwable $e): Response
    {
        $handler = $this->app->make(Handler::class);
        $handler->report($e);
        $response = $handler->render($request, $e);

        // A 4xx is the client's mistake, not a failure of this service.
        if ($this->telemetry->tracing && $response->getStatusCode() >= 500) {
            $this->telemetry->fail(Span::getCurrent(), $e);
        }

        return $response;
    }
}

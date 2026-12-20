<?php

namespace Legaci\Http;

use Legaci\Auth\Auth;
use Legaci\Core\Application;
use Legaci\Core\Exceptions\Handler;
use Legaci\Pipeline\Pipeline;
use Legaci\Routing\Router;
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
    ) {
    }

    /**
     * Turn a request into a response: bootstrap the app (once), run global
     * middleware, dispatch to the router, and render any exception as a
     * response. Afterwards the app forgets this request's state, so the same
     * kernel can serve many requests in a long-running worker.
     */
    public function handle(Request $request): Response
    {
        $started = hrtime(true);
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

            return $response;
        } catch (Throwable $e) {
            return $this->renderException($request, $e);
        } finally {
            $this->app->flushRequestState();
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
     * Tell clients of a deprecated API version so, with the Deprecation
     * (RFC 9745) and Sunset (RFC 8594) headers.
     */
    protected function announceDeprecation(Request $request, Response $response): void
    {
        if (($version = $request->route()?->getVersion()) === null) {
            return;
        }

        ['deprecated' => $deprecated, 'sunset' => $sunset] = $this->app->make(ApiVersions::class)->lifecycle($version);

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

        return $handler->render($request, $e);
    }
}

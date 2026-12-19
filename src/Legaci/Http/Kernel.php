<?php

namespace Legaci\Http;

use Legaci\Core\Application;
use Legaci\Core\Exceptions\Handler;
use Legaci\Pipeline\Pipeline;
use Legaci\Routing\Router;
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
            return $cors->decorate($request, $response);
        } catch (Throwable $e) {
            return $this->renderException($request, $e);
        } finally {
            $this->app->flushRequestState();
        }
    }

    protected function renderException(Request $request, Throwable $e): Response
    {
        $handler = $this->app->make(Handler::class);
        $handler->report($e);

        return $handler->render($request, $e);
    }
}

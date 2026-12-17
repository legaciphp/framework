<?php

namespace Legaci\Core\Exceptions;

use Legaci\Core\Application;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Http\Request;
use Legaci\Validation\ValidationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Reports and renders exceptions. Bind a subclass in a service provider to
 * customize either step.
 */
class Handler
{
    public function __construct(protected Application $app)
    {
    }

    public function report(Throwable $e): void
    {
        if ($e instanceof HttpException) {
            return;
        }

        $directory = $this->app->storagePath('logs');

        if (is_dir($directory) && is_writable($directory)) {
            $line = sprintf("[%s] %s: %s in %s:%d\n%s\n\n", date('c'), $e::class, $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
            file_put_contents($directory.'/legaci.log', $line, FILE_APPEND);
        }
    }

    /**
     * Render every error as JSON. Messages of unexpected exceptions stay
     * hidden unless app.debug is on, which also adds where it was thrown.
     */
    public function render(Request $request, Throwable $e): JsonResponse
    {
        $isHttp = $e instanceof HttpException;
        $status = $isHttp ? $e->getStatusCode() : 500;
        $debug = (bool) $this->app->make('config')->get('app.debug', false);
        $title = Response::$statusTexts[$status] ?? 'Error';

        $data = ['message' => $isHttp || $debug ? ($e->getMessage() ?: $title) : 'Server Error'];

        if ($e instanceof ValidationException) {
            $data['errors'] = $e->errors;
        }

        if ($debug && ! $isHttp) {
            $data += [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => array_map(fn (array $frame) => ($frame['file'] ?? '[internal]').':'.($frame['line'] ?? 0), $e->getTrace()),
            ];
        }

        return new JsonResponse($data, $status, $isHttp ? $e->getHeaders() : []);
    }
}

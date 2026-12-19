<?php

namespace Legaci\Core\Exceptions;

use Legaci\Core\Application;
use Legaci\Http\Exceptions\HttpException;
use Legaci\Http\Exceptions\Problem;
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
     * Render every error as an RFC 9457 problem (application/problem+json):
     *
     *     {"type": "about:blank", "title": "Not Found", "status": 404, "detail": "Contact not found."}
     *
     * "about:blank" means the status says it all, and title is the status
     * text. A Problem brings its own type, title, and extension members, and
     * a validation error adds "errors" by field path. The detail of an
     * unexpected exception stays hidden unless app.debug is on, which also
     * adds where it was thrown.
     */
    public function render(Request $request, Throwable $e): JsonResponse
    {
        $isHttp = $e instanceof HttpException;
        $status = $isHttp ? $e->getStatusCode() : 500;
        $debug = (bool) $this->app->make('config')->get('app.debug', false);

        $data = [
            'type' => $e instanceof Problem ? $e->type : 'about:blank',
            'title' => $e instanceof Problem ? $e->title : (Response::$statusTexts[$status] ?? 'Error'),
            'status' => $status,
        ];

        if (($isHttp || $debug) && ! in_array($e->getMessage(), ['', $data['title']], true)) {
            $data['detail'] = $e->getMessage();
        }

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

        // Extensions can't replace the standard members.
        $data += $e instanceof Problem ? $e->extensions : [];

        return new JsonResponse($data, $status, ['Content-Type' => 'application/problem+json', ...($isHttp ? $e->getHeaders() : [])]);
    }
}

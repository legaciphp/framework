<?php

namespace Legaci\Http;

use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Server-sent events, from an action that returns a generator: each value
 * it yields is sent as one event's JSON data as soon as it's yielded, and a
 * string key names the event.
 *
 *     public function progress(int $id): Generator
 *     {
 *         foreach ($this->steps($id) as $step) {
 *             yield 'progress' => new Progress($step);
 *         }
 *         yield 'done' => ['id' => $id];
 *     }
 *
 * The status and headers go out before the generator runs, so an
 * exception it throws is sent as an "error" event holding the problem
 * the response would have been. A client that disconnects stops the
 * generator at its next yield.
 */
final class EventStream extends StreamedResponse
{
    /** @var list<Closure(): void> */
    private array $before = [];

    /** @var list<Closure(?Throwable): void> */
    private array $after = [];

    /**
     * @param  iterable<mixed>  $events
     * @param  Closure(mixed): string  $encode  Turns an event's data into JSON
     * @param  Closure(Throwable): string  $fail  Reports an exception and turns it into a problem, as JSON
     */
    public function __construct(private iterable $events, private Closure $encode, private Closure $fail, int $status = 200)
    {
        parent::__construct($this->stream(...), $status, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            // Stop nginx and similar proxies from holding events back.
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Run work as the stream starts and once it ends, however it ends,
     * such as keeping the request's state until its events are sent.
     *
     * @param  Closure(): void  $before
     * @param  Closure(?Throwable): void  $after  Gets the exception the generator threw, if any
     */
    public function around(Closure $before, Closure $after): void
    {
        $this->before[] = $before;
        $this->after[] = $after;
    }

    /**
     * Read the events from a stream's body, as a client would; tests use it.
     *
     * @return list<array{event: ?string, data: string}>
     */
    public static function parse(string $body): array
    {
        $events = [];

        foreach (preg_split('/\n\n+/', trim($body)) ?: [] as $block) {
            $event = null;
            $data = [];

            foreach (explode("\n", $block) as $line) {
                [$field, $value] = explode(':', $line, 2) + [1 => ''];
                $value = ltrim($value, ' ');

                if ($field === 'event') {
                    $event = $value;
                } elseif ($field === 'data') {
                    $data[] = $value;
                }
            }

            if ($data !== []) {
                $events[] = ['event' => $event, 'data' => implode("\n", $data)];
            }
        }

        return $events;
    }

    private function stream(): void
    {
        // Finish the after hooks even when the client leaves.
        $ignoringAbort = (bool) ignore_user_abort(true);
        $failure = null;

        try {
            foreach ($this->before as $before) {
                $before();
            }

            foreach ($this->events as $name => $data) {
                $this->emit(is_string($name) ? $name : null, ($this->encode)($data));

                if (connection_aborted()) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $failure = $e;
            $this->emit('error', ($this->fail)($e));
        } finally {
            // Dropping a generator its client left runs its own finally blocks now, while the request's state is still here.
            $this->events = [];

            foreach ($this->after as $after) {
                $after($failure);
            }

            ignore_user_abort($ignoringAbort);
        }
    }

    private function emit(?string $event, string $json): void
    {
        // A line break would end the field early and let the rest pose as another one.
        echo ($event === null ? '' : 'event: '.str_replace(["\r", "\n"], '', $event)."\n")."data: $json\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}

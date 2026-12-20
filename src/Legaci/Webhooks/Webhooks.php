<?php

namespace Legaci\Webhooks;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Legaci\Core\Application;
use Legaci\Http\Json;
use Legaci\Queue\Queue;
use ReflectionClass;

/**
 * Sends events to other systems' URLs from a queue worker, signed so the
 * receiver can tell they came from this app:
 *
 *     $webhooks->send($endpoint->url, $endpoint->secret, new InvoicePaid($invoice->id, $invoice->total));
 *
 * The body follows the Standard Webhooks spec, {"type", "timestamp",
 * "data"}, with the payload's fields named as in API responses. A receiver
 * that's down gets retries for hours; see DeliverWebhook.
 */
final class Webhooks
{
    /** @var array<string, class-string> */
    private array $events = [];

    // The app, not the queue, so defining events at boot doesn't open the database.
    public function __construct(private Application $app, private Json $json)
    {
    }

    /**
     * Queue a delivery of $payload, a #[Webhook] class, to $url, and return
     * its webhook-id, which every retry sends again.
     */
    public function send(string $url, string $secret, object $payload): string
    {
        if (! preg_match('#^https?://#i', $url)) {
            throw new InvalidArgumentException("Webhook URL [$url] must start with https:// or http://.");
        }

        $event = $this->eventOf($payload::class);
        $id = 'msg_'.bin2hex(random_bytes(16));
        $body = json_encode([
            'type' => $event,
            'timestamp' => (new DateTimeImmutable())->format(DateTimeInterface::RFC3339),
            'data' => $this->json->normalize($payload),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        $this->app->make(Queue::class)->push(new DeliverWebhook($url, $secret, $id, $event, $body));

        return $id;
    }

    /**
     * Describe a payload class in the OpenAPI document. Modules list theirs
     * in $webhooks, which calls this.
     *
     * @param  class-string  $class
     */
    public function define(string $class): void
    {
        $this->events[$this->eventOf($class)] = $class;
    }

    /**
     * @return array<string, class-string> Event names to their payload classes
     */
    public function events(): array
    {
        ksort($this->events);

        return $this->events;
    }

    /**
     * @param  class-string  $class
     */
    private function eventOf(string $class): string
    {
        $attribute = (new ReflectionClass($class))->getAttributes(Webhook::class)[0]
            ?? throw new InvalidArgumentException("$class needs a #[Webhook('event.name')] attribute to be sent as a webhook.");

        return $attribute->newInstance()->event;
    }
}

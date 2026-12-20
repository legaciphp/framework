<?php

namespace Legaci\Webhooks;

use Legaci\Config\Repository;
use Legaci\Events\Events;
use Legaci\Queue\Tries;
use Legaci\Telemetry\Telemetry;
use OpenTelemetry\API\Trace\SpanKind;
use RuntimeException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * The job Webhooks::send() pushes. A receiver that fails or doesn't answer
 * 2xx gets seven more tries over about seven and a half hours, with the
 * same webhook-id each time, so it can skip a delivery it already handled.
 */
#[Tries(8, backoff: [10, 60, 300, 1800, 3600, 7200, 14400])]
final class DeliverWebhook
{
    public function __construct(
        public string $url,
        public string $secret,
        public string $id,
        public string $event,
        public string $body,
    ) {
    }

    public function handle(HttpClientInterface $http, Repository $config, Telemetry $telemetry): void
    {
        // Receivers' URLs often come from customers, so keep them off the app's own network.
        if (! $config->get('webhooks.allow_private_networks', false)) {
            $http = new NoPrivateNetworkHttpClient($http);
        }

        // No traceparent goes out: receivers are other parties, not part of this trace.
        $span = $telemetry->tracing ? $telemetry->start('POST', SpanKind::KIND_CLIENT, [
            'http.request.method' => 'POST',
            'server.address' => parse_url($this->url, PHP_URL_HOST) ?: null,
            'legaci.webhook.id' => $this->id,
            'legaci.webhook.event' => $this->event,
        ]) : null;
        $timestamp = time();

        try {
            $status = $http->request('POST', $this->url, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'Legaci-Webhooks',
                    'webhook-id' => $this->id,
                    'webhook-timestamp' => (string) $timestamp,
                    'webhook-signature' => Signature::sign($this->secret, $this->id, $timestamp, $this->body),
                ],
                'body' => $this->body,
                'timeout' => 15,
                'max_redirects' => 0,
            ])->getStatusCode();
        } catch (Throwable $e) {
            if ($span !== null) {
                $telemetry->fail($span, $e);
            }

            throw $e;
        } finally {
            $span?->setAttribute('http.response.status_code', $status ?? null)->end();
        }

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Webhook {$this->id} ({$this->event}) to {$this->url} answered $status.");
        }
    }

    /**
     * After the last try, tell the app, which may want to disable the endpoint.
     */
    public function failed(Throwable $e): void
    {
        app(Events::class)->dispatch(new WebhookFailed($this->url, $this->id, $this->event, $e->getMessage()));
    }
}

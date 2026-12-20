<?php

namespace Tests\Feature;

use DateTimeImmutable;
use InvalidArgumentException;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Events\Events;
use Legaci\OpenApi\Generator;
use Legaci\Queue\Worker;
use Legaci\Sdk\TypeScriptGenerator;
use Legaci\Webhooks\Signature;
use Legaci\Webhooks\Webhook;
use Legaci\Webhooks\WebhookFailed;
use Legaci\Webhooks\Webhooks;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sent when an invoice is paid in full.
 */
#[Webhook('invoice.paid')]
final class InvoicePaid
{
    public function __construct(public int $invoiceId, public int $amount, public DateTimeImmutable $paidAt)
    {
    }
}

final class NotAWebhook
{
}

class WebhooksTest extends TestCase
{
    private Application $app;

    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    private array $sent = [];

    /** @var list<int> Statuses the receiver answers, in turn; 200 once they run out. */
    private array $statuses = [];

    protected function setUp(): void
    {
        $this->app = new Application(sys_get_temp_dir().'/legaci-webhooks-test');
        config([
            'app.field_case' => 'snake',
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'logging' => ['path' => '/dev/null'],
            'queue' => ['connection' => 'database'],
            // The fake receivers' hosts don't resolve; the private network test turns this off.
            'webhooks' => ['allow_private_networks' => true],
        ]);
        $this->app->make(Connection::class)->pdo()->exec('
            create table jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, attempts integer not null default 0, available_at integer not null, reserved_at integer, created_at integer not null);
            create table failed_jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, exception text not null, failed_at varchar(32) not null);
        ');
        $this->app->instance(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url, array $options) {
            $headers = [];
            foreach ($options['headers'] as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }
            $this->sent[] = ['url' => $url, 'headers' => $headers, 'body' => $options['body']];

            return new MockResponse('', ['http_code' => array_shift($this->statuses) ?? 200]);
        }));
    }

    /**
     * Run every job that's queued, as if its backoff had passed.
     */
    private function work(): void
    {
        $this->app->make(Connection::class)->execute('update jobs set available_at = 0');
        $this->app->make(Worker::class)->work(['default'], fn () => null, stopWhenEmpty: true);
    }

    private function invoice(): InvoicePaid
    {
        return new InvoicePaid(42, 1999, new DateTimeImmutable('2026-12-20T10:00:00Z'));
    }

    public function test_a_webhook_is_delivered_from_the_queue_signed_with_the_standard_envelope(): void
    {
        $id = $this->app->make(Webhooks::class)->send('https://hooks.example.com/in', 'shh', $this->invoice());

        $this->assertSame([], $this->sent, 'Delivery waits for a queue worker.');
        $this->work();

        $this->assertCount(1, $this->sent);
        [$delivery] = $this->sent;
        $body = json_decode($delivery['body'], true);

        $this->assertSame('https://hooks.example.com/in', $delivery['url']);
        $this->assertMatchesRegularExpression('/^msg_[0-9a-f]{32}$/', $id);
        $this->assertSame($id, $delivery['headers']['webhook-id']);
        $this->assertSame('invoice.paid', $body['type']);
        $this->assertSame(['invoice_id' => 42, 'amount' => 1999, 'paid_at' => '2026-12-20T10:00:00+00:00'], $body['data']);
        $this->assertTrue(Signature::verify('shh', $delivery['headers'], $delivery['body']));
        $this->assertSame(0, (int) $this->app->make(Connection::class)->scalar('select count(*) from jobs'));
    }

    public function test_a_signature_fails_with_another_secret_a_changed_body_or_an_old_timestamp(): void
    {
        $now = time();
        $headers = ['webhook-id' => 'msg_1', 'webhook-timestamp' => (string) $now, 'webhook-signature' => Signature::sign('shh', 'msg_1', $now, '{"a":1}')];
        $old = ['webhook-timestamp' => (string) ($now - 301), 'webhook-signature' => Signature::sign('shh', 'msg_1', $now - 301, '{"a":1}')] + $headers;

        $this->assertTrue(Signature::verify('shh', $headers, '{"a":1}'));
        $this->assertFalse(Signature::verify('other', $headers, '{"a":1}'));
        $this->assertFalse(Signature::verify('shh', $headers, '{"a":2}'));
        $this->assertFalse(Signature::verify('shh', $old, '{"a":1}'));
        $this->assertFalse(Signature::verify('shh', ['webhook-id' => 'msg_2'] + $headers, '{"a":1}'));
    }

    public function test_signatures_match_the_standard_webhooks_test_vector(): void
    {
        // From the Standard Webhooks spec's reference libraries.
        $this->assertSame(
            'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
            Signature::sign('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}'),
        );
    }

    public function test_a_failing_receiver_is_retried_with_the_same_id_until_the_last_try_then_the_app_hears(): void
    {
        $failures = [];
        $this->app->make(Events::class)->listen(WebhookFailed::class, function (WebhookFailed $event) use (&$failures) {
            $failures[] = $event;
        });
        $this->statuses = array_fill(0, 8, 500);

        $id = $this->app->make(Webhooks::class)->send('https://hooks.example.com/in', 'shh', $this->invoice());

        for ($try = 1; $try <= 9; $try++) {
            $this->work();
        }

        $this->assertCount(8, $this->sent);
        $this->assertSame([$id], array_values(array_unique(array_map(fn (array $delivery) => $delivery['headers']['webhook-id'], $this->sent))));
        $this->assertCount(1, $failures);
        $this->assertSame([$id, 'invoice.paid', 'https://hooks.example.com/in'], [$failures[0]->id, $failures[0]->event, $failures[0]->url]);
        $this->assertStringContainsString('answered 500', $failures[0]->reason);
        $this->assertSame(1, (int) $this->app->make(Connection::class)->scalar('select count(*) from failed_jobs'));
    }

    public function test_a_receiver_that_recovers_gets_the_delivery_once(): void
    {
        $this->statuses = [503, 503];

        $this->app->make(Webhooks::class)->send('https://hooks.example.com/in', 'shh', $this->invoice());

        foreach (range(1, 5) as $_) {
            $this->work();
        }

        $this->assertCount(3, $this->sent);
        $this->assertSame(0, (int) $this->app->make(Connection::class)->scalar('select count(*) from failed_jobs'));
    }

    public function test_webhooks_to_private_networks_are_refused_unless_allowed(): void
    {
        config(['webhooks.allow_private_networks' => false]);
        $failures = [];
        $this->app->make(Events::class)->listen(WebhookFailed::class, function (WebhookFailed $event) use (&$failures) {
            $failures[] = $event;
        });

        $this->app->make(Webhooks::class)->send('http://169.254.169.254/latest/meta-data', 'shh', $this->invoice());
        $this->app->make(Webhooks::class)->send('http://127.0.0.1:8080/in', 'shh', $this->invoice());

        for ($try = 1; $try <= 9; $try++) {
            $this->work();
        }

        $this->assertSame([], $this->sent);
        $this->assertCount(2, $failures);
        $this->assertStringContainsString('169.254.169.254', $failures[0]->reason);

        config(['webhooks.allow_private_networks' => true]);
        $this->app->make(Webhooks::class)->send('http://127.0.0.1:8080/in', 'shh', $this->invoice());
        $this->work();
        $this->assertSame(['http://127.0.0.1:8080/in'], array_column($this->sent, 'url'));
    }

    public function test_only_webhook_classes_go_to_http_urls(): void
    {
        $webhooks = $this->app->make(Webhooks::class);

        $this->assertThrows(fn () => $webhooks->send('https://hooks.example.com', 's', new NotAWebhook()), 'needs a #[Webhook');
        $this->assertThrows(fn () => $webhooks->send('file:///etc/passwd', 's', $this->invoice()), 'must start with https://');
    }

    public function test_defined_webhooks_are_in_the_openapi_document_and_the_client_types(): void
    {
        $this->app->make(Webhooks::class)->define(InvoicePaid::class);

        $document = $this->app->make(Generator::class)->generate();
        $operation = $document['webhooks']['invoice.paid']['post'];
        $body = $operation['requestBody']['content']['application/json']['schema'];

        $this->assertSame('Sent when an invoice is paid in full.', $operation['summary']);
        $this->assertSame(['$ref' => '#/components/schemas/InvoicePaid'], $body['properties']['data']);
        $this->assertSame('invoice.paid', $body['properties']['type']['const']);
        $this->assertSame(['invoice_id', 'amount', 'paid_at'], array_keys($document['components']['schemas']['InvoicePaid']['properties']));
        $this->assertStringContainsString('export interface InvoicePaid', $this->app->make(TypeScriptGenerator::class)->generate());
    }

    private function assertThrows(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail('Expected an exception.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}

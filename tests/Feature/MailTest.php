<?php

namespace Tests\Feature;

use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Mail\Mailer;
use Legaci\Mail\MailServiceProvider;
use Legaci\Queue\Worker;
use Legaci\Routing\Attributes\Post;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class InviteController
{
    #[Post('/invites', name: 'invites.store', status: 204)]
    public function store(Mailer $mailer): void
    {
        $mailer->send((new Email())->to('ada@example.com')->subject('You are invited')->text('Join us.'));
        $mailer->send((new Email())->from('boss@example.com')->to('grace@example.com')->subject('Also you')->text('Join us too.'));
        $mailer->queue((new Email())->to('later@example.com')->subject('Reminder')->html('<p>Still invited.</p>'));
    }
}

/** Fails the first $failures sends, as a mail server that's down would. */
final class FlakyTransport implements TransportInterface
{
    public array $sent = [];

    public function __construct(private int $failures)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($this->failures-- > 0) {
            throw new TransportException('Connection refused.');
        }

        $this->sent[] = $message;

        return null;
    }

    public function __toString(): string
    {
        return 'flaky://';
    }
}

class MailTest extends TestCase
{
    use MakesRequests;

    private string $log;

    protected function createApplication(): Application
    {
        $this->log = tempnam(sys_get_temp_dir(), 'legaci-mail-log-');
        $app = new Application(sys_get_temp_dir().'/legaci-mail-test');
        config([
            'database' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'logging' => ['path' => $this->log],
            'mail' => ['dsn' => 'array://default', 'from' => ['address' => 'hello@legaci.test', 'name' => 'Legaci']],
        ]);
        $app->make(Connection::class)->pdo()->exec('
            create table jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, attempts integer not null default 0, available_at integer not null, reserved_at integer, created_at integer not null);
            create table failed_jobs (id integer primary key autoincrement, queue varchar(255) not null, payload text not null, exception text not null, failed_at varchar(32) not null);
        ');
        $app->make(Router::class)->registerController(InviteController::class);

        return $app;
    }

    private function work(): array
    {
        $lines = [];
        $this->app()->make(Worker::class)->work(['default'], function (string $line) use (&$lines) {
            $lines[] = $line;
        }, stopWhenEmpty: true);

        return $lines;
    }

    public function test_emails_go_out_from_the_default_sender_now_or_from_a_queue_worker(): void
    {
        $this->post('/invites')->assertNoContent();

        $sent = $this->sentEmails();
        $this->assertSame(['You are invited', 'Also you'], array_map(fn (Email $email) => $email->getSubject(), $sent));
        $this->assertSame('"Legaci" <hello@legaci.test>', $sent[0]->getFrom()[0]->toString());
        $this->assertSame('boss@example.com', $sent[1]->getFrom()[0]->toString(), 'An email with a From keeps it.');

        $this->assertSame(1, $this->app()->make(Connection::class)->scalar('select count(*) from jobs'), 'The queued email waits for a worker.');
        $this->assertSame(['Processed Legaci\Mail\SendEmail (#1)'], array_map(fn ($line) => preg_replace('/ in .*/', '', $line), $this->work()));

        $later = $this->sentEmails()[2];
        $this->assertSame(['Reminder', '<p>Still invited.</p>', 'hello@legaci.test'], [$later->getSubject(), $later->getHtmlBody(), $later->getFrom()[0]->getAddress()]);
    }

    public function test_a_queued_email_is_retried_while_the_mail_server_is_down(): void
    {
        $this->app()->instance(TransportInterface::class, $transport = new FlakyTransport(failures: 2));
        $db = $this->app()->make(Connection::class);
        $mailer = $this->app()->make(Mailer::class);

        $mailer->queue((new Email())->to('ada@example.com')->subject('Receipt')->text('Thanks.'));

        $this->assertStringStartsWith('Retrying Legaci\Mail\SendEmail (#1) in 10s after try 1 of 4: Connection refused.', $this->work()[0]);
        $db->execute('update jobs set available_at = 0');
        $this->assertStringStartsWith('Retrying Legaci\Mail\SendEmail (#1) in 60s after try 2 of 4', $this->work()[0]);
        $db->execute('update jobs set available_at = 0');
        $this->work();

        $this->assertSame(['Receipt'], array_map(fn (Email $email) => $email->getSubject(), $transport->sent));
        $this->assertSame(0, $db->scalar('select count(*) from jobs'));
    }

    public function test_the_dsn_picks_the_transport(): void
    {
        $app = $this->app();
        $transport = function (string $dsn) {
            $app = new Application(sys_get_temp_dir().'/legaci-mail-dsn');
            config(['mail' => ['dsn' => $dsn], 'logging' => ['path' => $this->log]]);
            (new MailServiceProvider($app))->register();

            return $app;
        };

        $smtp = $transport('smtp://user:secret@mail.example.com:2525')->make(TransportInterface::class);
        $this->assertInstanceOf(EsmtpTransport::class, $smtp);
        $this->assertSame('smtp://mail.example.com:2525', (string) $smtp);

        $transport('log://default')->make(Mailer::class)->send((new Email())->from('a@example.com')->to('b@example.com')->subject('Logged')->text('Not sent.'));
        $this->assertMatchesRegularExpression('/Mail to b@example\.com:.*Subject: Logged.*Not sent\./s', file_get_contents($this->log));

        $app->instance(TransportInterface::class, $smtp);
        $this->expectExceptionMessage('Set mail.dsn to array://default');
        $this->sentEmails();
    }
}

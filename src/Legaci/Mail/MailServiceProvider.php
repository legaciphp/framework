<?php

namespace Legaci\Mail;

use Legaci\Queue\Queue;
use Legaci\Support\ServiceProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;

class MailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One transport per worker, so an SMTP connection is reused across requests.
        $this->app->singleton(TransportInterface::class, function ($app) {
            $dsn = (string) $app->make('config')->get('mail.dsn', 'log://default');

            return match (strtok($dsn, ':')) {
                'log' => new LogTransport($app->make(LoggerInterface::class)),
                'array' => new ArrayTransport(),
                default => Transport::fromDsn($dsn, logger: $app->make(LoggerInterface::class)),
            };
        });

        $this->app->singleton(Mailer::class, fn ($app) => new Mailer(
            $app->make(TransportInterface::class),
            $app->make(Queue::class),
            (array) $app->make('config')->get('mail', []),
        ));
    }
}

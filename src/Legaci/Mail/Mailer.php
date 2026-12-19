<?php

namespace Legaci\Mail;

use Legaci\Queue\Queue;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends Symfony emails through the transport in config/mail.php:
 *
 *     $mailer->send((new Email())->to($user->email)->subject('Welcome')->text("Hi {$user->name}"));
 *     $mailer->queue($email);   // sent by `legaci queue:work`, with retries
 *
 * An email without a From address gets mail.from.
 */
final class Mailer
{
    /**
     * @param  array{from?: array{address?: ?string, name?: ?string}}  $config
     */
    public function __construct(private TransportInterface $transport, private Queue $queue, private array $config = [])
    {
    }

    public function send(Email $email, ?Envelope $envelope = null): ?SentMessage
    {
        return $this->transport->send($this->withFrom($email), $envelope);
    }

    /**
     * Send it from a queue worker instead of in this request, retried if
     * the mail server is down. Returns the job's ID.
     */
    public function queue(Email $email, int $delay = 0, string $queue = 'default'): ?string
    {
        return $this->queue->push(new SendEmail($email), $delay, $queue);
    }

    public function transport(): TransportInterface
    {
        return $this->transport;
    }

    private function withFrom(Email $email): Email
    {
        $from = $this->config['from'] ?? [];

        if ($email->getFrom() === [] && ($from['address'] ?? null)) {
            $email->from(new Address($from['address'], (string) ($from['name'] ?? '')));
        }

        return $email;
    }
}

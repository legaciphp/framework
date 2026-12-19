<?php

namespace Legaci\Mail;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * Writes each email to the log instead of sending it, for development:
 * MAIL_DSN=log://default.
 */
final class LogTransport extends AbstractTransport
{
    public function __construct(private LoggerInterface $log)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $this->log->info("Mail to {to}:\n{message}", [
            'to' => implode(', ', array_map(fn ($address) => $address->toString(), $message->getEnvelope()->getRecipients())),
            'message' => $message->toString(),
        ]);
    }

    public function __toString(): string
    {
        return 'log://default';
    }
}

<?php

namespace Legaci\Mail;

use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/**
 * Keeps each email in memory instead of sending it, for tests:
 * MAIL_DSN=array://default, then MakesRequests::sentEmails().
 */
final class ArrayTransport extends AbstractTransport
{
    /** @var list<Email> */
    private array $sent = [];

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();

        if ($original instanceof Email) {
            $this->sent[] = $original;
        }
    }

    /**
     * @return list<Email>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    public function __toString(): string
    {
        return 'array://default';
    }
}

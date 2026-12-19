<?php

namespace Legaci\Mail;

use Legaci\Queue\Tries;
use Symfony\Component\Mime\Email;

/**
 * The job Mailer::queue() pushes: a mail server that's down gets three
 * more tries over about six minutes.
 */
#[Tries(4, backoff: [10, 60, 300])]
final class SendEmail
{
    public function __construct(public Email $email)
    {
    }

    public function handle(Mailer $mailer): void
    {
        $mailer->send($this->email);
    }
}

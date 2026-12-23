<?php

declare(strict_types=1);

namespace App\Payment;

/** What `App\Payment\Mailer` is made by, in services.yaml: no scenario asks for a mailer. */
final class MailerFactory
{
    public function create(): Mailer
    {
        return new Mailer();
    }
}

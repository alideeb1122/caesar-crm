<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;

class StaffVerificationTransport extends EsmtpTransport
{
    public array $messages = [];

    public ?Closure $duringSend = null;

    public function __construct()
    {
        parent::__construct('127.0.0.1', 2525);
        $this->getStream()->setTimeout(30);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('SMTP inside transaction is forbidden.');
        }
        $this->messages[] = $message;
        if ($this->duringSend !== null) {
            ($this->duringSend)($message);
        }

        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }
}

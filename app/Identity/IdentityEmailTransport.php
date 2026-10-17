<?php

namespace App\Identity;

use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/** SMTP and link-origin trust guards shared by identity email workers; no outbox or token logic. */
final class IdentityEmailTransport
{
    public const LEASE_SECONDS = 300;

    public function mailer(): Mailer
    {
        $timeout = config('mail.mailers.smtp.timeout');
        if (config('mail.default') !== 'smtp' || config('mail.mailers.smtp.transport') !== 'smtp'
            || ! is_int($timeout) || $timeout < 1 || $timeout >= self::LEASE_SECONDS) {
            throw new RuntimeException('email_delivery_transport_not_allowed');
        }
        $mailer = Mail::mailer('smtp');
        $transport = $mailer->getSymfonyTransport();
        if (! $transport instanceof EsmtpTransport || $transport->getStream()->getTimeout() !== (float) $timeout) {
            throw new RuntimeException('email_delivery_transport_not_allowed');
        }

        return $mailer;
    }

    /** HTTPS origin without credentials, query, fragment or path; returned without a trailing slash. */
    public function origin(): string
    {
        $origin = (string) config('app.url');
        $parts = parse_url($origin);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new RuntimeException('email_delivery_origin_invalid');
        }

        return rtrim($origin, '/');
    }
}

<?php

namespace App\Argo;

use Closure;
use SensitiveParameter;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * The company mail server as one head's mailbox sees it (D-288): SMTP on 465 and IMAP on 993 of the fixed config('argo.mail')
 * host, both implicit TLS with peer and name verification and no self-signed certificates, authenticated as the head's own
 * address. Built per use from Symfony's mailer; the global mailer and its configuration are never used or changed.
 * Tests pass $streams, a scripted stream per protocol ('smtp' or 'imap'), so no network or real mail is ever involved.
 */
final class ArgoMailServer
{
    /** @param  (Closure(string): AbstractStream)|null  $streams */
    public function __construct(private readonly ?Closure $streams = null) {}

    public function enabled(): bool
    {
        return config('argo.mail.enabled') === true;
    }

    public function smtp(string $username, #[SensitiveParameter] string $secret): EsmtpTransport
    {
        $transport = new EsmtpTransport($this->host(), (int) config('argo.mail.smtp_port'), true, null, null, $this->streams === null ? null : ($this->streams)('smtp'));
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setStreamOptions($this->tls())->setTimeout($this->timeout());
        }
        $transport->setUsername($username);
        $transport->setPassword($secret);

        return $transport;
    }

    public function imap(): ArgoImapClient
    {
        return new ArgoImapClient($this->streams === null
            ? (new SocketStream)->setHost($this->host())->setPort((int) config('argo.mail.imap_port'))->setStreamOptions($this->tls())->setTimeout($this->timeout())
            : ($this->streams)('imap'));
    }

    private function host(): string
    {
        return (string) config('argo.mail.host');
    }

    private function timeout(): float
    {
        return (float) config('argo.mail.timeout');
    }

    private function tls(): array
    {
        return ['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false, 'peer_name' => $this->host(), 'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]];
    }
}

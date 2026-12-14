<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * Scripted SMTP server behind the real Symfony transport, after DailyReportSmtpStream, with AUTH PLAIN: no network and no
 * real mail. $replies overrides one verb's reply ('.' is the end of DATA; null drops the connection there).
 */
final class ArgoSmtpFake extends AbstractStream
{
    /** @var array<string, ?string> */
    public array $replies = [];

    /** @var list<array{recipients: list<string>, from: string, data: string}> */
    public array $accepted = [];

    /** @var list<string> usernames that authenticated */
    public array $logins = [];

    public int $sessions = 0;

    private string $from = '';

    private array $recipients = [];

    private array $queue = [];

    private string $data = '';

    public function initialize(): void
    {
        $this->sessions++;
        $this->queue = ["220 argo-smtp.test ESMTP\r\n"];
        $this->recipients = [];
        $this->data = '';
    }

    public function write(string $bytes, bool $debug = true): void
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('SMTP inside transaction is forbidden.');
        }
        if (! $debug) {
            $this->data .= $bytes;

            return;
        }
        $verb = $bytes === "\r\n.\r\n" ? '.' : strtoupper((string) strtok(trim($bytes), ' :'));
        if ($verb === 'MAIL' && preg_match('/<([^>]*)>/', $bytes, $match) === 1) {
            $this->from = $match[1];
        }
        if ($verb === 'RCPT' && preg_match('/<([^>]+)>/', $bytes, $match) === 1) {
            $this->recipients[] = $match[1];
        }
        if ($verb === 'AUTH' && preg_match('/\AAUTH PLAIN (\S+)/', $bytes, $match) === 1) {
            $this->logins[] = explode("\0", (string) base64_decode($match[1]))[1] ?? '';
        }
        $default = ['EHLO' => "250-argo-smtp.test\r\n250 AUTH PLAIN\r\n", 'AUTH' => "235 2.7.0 Authenticated\r\n", 'DATA' => "354 go\r\n",
            '.' => "250 Ok: queued\r\n", 'QUIT' => "221 bye\r\n"][$verb] ?? "250 OK\r\n";
        $reply = array_key_exists($verb, $this->replies) ? $this->replies[$verb] : $default;
        if ($verb === '.') {
            if (is_string($reply) && str_starts_with($reply, '250')) {
                $this->accepted[] = ['recipients' => $this->recipients, 'from' => $this->from, 'data' => preg_replace('/(?:\A|(?<=\r\n))\./', '', $this->data)];
            }
            $this->data = '';
            $this->recipients = [];
        }
        foreach ($reply === null ? [] : explode("\r\n", rtrim($reply, "\r\n")) as $line) {
            $this->queue[] = $line."\r\n";
        }
    }

    public function readLine(): string
    {
        if ($this->queue === []) {
            throw new TransportException('Connection timed out.');
        }

        return array_shift($this->queue);
    }

    public function flush(): void {}

    public function setTimeout(float $timeout): static
    {
        return $this;
    }

    public function getTimeout(): float
    {
        return 30.0;
    }

    public function disableTls(): static
    {
        return $this;
    }

    public function isTLS(): bool
    {
        return false;
    }

    public function setHost(string $host): static
    {
        return $this;
    }

    public function setPort(int $port): static
    {
        return $this;
    }

    public function terminate(): void
    {
        $this->queue = [];
        $this->data = '';
    }

    protected function getReadConnectionDescription(): string
    {
        return 'argo-smtp.test';
    }
}

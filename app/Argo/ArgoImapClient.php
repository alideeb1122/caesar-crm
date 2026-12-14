<?php

namespace App\Argo;

use SensitiveParameter;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Throwable;

/**
 * The few IMAP4rev1 commands (RFC 3501) the Sent copy needs, over the mailer's own stream abstraction (implicit TLS with
 * certificate verification in production, a scripted stream in tests): LOGIN, CAPABILITY, LIST with RFC 6154 special-use,
 * EXAMINE, UID SEARCH HEADER, APPEND and LOGOUT. Credentials and message bytes are written without the stream's debug log.
 * Every failure is an ArgoMailFailure with a safe code; only an APPEND whose bytes may have reached the server is uncertain.
 */
final class ArgoImapClient
{
    private int $tag = 0;

    public function __construct(private readonly AbstractStream $stream) {}

    public function open(): void
    {
        try {
            $this->stream->initialize();
            $greeting = $this->line();
        } catch (ArgoMailFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new ArgoMailFailure('imap_unavailable');
        }
        if (preg_match('/\A\* (OK|PREAUTH)\b/i', $greeting) !== 1) {
            throw new ArgoMailFailure('imap_unavailable');
        }
    }

    public function login(string $username, #[SensitiveParameter] string $secret): void
    {
        if ($this->command('LOGIN '.$this->quote($username).' '.$this->quote($secret), false)[0] !== 'OK') {
            throw new ArgoMailFailure('imap_login_failed');
        }
    }

    /**
     * The one mailbox the server marks \Sent (RFC 6154). No mark, or more than one, is refused rather than guessed from a
     * folder name, so a copy is never filed in the wrong folder.
     */
    public function sentFolder(): string
    {
        [$status, $lines] = $this->command('CAPABILITY');
        $special = $status === 'OK' && array_filter($lines, fn (string $line): bool => preg_match('/\A\* CAPABILITY .*\bSPECIAL-USE\b/i', $line) === 1) !== [];
        [$status, $lines] = $this->command($special ? 'LIST (SPECIAL-USE) "" "*"' : 'LIST "" "*"');
        if ($status !== 'OK') {
            throw new ArgoMailFailure('sent_folder_unavailable');
        }
        $found = [];
        foreach ($lines as $line) {
            if (preg_match('/\A\* (?:X?LIST) \(([^)]*)\) (?:"(?:[^"\\\\]|\\\\.)*"|NIL) (.+)\z/i', rtrim($line, "\r\n"), $match) === 1
                && preg_match('/(?:\A|\s)\\\\Sent(?:\s|\z)/i', $match[1]) === 1) {
                $found[] = $this->unquote($match[2]);
            }
        }
        $found = array_values(array_unique(array_filter($found, fn (?string $name): bool => $name !== null && $name !== '')));
        if (count($found) !== 1) {
            throw new ArgoMailFailure('sent_folder_unknown');
        }

        return $found[0];
    }

    /** Whether the folder already holds a message with this Message-ID (so a copy is never filed twice). */
    public function contains(string $folder, string $messageId): bool
    {
        if ($this->command('EXAMINE '.$this->quote($folder))[0] !== 'OK') {
            throw new ArgoMailFailure('sent_folder_unavailable');
        }
        [$status, $lines] = $this->command('UID SEARCH HEADER Message-ID '.$this->quote($messageId));
        if ($status !== 'OK') {
            throw new ArgoMailFailure('sent_search_failed');
        }
        foreach ($lines as $line) {
            if (preg_match('/\A\* SEARCH( [0-9]+)+\s*\z/i', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Files the exact bytes in the folder, marked seen. A refusal before or after the bytes is definite; losing the
     * connection once the bytes are on their way is uncertain.
     */
    public function append(string $folder, string $bytes): void
    {
        $tag = $this->nextTag();
        try {
            $this->stream->write($tag.' APPEND '.$this->quote($folder).' (\\Seen) {'.strlen($bytes)."}\r\n");
            $line = $this->line();
            while (str_starts_with($line, '* ')) {
                $line = $this->line();
            }
        } catch (Throwable) {
            throw new ArgoMailFailure('imap_unavailable');
        }
        if (! str_starts_with($line, '+')) {
            throw new ArgoMailFailure('append_refused');
        }
        try {
            $this->stream->write($bytes."\r\n", false);
            $status = $this->await($tag)[0];
        } catch (Throwable) {
            throw new ArgoMailFailure('append_uncertain', true);
        }
        if ($status !== 'OK') {
            throw new ArgoMailFailure('append_refused');
        }
    }

    public function close(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (Throwable) {
            // The session ends either way.
        }
        $this->stream->terminate();
    }

    /** @return array{0: string, 1: list<string>} the tagged status (OK, NO or BAD) and the untagged lines before it */
    private function command(string $command, bool $debug = true): array
    {
        $tag = $this->nextTag();
        try {
            $this->stream->write($tag.' '.$command."\r\n", $debug);

            return $this->await($tag);
        } catch (ArgoMailFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new ArgoMailFailure('imap_unavailable');
        }
    }

    /** @return array{0: string, 1: list<string>} */
    private function await(string $tag): array
    {
        $lines = [];
        for ($count = 0; $count < 100000; $count++) {
            $line = $this->line();
            if (preg_match('/\A'.preg_quote($tag, '/').' (OK|NO|BAD)\b/i', $line, $match) === 1) {
                return [strtoupper($match[1]), $lines];
            }
            if (preg_match('/\{([0-9]{1,9})\}\r?\n\z/', $line, $literal) === 1) {
                // A literal continues the same response; the next line carries its bytes (names never hold line breaks).
                $line = rtrim($line, "\r\n").' '.$this->quoteLiteral(rtrim($this->line(), "\r\n"), (int) $literal[1]);
            }
            $lines[] = $line;
        }
        throw new ArgoMailFailure('imap_unavailable');
    }

    private function line(): string
    {
        $line = $this->stream->readLine();
        if ($line === '') {
            throw new ArgoMailFailure('imap_unavailable');
        }

        return $line;
    }

    private function nextTag(): string
    {
        return 'A'.str_pad((string) ++$this->tag, 4, '0', STR_PAD_LEFT);
    }

    /** An IMAP quoted string; values that cannot be quoted safely (line breaks, NUL, non-ASCII) are refused. */
    private function quote(#[SensitiveParameter] string $value): string
    {
        if (preg_match('/\A[\x20-\x7e]*\z/', $value) !== 1) {
            throw new ArgoMailFailure('imap_value_unsupported');
        }

        return '"'.addcslashes($value, '"\\').'"';
    }

    private function quoteLiteral(string $value, int $length): string
    {
        return '"'.addcslashes(substr($value, 0, $length), '"\\').'"';
    }

    /** A mailbox name as sent by the server (quoted string or atom), still in its modified UTF-7 form. */
    private function unquote(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/\A"((?:[^"\\\\]|\\\\.)*)"\z/', $value, $match) === 1) {
            return preg_replace('/\\\\(.)/', '$1', $match[1]);
        }

        return preg_match('/\A[^\s()"{}]+\z/', $value) === 1 ? $value : null;
    }
}

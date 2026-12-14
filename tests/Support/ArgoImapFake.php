<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * Scripted IMAP server for the Sent copy: LOGIN, CAPABILITY, LIST, EXAMINE, UID SEARCH HEADER Message-ID, APPEND, LOGOUT.
 * $sent holds the bytes filed in the Sent folder. $append: null files the message; 'refuse_before' refuses the command,
 * 'refuse' refuses after the bytes, 'drop' files them and loses the connection before the tagged reply.
 */
final class ArgoImapFake extends AbstractStream
{
    public string $password = 'mailbox-secret-Passw0rd';

    /** @var list<string> */
    public array $list = ['* LIST (\\HasChildren) "." "INBOX"', '* LIST (\\HasNoChildren \\Sent) "." "INBOX.Sent"', '* LIST (\\HasNoChildren \\Trash) "." "INBOX.Trash"'];

    public bool $specialUse = true;

    public bool $unreachable = false;

    public ?string $append = null;

    /** @var list<string> */
    public array $sent = [];

    /** @var list<string> the received commands' verbs, in order */
    public array $commands = [];

    /** @var list<string> usernames that signed in */
    public array $logins = [];

    /** @var list<string> every line written with the stream's debug log on */
    public array $logged = [];

    /** @var list<string> flags of each APPEND */
    public array $flags = [];

    private array $queue = [];

    private ?string $literalTag = null;

    public function initialize(): void
    {
        if ($this->unreachable) {
            throw new TransportException('Connection could not be established with host "argo-imap.test".');
        }
        $this->queue = ["* OK [CAPABILITY IMAP4rev1] argo-imap.test ready\r\n"];
        $this->literalTag = null;
    }

    public function write(string $bytes, bool $debug = true): void
    {
        if ($debug) {
            $this->logged[] = $bytes;
        }
        if ($this->literalTag !== null) {
            $tag = $this->literalTag;
            $this->literalTag = null;
            if ($this->append === 'refuse') {
                $this->queue[] = $tag." NO [OVERQUOTA] Quota exceeded\r\n";

                return;
            }
            $this->sent[] = substr($bytes, 0, -2);
            if ($this->append !== 'drop') {
                $this->queue[] = $tag.' OK [APPENDUID 1 '.count($this->sent)."] Append completed\r\n";
            }

            return;
        }
        if (preg_match('/\A(\S+) (UID SEARCH|[A-Z]+)(.*)\r\n\z/s', $bytes, $match) !== 1) {
            throw new RuntimeException('Unexpected IMAP input.');
        }
        [, $tag, $verb, $rest] = $match;
        $this->commands[] = $verb;
        $reply = match ($verb) {
            'LOGIN' => $this->login($rest) ? ['OK LOGIN completed'] : ['NO [AUTHENTICATIONFAILED] Authentication failed.'],
            'CAPABILITY' => ['* CAPABILITY IMAP4rev1 LITERAL+'.($this->specialUse ? ' SPECIAL-USE' : ''), 'OK done'],
            'LIST' => [...$this->list, 'OK List completed'],
            'EXAMINE' => ['* '.count($this->sent).' EXISTS', 'OK [READ-ONLY] Examine completed'],
            'UID SEARCH' => [$this->search($rest), 'OK Search completed'],
            'APPEND' => $this->append === 'refuse_before' ? ['NO [TRYCREATE] No such mailbox'] : null,
            'LOGOUT' => ['* BYE', 'OK Logout completed'],
            default => ['BAD unknown'],
        };
        if ($reply === null) {
            $this->literalTag = $tag;
            $this->flags[] = preg_match('/\(([^)]*)\)/', $rest, $flag) === 1 ? $flag[1] : '';
            $this->queue[] = "+ Ready for literal data\r\n";

            return;
        }
        foreach ($reply as $line) {
            $this->queue[] = (str_starts_with($line, '* ') ? $line : $tag.' '.$line)."\r\n";
        }
    }

    public function readLine(): string
    {
        if ($this->queue === []) {
            throw new TransportException('Connection to "argo-imap.test" has been closed unexpectedly.');
        }

        return array_shift($this->queue);
    }

    public function flush(): void {}

    public function terminate(): void
    {
        $this->queue = [];
        $this->literalTag = null;
    }

    protected function getReadConnectionDescription(): string
    {
        return 'argo-imap.test';
    }

    private function login(string $rest): bool
    {
        if (preg_match('/\A "((?:[^"\\\\]|\\\\.)*)" "((?:[^"\\\\]|\\\\.)*)"\z/', $rest, $match) !== 1) {
            return false;
        }
        $user = preg_replace('/\\\\(.)/', '$1', $match[1]);
        $this->logins[] = $user;

        return hash_equals($this->password, (string) preg_replace('/\\\\(.)/', '$1', $match[2]));
    }

    private function search(string $rest): string
    {
        $id = preg_match('/HEADER Message-ID "([^"]+)"/', $rest, $match) === 1 ? $match[1] : '';
        $found = [];
        foreach ($this->sent as $index => $message) {
            if ($id !== '' && str_contains($message, $id)) {
                $found[] = $index + 1;
            }
        }

        return rtrim('* SEARCH '.implode(' ', $found));
    }
}

<?php

namespace Tests\Unit;

use App\Argo\ArgoDelivery;
use App\Argo\ArgoImapClient;
use App\Argo\ArgoMailboxes;
use App\Argo\ArgoMailFailure;
use App\Argo\ArgoMailServer;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\Support\ArgoImapFake;
use Tests\TestCase;

/**
 * ARGO-INCIDENT-TICKETS mail building blocks without a network or a database: the fixed server with verified implicit TLS,
 * the corporate identity rule, and the IMAP outcomes the Sent copy relies on (special-use discovery that never guesses,
 * credentials kept out of the stream's debug log, and definite versus uncertain APPEND results). The ticket flow over
 * HTTP and MariaDB is ArgoTicketsHttpTest.
 */
class ArgoMailTest extends TestCase
{
    private const MESSAGE = "Message-ID: <argo.arg-abcdefgh.0011@caesar-road.com>\r\nSubject: [ARG-ABCDEFGH] Test\r\n\r\nBody\r\n";

    public function test_english_message_for_arabic_interface_keeps_reporter_and_issue_content(): void
    {
        app()->setLocale('ar');
        $attachments = \Mockery::mock();
        $attachments->shouldReceive('orderBy')->with('position')->andReturnSelf();
        $attachments->shouldReceive('get')->andReturn(collect());
        $attachments->shouldReceive('where')->with('ticket_id', 7)->andReturnSelf();
        $db = \Mockery::mock(ConnectionInterface::class);
        $db->shouldReceive('table')->with('argo_ticket_attachments')->andReturn($attachments);
        DB::shouldReceive('connection')->with('mariadb')->andReturn($db);
        $ticket = (object) ['id' => 7, 'reference' => 'ARG-ABCDEFGH', 'title' => 'Flight search',
            'description' => "No results <tag>\nتفاصيل", 'submitted_at' => '2026-12-15 09:23:00'];
        $sender = ['name_ar' => 'محمد حكيم', 'name_en' => 'Mohammad Hakim', 'email' => 'head@caesar-road.com'];
        $message = (new \ReflectionMethod(ArgoDelivery::class, 'compose'))->invoke(app(ArgoDelivery::class), $ticket, $sender, ['dev@example.test']);
        // Only the two text parts are quoted-printable. A random boundary starting with
        // two hex digits can otherwise turn the header's boundary= value into a binary byte.
        [$headers, $multipart] = explode("\r\n\r\n", $message['bytes'], 2);
        $this->assertStringContainsString('From: Mohammad Hakim <head@caesar-road.com>', $headers);
        $this->assertStringContainsString('Subject: [Argo ARG-ABCDEFGH] Flight search', $headers);
        $this->assertSame(1, preg_match('/boundary="?([^"\s;]+)/i', $headers, $match));
        $parts = explode('--'.$match[1], $multipart);
        $this->assertCount(4, $parts);
        [, $plain] = explode("\r\n\r\n", $parts[1], 2);
        [, $html] = explode("\r\n\r\n", $parts[2], 2);
        $this->assertStringContainsString('Issue title: Flight search', quoted_printable_decode($plain));
        $body = quoted_printable_decode($html);
        $this->assertStringContainsString('<html lang="en" dir="ltr">', $body);
        $this->assertMatchesRegularExpression('~No results &lt;tag&gt;<br>\s*تفاصيل~u', $body);
        $this->assertMatchesRegularExpression('/Issue title.*Flight search.*Issue description.*No results.*Reference.*Reported by.*Mohammad Hakim/s', $body);
        $this->assertSame('ar', app()->getLocale());
    }

    private function client(ArgoImapFake $fake): ArgoImapClient
    {
        $client = new ArgoImapClient($fake);
        $client->open();
        $client->login('head@caesar-road.com', $fake->password);

        return $client;
    }

    private function failure(callable $action): ArgoMailFailure
    {
        try {
            $action();
        } catch (ArgoMailFailure $failure) {
            return $failure;
        }
        $this->fail('The IMAP step must fail.');
    }

    public function test_the_server_is_fixed_off_by_default_and_verifies_implicit_tls(): void
    {
        $this->assertFalse(config('argo.mail.enabled'), 'Sending stays off until the host environment enables it.');
        $this->assertSame(['mail.caesar-road.com', 465, 993, 'caesar-road.com'], [config('argo.mail.host'), config('argo.mail.smtp_port'), config('argo.mail.imap_port'), config('argo.mail.domain')]);
        $this->assertLessThan(300, config('argo.mail.timeout'));
        $server = new ArgoMailServer;
        $this->assertFalse($server->enabled());

        $smtp = $server->smtp('head@caesar-road.com', 'not-a-real-password')->getStream();
        $this->assertInstanceOf(SocketStream::class, $smtp);
        $imap = (new ReflectionProperty(ArgoImapClient::class, 'stream'))->getValue($server->imap());
        $this->assertInstanceOf(SocketStream::class, $imap);
        foreach ([[$smtp, 465], [$imap, 993]] as [$stream, $port]) {
            $this->assertSame(['mail.caesar-road.com', $port, true], [$stream->getHost(), $stream->getPort(), $stream->isTLS()], 'Implicit TLS, never STARTTLS or plain.');
            $ssl = $stream->getStreamOptions()['ssl'];
            $this->assertSame([true, true, false, 'mail.caesar-road.com'], [$ssl['verify_peer'], $ssl['verify_peer_name'], $ssl['allow_self_signed'], $ssl['peer_name']]);
            $this->assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $ssl['crypto_method']);
            $this->assertSame(30.0, $stream->getTimeout());
        }
    }

    public function test_only_a_safe_address_of_the_company_domain_is_a_corporate_identity(): void
    {
        foreach (['head@caesar-road.com' => true, 'Head.Name@CAESAR-ROAD.COM' => true, 'head@sub.caesar-road.com' => false, 'head@evil-caesar-road.com' => false,
            'head@caesar-road.com.evil.test' => false, 'head@example.test' => false, "head@caesar-road.com\r\nBcc: x@y.z" => false, 'head name@caesar-road.com' => false] as $email => $corporate) {
            $this->assertSame($corporate, ArgoMailboxes::corporate($email), $email);
        }
        $this->assertFalse(ArgoMailboxes::corporate(null));
    }

    public function test_the_sent_folder_is_the_one_marked_special_use_and_never_guessed(): void
    {
        $fake = new ArgoImapFake;
        $this->assertSame('INBOX.Sent', $this->client($fake)->sentFolder());
        $this->assertSame(['LOGIN', 'CAPABILITY', 'LIST'], $fake->commands);
        $this->assertStringContainsString('LIST (SPECIAL-USE) "" "*"', implode('', $fake->logged));

        // A server without the SPECIAL-USE capability may still mark the folder in a plain LIST.
        $plain = new ArgoImapFake;
        $plain->specialUse = false;
        $plain->list = ['* LIST (\\HasNoChildren \\Sent) "/" "Sent Items"'];
        $this->assertSame('Sent Items', $this->client($plain)->sentFolder());
        $this->assertStringContainsString('LIST "" "*"', implode('', $plain->logged));

        $atom = new ArgoImapFake;
        $atom->list = ['* LIST (\\Sent) "." INBOX.Gesendet'];
        $this->assertSame('INBOX.Gesendet', $this->client($atom)->sentFolder());

        foreach ([['* LIST (\\HasNoChildren) "." "INBOX.Sent"', '* LIST (\\HasNoChildren) "." "Sent"'], ['* LIST (\\Sent) "." "INBOX.Sent"', '* LIST (\\Sent) "." "Sent"']] as $list) {
            $fake = new ArgoImapFake;
            $fake->list = $list;
            $this->assertSame('sent_folder_unknown', $this->failure(fn () => $this->client($fake)->sentFolder())->reason, 'No mark or two marks: refuse, never pick by name.');
        }
    }

    public function test_the_password_never_reaches_the_debug_log_and_a_refused_sign_in_is_definite(): void
    {
        $fake = new ArgoImapFake;
        $fake->password = 'Pa"ss\\word 2026!';
        $this->client($fake)->close();
        $this->assertSame(['head@caesar-road.com'], $fake->logins);
        $this->assertStringNotContainsString('word 2026', implode('', $fake->logged));

        $wrong = new ArgoImapFake;
        $client = new ArgoImapClient($wrong);
        $client->open();
        $failure = $this->failure(fn () => $client->login('head@caesar-road.com', 'wrong-password'));
        $this->assertSame(['imap_login_failed', false], [$failure->reason, $failure->uncertain]);
        $this->assertStringNotContainsString('wrong-password', $failure->getMessage());

        $unsafe = new ArgoImapFake;
        $client = new ArgoImapClient($unsafe);
        $client->open();
        $this->assertSame('imap_value_unsupported', $this->failure(fn () => $client->login('head@caesar-road.com', "line\r\nA2 LOGOUT"))->reason);
        $this->assertSame([], $unsafe->commands, 'Nothing is written for a value that cannot be quoted.');
    }

    public function test_append_files_the_exact_bytes_seen_and_tells_definite_from_uncertain(): void
    {
        $fake = new ArgoImapFake;
        $client = $this->client($fake);
        $this->assertFalse($client->contains('INBOX.Sent', '<argo.arg-abcdefgh.0011@caesar-road.com>'));
        $client->append('INBOX.Sent', self::MESSAGE);
        $this->assertSame([self::MESSAGE], $fake->sent);
        $this->assertSame(['\\Seen'], $fake->flags);
        $this->assertStringNotContainsString('Body', implode('', $fake->logged), 'Message bytes stay out of the debug log.');
        $this->assertTrue($client->contains('INBOX.Sent', '<argo.arg-abcdefgh.0011@caesar-road.com>'));

        // Refused before the bytes, or refused after them with a tagged NO: certainly not filed.
        foreach (['refuse_before', 'refuse'] as $mode) {
            $refusing = new ArgoImapFake;
            $refusing->append = $mode;
            $failure = $this->failure(fn () => $this->client($refusing)->append('INBOX.Sent', self::MESSAGE));
            $this->assertSame(['append_refused', false], [$failure->reason, $failure->uncertain], $mode);
            $this->assertSame([], $refusing->sent, $mode);
        }

        // The bytes went out and the connection ended before the reply: the server may hold the copy.
        $dropping = new ArgoImapFake;
        $dropping->append = 'drop';
        $failure = $this->failure(fn () => $this->client($dropping)->append('INBOX.Sent', self::MESSAGE));
        $this->assertSame(['append_uncertain', true], [$failure->reason, $failure->uncertain]);
        $this->assertCount(1, $dropping->sent);
        $dropping->append = null;
        $this->assertTrue($this->client($dropping)->contains('INBOX.Sent', '<argo.arg-abcdefgh.0011@caesar-road.com>'), 'A later attempt finds it and files nothing twice.');
    }

    public function test_an_unreachable_server_is_a_definite_failure(): void
    {
        $fake = new ArgoImapFake;
        $fake->unreachable = true;
        $failure = $this->failure(fn () => (new ArgoImapClient($fake))->open());
        $this->assertSame(['imap_unavailable', false], [$failure->reason, $failure->uncertain]);
    }
}

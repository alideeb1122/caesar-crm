<?php

namespace Tests\Unit;

use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mime\Email;
use Tests\Feature\FinanceSmtpStream;
use Tests\TestCase;

require_once __DIR__.'/../Feature/FinanceDeliveryTest.php';

/**
 * The scripted SMTP server stores what a real receiving server stores: Symfony's SmtpTransport doubles a leading dot on every
 * DATA line (RFC 5321 4.5.2) and the server removes exactly one. No database, network or real mailbox is involved.
 */
class FinanceSmtpStreamTest extends TestCase
{
    public function test_a_quoted_printable_soft_break_before_a_dot_reaches_the_server_unstuffed_and_exact(): void
    {
        // 75 characters make the encoder soft-break so the next wire line starts with ".pdf", as in a long file label.
        $text = str_repeat('x', 75).".pdf, ticket.png\n.hidden first dot\nnormal a.b and ..double";
        $email = (new Email)->from('crm@example.test')->to('finance@example.test')->subject('dots')->text($text);
        $this->assertStringContainsString("=\r\n.pdf", $email->toString(), 'the encoder puts a dot at a line start');

        $smtp = (new FinanceSmtpStream)->setTimeout(5);
        (new EsmtpTransport('127.0.0.1', 2525, false, null, null, $smtp))->send($email);

        $this->assertCount(1, $smtp->accepted);
        [$recipient, $data] = $smtp->accepted[0];
        $this->assertSame('finance@example.test', $recipient);
        $this->assertStringContainsString("\r\n..pdf", $smtp->wire[0], 'the wire carries the transparency dot');
        $this->assertStringContainsString("\r\n..hidden", $smtp->wire[0]);
        // The MariaDB CI symptom: decoding the still-stuffed wire bytes joins the soft break into a doubled dot.
        $this->assertStringContainsString('x..pdf', quoted_printable_decode($smtp->wire[0]));
        $decoded = quoted_printable_decode($data);
        $this->assertStringContainsString(str_repeat('x', 75).'.pdf, ticket.png', $decoded);
        $this->assertStringNotContainsString('x..pdf', $decoded);
        $this->assertStringContainsString("\r\n.hidden first dot\r\n", $decoded);
        $this->assertStringContainsString('normal a.b and ..double', $decoded, 'dots inside a line are never touched');
        $this->assertSame(1, $smtp->dataCount);
    }

    public function test_a_dot_line_split_across_chunks_is_unstuffed_once(): void
    {
        $smtp = (new FinanceSmtpStream)->setTimeout(5);
        $smtp->initialize();
        foreach (["EHLO crm\r\n", "MAIL FROM:<crm@example.test>\r\n", "RCPT TO:<finance@example.test>\r\n", "DATA\r\n"] as $command) {
            $smtp->write($command);
        }
        // The same replace the transport uses, with the line break split from the dot between chunks.
        foreach (AbstractStream::replace("\r\n.", "\r\n..", (fn () => yield from ["Subject: s\r\n\r\nfirst\r", "\n.dot\r\n..", "two\r\nlast.\r\n"])()) as $chunk) {
            $smtp->write($chunk, false);
        }
        $smtp->write("\r\n.\r\n");

        $this->assertSame("Subject: s\r\n\r\nfirst\r\n..dot\r\n...two\r\nlast.\r\n", $smtp->wire[0]);
        $this->assertSame([['finance@example.test', "Subject: s\r\n\r\nfirst\r\n.dot\r\n..two\r\nlast.\r\n"]], $smtp->accepted);
    }
}

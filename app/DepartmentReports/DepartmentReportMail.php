<?php

namespace App\DepartmentReports;

use App\Identity\IdentityEmailTransport;
use App\Identity\OwnerSessions;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * DEPARTMENT-DAILY-REPORTS: one sent report mailed to the company director, the single active Owner account at its verified
 * recovery address, exactly as AttendanceDaySummaryMail does (the recipient never comes from the request or from code). $copyTo
 * sends the same report privately to one additional recipient (ReportCopies) instead, in Arabic and without the Owner link. The
 * message is short (department, writer, date, time, the counts and a link to the Owner's report page) and carries the stored
 * files themselves, the Word document and the spreadsheet when there is one, never a new rendering, so every retry sends
 * the same bytes. Outcomes: delivered when the SMTP server accepted it (not an inbox receipt), failed when it certainly did
 * not, unknown when it may have.
 */
final class DepartmentReportMail
{
    private const LOGO_CID = 'caesar-logo';

    public function __construct(private readonly IdentityEmailTransport $guard, private readonly OwnerSessions $owners) {}

    /**
     * $files: [path, download name, MIME] of each verified stored file. $claimed is asked once more after the SMTP
     * handshake; when the claim is gone nothing is transmitted.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $files
     * @return array{0: 'delivered'|'failed'|'unknown', 1: ?string, 2: ?int} outcome, safe code and recipient account
     */
    public function send(int $reportId, array $payload, array $files, callable $claimed, ?string $copyTo = null): array
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('A department report is never mailed inside a database transaction.');
        }
        [$address, $locale, $recipient] = $this->owner();
        if ($address === null) {
            return ['failed', 'recipient_unavailable', null];
        }
        if ($copyTo !== null) {
            [$address, $locale, $recipient] = [$copyTo, 'ar', null];
        }
        try {
            $transport = $this->guard->mailer()->getSymfonyTransport();
            $from = config('mail.from.address');
            if (! $transport instanceof EsmtpTransport || ! is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('email_delivery_transport_not_allowed');
            }
            $transport->setRestartThreshold(PHP_INT_MAX);
        } catch (Throwable) {
            return ['failed', 'transport_unavailable', $recipient];
        }
        try {
            $content = $this->content($reportId, $payload, $locale, $copyTo === null);
            $message = (new Email)->from(new Address($from, (string) config('mail.from.name')))->to($address)
                ->subject($content['subject'])->html($content['html'])->text($content['text'])
                ->embedFromPath(public_path('ui/vuexy/brand/logo.webp'), self::LOGO_CID, 'image/webp');
            foreach ($files as [$path, $name, $mime]) {
                $message->attachFromPath($path, $name, $mime);
            }
        } catch (Throwable) {
            return ['failed', 'message_unavailable', $recipient];
        }

        return [...$this->deliver($transport, $message, $claimed), $recipient];
    }

    /** @return array{0: ?string, 1: string, 2: ?int} the single active Owner's verified address, language and account */
    private function owner(): array
    {
        $recipients = $this->owners->owners()->whereNotNull('users.recovery_email')->whereNotNull('users.recovery_email_verified_at')
            ->limit(2)->get(['users.id', 'users.recovery_email', 'users.preferred_locale']);
        if ($recipients->count() !== 1 || filter_var($recipients->first()->recovery_email, FILTER_VALIDATE_EMAIL) === false) {
            return [null, 'ar', null];
        }
        $owner = $recipients->first();

        return [$owner->recovery_email, in_array($owner->preferred_locale, ['ar', 'en'], true) ? $owner->preferred_locale : 'ar', (int) $owner->id];
    }

    /**
     * Subject, HTML and text of the message from the payload alone.
     *
     * @return array{subject: string, html: string, text: string}
     */
    public function content(int $reportId, array $payload, string $locale, bool $link = true): array
    {
        $t = fn (string $key, array $replace = []): string => trans('department_reports.mail.'.$key, $replace, $locale);
        $department = DepartmentReportPayload::lines($payload, $locale)[0][1];
        $subject = $t('subject', ['department' => $department, 'date' => $payload['report_date']]);
        $facts = DepartmentReportFacts::present($payload['facts'], $locale);
        $lines = DepartmentReportPayload::lines($payload, $locale);
        $url = $link ? route('owner.department-reports.show', ['id' => $reportId, 'lang' => $locale]) : null;
        $attachments = $t(DepartmentReportFacts::hasRows($payload['facts']) ? 'attachments_both' : 'attachments_document');
        $view = ['emailLocale' => $locale, 'logoCid' => self::LOGO_CID, 'subject' => $subject, 'title' => $payload['title'], 'lines' => $lines,
            'note' => $facts['note'], 'counts' => $facts['counts'], 'url' => $url, 'attachments' => $attachments];
        $text = [$subject, '', $payload['title'], ''];
        foreach ($lines as [$label, $value]) {
            $text[] = $label.': '.$value;
        }
        $text[] = '';
        $text[] = $facts['note'];
        foreach ($facts['counts'] as [$label, $value]) {
            $text[] = '- '.$label.': '.$value;
        }

        return ['subject' => $subject, 'html' => view('mail.department-report', $view)->render(),
            'text' => implode("\n", [...$text, '', ...($url === null ? [] : [$t('open').': '.$url, '']), $attachments, '', $t('automatic')])];
    }

    /** Nothing was transmitted if the handshake fails or the claim lapsed; inside send only an SMTP 4xx/5xx reply proves refusal. */
    private function deliver(EsmtpTransport $transport, Email $message, callable $claimed): array
    {
        try {
            $transport->start();
        } catch (Throwable) {
            return ['failed', 'smtp_unavailable'];
        }
        if (! $claimed()) {
            return ['failed', 'claim_lost'];
        }
        try {
            $sent = $transport->send($message);
        } catch (UnexpectedResponseException $refusal) {
            $code = $refusal->getCode();

            return $code >= 400 && $code <= 599 ? ['failed', 'smtp_rejected'] : ['unknown', 'smtp_outcome_unknown'];
        } catch (Throwable) {
            return ['unknown', 'smtp_outcome_unknown'];
        }

        return $sent === null ? ['unknown', 'smtp_outcome_unknown'] : ['delivered', null];
    }
}

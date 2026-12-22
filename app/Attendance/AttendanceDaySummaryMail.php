<?php

namespace App\Attendance;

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
 * HR-WORKSPACE (D-284): one day summary mailed once to the company director, who is the single active Owner account at its
 * verified recovery address, the same address the identity mails already use. The recipient is never taken from the
 * request, and no address is written in code or configuration here. $copyTo sends the same summary privately to one additional
 * recipient (ReportCopies) instead, in Arabic. The message carries the branded summary and the XLSX
 * of the same frozen payload, in the Owner's preferred language, through the guarded real SMTP transport
 * (IdentityEmailTransport), outside any database transaction. Outcomes follow FinanceMessage: delivered when the SMTP server
 * accepted it (not an inbox receipt), failed when it certainly did not, unknown when it may have.
 */
final class AttendanceDaySummaryMail
{
    private const LOGO_CID = 'caesar-logo';

    /** People listed in the mail body at most; the attached file always has everyone. */
    private const BODY_ROWS = 40;

    public function hasVerifiedOwner(): bool
    {
        return $this->owner()[0] !== null;
    }

    public function __construct(
        private readonly IdentityEmailTransport $guard,
        private readonly OwnerSessions $owners,
        private readonly AttendanceDaySummaryRenderer $renderer,
        private readonly Exports\AttendanceExportFiles $files,
    ) {}

    /**
     * $claimed is asked once more after the SMTP handshake; when the claim is gone nothing is transmitted.
     *
     * @return array{0: 'delivered'|'failed'|'unknown', 1: ?string, 2: ?int} outcome, safe code and recipient account
     */
    public function send(array $payload, callable $claimed, ?string $copyTo = null): array
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('A day summary is never mailed inside a database transaction.');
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
        $path = null;
        try {
            try {
                $path = $this->renderer->render($payload, $locale);
                $content = $this->content($payload, $locale);
                $message = (new Email)->from(new Address($from, (string) config('mail.from.name')))->to($address)
                    ->subject($content['subject'])->html($content['html'])->text($content['text'])
                    ->embedFromPath(public_path('ui/vuexy/brand/logo.webp'), self::LOGO_CID, 'image/webp')
                    ->attachFromPath($path, AttendanceDaySummaryRenderer::filename($payload), AttendanceDaySummaryRenderer::MIME);
            } catch (Throwable) {
                return ['failed', 'message_unavailable', $recipient];
            }

            return [...$this->deliver($transport, $message, $claimed), $recipient];
        } finally {
            if ($path !== null) {
                try {
                    $this->files->discard($path);
                } catch (Throwable $cleanup) {
                    report($cleanup);
                }
            }
        }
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
     * Subject, HTML and text of the summary from the payload alone.
     *
     * @return array{subject: string, html: string, text: string}
     */
    public function content(array $payload, string $locale): array
    {
        $t = fn (string $key, array $replace = []): string => trans('hr_workspace.mail.'.$key, $replace, $locale);
        $captured = AttendanceToday::local($payload['captured_at']);
        $counts = [];
        foreach (['on_duty', 'people_today', 'open_today', 'closed_today', 'review_today'] as $count) {
            $counts[] = [trans('hr_workspace.file.counts.'.$count, [], $locale), (string) $payload['counts'][$count]];
        }
        $onDuty = array_map(fn (array $row): array => [AttendanceToday::name($row, 'name', $locale), AttendanceToday::name($row, 'department', $locale),
            trans('hr_workspace.mail.since', ['time' => AttendanceToday::local($row['start_utc'])], $locale)], array_slice($payload['on_duty'], 0, self::BODY_ROWS));
        $more = max(0, count($payload['on_duty']) - self::BODY_ROWS);
        $requester = is_array($payload['requested_by'] ?? null) ? AttendanceToday::name($payload['requested_by'], 'name', $locale) : '';
        $view = ['emailLocale' => $locale, 'logoCid' => self::LOGO_CID, 'title' => $t('title', ['date' => $payload['work_date']]),
            'intro' => $t('intro', ['time' => $captured, 'name' => $requester]), 'counts' => $counts, 'onDuty' => $onDuty, 'more' => $more];
        $text = [$t('subject', ['date' => $payload['work_date']]), '', $view['intro'], ''];
        foreach ($counts as [$label, $value]) {
            $text[] = $label.': '.$value;
        }
        $text[] = '';
        $text[] = $t('on_duty_title');
        foreach ($onDuty === [] ? [[$t('none_on_duty'), '', '']] : $onDuty as [$name, $department, $since]) {
            $text[] = '- '.trim($name.' — '.$department.' — '.$since, ' —');
        }
        if ($more > 0) {
            $text[] = $t('more', ['count' => $more]);
        }

        return ['subject' => $t('subject', ['date' => $payload['work_date']]), 'html' => view('mail.attendance-summary', $view)->render(),
            'text' => implode("\n", [...$text, '', $t('attachment'), '', $t('automatic')])];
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

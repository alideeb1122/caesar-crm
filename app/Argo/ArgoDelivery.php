<?php

namespace App\Argo;

use App\Identity\IdentityEmailTransport;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * The one email of an Argo ticket and its two separate outcomes (D-288), always outside a database transaction.
 *
 * SMTP: a claim moves pending or failed to sending; only that request finishes it. The message is composed from the
 * ticket, its stored files and the department's open Argo recipients, from the sender's own mailbox, and its exact bytes
 * are stored before the SMTP session. accepted means the server accepted it (not an inbox receipt); failed means it
 * certainly was not sent (nothing reached the server, or the server refused with a 4xx/5xx reply); unknown means it may
 * have been. Only failed (or a never attempted pending) is ever sent again, deliberately and by the sender; unknown, and a
 * claim abandoned past the identity lease, is never resent.
 *
 * Sent copy: only after acceptance, the same stored bytes are filed in the sender's own server-side Sent folder (RFC 6154
 * special use) over IMAP, so Outlook syncs them. The folder is first searched for the message's Message-ID, so a retry after
 * an uncertain or failed copy never files it twice, and a copy retry never touches SMTP.
 */
final class ArgoDelivery
{
    private const TIMEZONE = 'Asia/Damascus';

    public function __construct(
        private readonly ArgoMailboxes $mailboxes,
        private readonly ArgoRecipients $recipients,
        private readonly ArgoMailServer $server,
        private readonly ArgoFiles $files,
    ) {}

    /** One SMTP attempt by the sender for a message that certainly was not sent yet, then its Sent copy once accepted. */
    public function send(int $ticketId, int $senderId): void
    {
        $database = $this->database();
        if ($database->transactionLevel() !== 0) {
            throw new RuntimeException('An Argo ticket is never mailed inside a database transaction.');
        }
        if ($database->table('argo_ticket_deliveries')->where('ticket_id', $ticketId)->where('sender_user_id', $senderId)->whereIn('smtp_state', ['pending', 'failed'])
            ->update(['smtp_state' => 'sending', 'smtp_attempted_at' => DB::raw('UTC_TIMESTAMP(6)'), 'smtp_completed_at' => null, 'smtp_error' => null,
                'smtp_attempts' => DB::raw('smtp_attempts + 1'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]) !== 1) {
            return;
        }
        $row = $database->table('argo_ticket_deliveries')->where('ticket_id', $ticketId)->first();
        $claimed = fn (): bool => $database->table('argo_ticket_deliveries')->where('ticket_id', $ticketId)->where('smtp_state', 'sending')
            ->where('smtp_attempted_at', $row->smtp_attempted_at)->exists();
        try {
            [$state, $error] = $this->transmit($row, $claimed);
        } catch (Throwable $failure) {
            Log::warning('argo_ticket_mail_interrupted', ['exception' => $failure::class]);
            [$state, $error] = ['unknown', 'delivery_interrupted'];
        }
        $database->table('argo_ticket_deliveries')->where('ticket_id', $ticketId)->where('smtp_state', 'sending')->where('smtp_attempted_at', $row->smtp_attempted_at)
            ->update(['smtp_state' => $state, 'smtp_error' => $error, 'smtp_completed_at' => DB::raw('UTC_TIMESTAMP(6)'),
                'copy_state' => $state === 'accepted' ? 'pending' : null, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        if ($state === 'accepted') {
            $this->saveCopy($ticketId, $senderId);
        }
    }

    /** One attempt to file the accepted message in the sender's Sent folder; SMTP is never involved. */
    public function saveCopy(int $ticketId, int $senderId): void
    {
        $database = $this->database();
        if ($database->transactionLevel() !== 0) {
            throw new RuntimeException('An Argo Sent copy is never saved inside a database transaction.');
        }
        if ($database->table('argo_ticket_deliveries')->where('ticket_id', $ticketId)->where('sender_user_id', $senderId)->where('smtp_state', 'accepted')
            ->where(fn ($query) => $query->whereIn('copy_state', ['pending', 'failed', 'unknown'])
                ->orWhere(fn ($stale) => $stale->where('copy_state', 'saving')->whereRaw('copy_attempted_at <= UTC_TIMESTAMP(6) - INTERVAL '.IdentityEmailTransport::LEASE_SECONDS.' SECOND')))
            ->update(['copy_state' => 'saving', 'copy_attempted_at' => DB::raw('UTC_TIMESTAMP(6)'), 'copy_completed_at' => null, 'copy_error' => null,
                'copy_attempts' => DB::raw('copy_attempts + 1'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]) !== 1) {
            return;
        }
        $row = $database->table('argo_ticket_deliveries')->where('ticket_id', $ticketId)->first();
        [$state, $error] = $this->file($row);
        $database->table('argo_ticket_deliveries')->where('ticket_id', $ticketId)->where('copy_state', 'saving')->where('copy_attempted_at', $row->copy_attempted_at)
            ->update(['copy_state' => $state, 'copy_error' => $error, 'copy_completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    /** SQL flags read with a delivery row (alias d): whether each in-flight claim has outlived the identity lease. */
    public static function lapsedColumns(): string
    {
        $lease = 'UTC_TIMESTAMP(6) - INTERVAL '.IdentityEmailTransport::LEASE_SECONDS.' SECOND';

        return "(d.smtp_state = 'sending' AND d.smtp_attempted_at <= $lease) AS smtp_lapsed, (d.copy_state = 'saving' AND d.copy_attempted_at <= $lease) AS copy_lapsed";
    }

    /**
     * The read state of a delivery row selected with lapsedColumns: a claim left in flight past the identity lease may or
     * may not have finished, so it reads as unknown, never as sent or saved.
     *
     * @return array{smtp: string, copy: ?string}
     */
    public static function states(object $row): array
    {
        return [
            'smtp' => (int) ($row->smtp_lapsed ?? 0) === 1 ? 'unknown' : (string) $row->smtp_state,
            'copy' => (int) ($row->copy_lapsed ?? 0) === 1 ? 'unknown' : $row->copy_state,
        ];
    }

    /** @return array{0: 'accepted'|'failed'|'unknown', 1: ?string} */
    private function transmit(object $row, callable $claimed): array
    {
        try {
            $sender = $this->mailboxes->credentials((int) $row->sender_user_id);
            $ticket = $this->database()->table('argo_tickets as t')->join('users as u', 'u.id', '=', 't.submitted_by_user_id')->where('t.id', $row->ticket_id)
                ->first(['t.id', 't.reference', 't.department_id', 't.title', 't.description', 't.submitted_at', 'u.preferred_locale']);
            $to = array_map(fn (object $recipient): string => $recipient->email_address, $this->recipients->open((int) $ticket->department_id));
            if ($to === []) {
                throw new ArgoMailFailure('no_recipients');
            }
            $message = $this->compose($ticket, $sender, $to);
            $stored = $this->files->put($message['bytes']);
            $recorded = $this->database()->table('argo_ticket_deliveries')->where('ticket_id', $row->ticket_id)->where('smtp_state', 'sending')
                ->where('smtp_attempted_at', $row->smtp_attempted_at)->update([
                    'sender_email' => $sender['email'], 'recipients_json' => json_encode($to, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'message_id' => $message['id'],
                    'message_key' => $stored['key'], 'message_sha256' => $stored['sha256'], 'message_size' => $stored['size'], 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
                ]);
            if ($recorded !== 1) {
                $this->files->discard($stored['key']);
                throw new ArgoMailFailure('claim_lost');
            }
            if ($row->message_key !== null) {
                // An earlier composition was certainly never sent; only the stored message of this attempt counts now.
                $this->files->discard($row->message_key);
            }
        } catch (ArgoMailFailure $failure) {
            return ['failed', $failure->reason];
        } catch (Throwable $error) {
            Log::warning('argo_ticket_message_unavailable', ['exception' => $error::class]);

            return ['failed', 'message_unavailable'];
        }
        try {
            // Nothing is transmitted before the handshake (and authentication) completes.
            $transport = $this->server->smtp($sender['email'], $sender['secret']);
            $transport->start();
        } catch (Throwable) {
            return ['failed', 'smtp_unavailable'];
        }
        try {
            if (! $claimed()) {
                return ['failed', 'claim_lost'];
            }
            try {
                $sent = $transport->send(new RawMessage($message['bytes']), new Envelope(new Address($sender['email']), array_map(fn (string $address): Address => new Address($address), $to)));
            } catch (UnexpectedResponseException $refusal) {
                $code = $refusal->getCode();

                return $code >= 400 && $code <= 599 ? ['failed', 'smtp_rejected'] : ['unknown', 'smtp_outcome_unknown'];
            } catch (Throwable) {
                return ['unknown', 'smtp_outcome_unknown'];
            }

            return $sent === null ? ['unknown', 'smtp_outcome_unknown'] : ['accepted', null];
        } finally {
            try {
                $transport->stop();
            } catch (Throwable) {
                // The outcome above stands; closing the session sends nothing.
            }
        }
    }

    /** @return array{0: 'saved'|'failed'|'unknown', 1: ?string} */
    private function file(object $row): array
    {
        $appending = false;
        $imap = null;
        try {
            $sender = $this->mailboxes->credentials((int) $row->sender_user_id, (string) $row->sender_email);
            $bytes = file_get_contents($this->files->verified((string) $row->message_key, (string) $row->message_sha256, (int) $row->message_size));
            if (! is_string($bytes)) {
                throw new ArgoMailFailure('message_unavailable');
            }
            $imap = $this->server->imap();
            $imap->open();
            $imap->login($sender['email'], $sender['secret']);
            $folder = $imap->sentFolder();
            if (! $imap->contains($folder, '<'.$row->message_id.'>')) {
                $appending = true;
                $imap->append($folder, $bytes);
            }

            return ['saved', null];
        } catch (ArgoMailFailure $failure) {
            return [$failure->uncertain ? 'unknown' : 'failed', $failure->reason];
        } catch (Throwable $error) {
            Log::warning('argo_ticket_copy_interrupted', ['exception' => $error::class]);

            return $appending ? ['unknown', 'copy_interrupted'] : ['failed', 'copy_unavailable'];
        } finally {
            $imap?->close();
        }
    }

    /**
     * The message in the sender's language: subject with the reference, the ticket text, who reported it and when, and the
     * stored attachments themselves. Argo's developers reply by email; there is no CRM link they could open.
     *
     * @param  array{email: string, name_ar: string, name_en: string}  $sender
     * @param  list<string>  $to
     * @return array{id: string, bytes: string}
     */
    private function compose(object $ticket, array $sender, array $to): array
    {
        $locale = in_array($ticket->preferred_locale, ['ar', 'en'], true) ? $ticket->preferred_locale : 'ar';
        $name = $locale === 'ar' ? ($sender['name_ar'] ?: $sender['name_en']) : ($sender['name_en'] ?: $sender['name_ar']);
        $t = fn (string $key, array $replace = []): string => trans('argo.mail.'.$key, $replace, $locale);
        $submitted = (new DateTimeImmutable($ticket->submitted_at, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d H:i');
        $attachments = $this->database()->table('argo_ticket_attachments')->where('ticket_id', $ticket->id)->orderBy('position')
            ->get(['original_name', 'storage_key', 'mime_type', 'size_bytes', 'sha256']);
        $subject = $t('subject', ['reference' => $ticket->reference, 'title' => $ticket->title]);
        $lines = [[$t('reference'), $ticket->reference], [$t('reporter'), $name], [$t('submitted_at'), $submitted.' '.$t('timezone')], [$t('attachments'), (string) $attachments->count()]];
        $text = [$subject, ''];
        foreach ($lines as [$label, $value]) {
            $text[] = $label.': '.$value;
        }
        $id = sprintf('argo.%s.%s@%s', strtolower($ticket->reference), bin2hex(random_bytes(12)), config('argo.mail.domain'));
        $email = (new Email)->from(new Address($sender['email'], $name))->to(...$to)->subject($subject)
            ->text(implode("\n", [...$text, '', $t('description').':', $ticket->description, '', $t('reply')]))
            ->html(view('mail.argo-ticket', ['emailLocale' => $locale, 'subject' => $subject, 'title' => $ticket->title, 'lines' => $lines,
                'description' => $ticket->description])->render());
        foreach ($attachments as $file) {
            $email->attachFromPath($this->files->verified($file->storage_key, $file->sha256, (int) $file->size_bytes), $file->original_name, $file->mime_type);
        }
        $email->getHeaders()->addIdHeader('Message-ID', $id);
        $email->getHeaders()->addDateHeader('Date', new DateTimeImmutable);

        return ['id' => $id, 'bytes' => $email->toString()];
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}

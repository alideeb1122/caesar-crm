<?php

namespace App\Finance;

use App\Identity\IdentityEmailTransport;
use App\Reservations\ReservationAttachmentStore;
use App\Reservations\TicketFileReadiness;
use App\Visa\VisaFileReadiness;
use Closure;
use finfo;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * One financial email to one recipient: verified private file bytes, the frozen branded content and the SMTP boundary.
 * The outcome is delivered only when the configured SMTP server accepted the message; that is not an inbox receipt.
 * failed means the message was certainly not accepted; unknown means it may have been.
 */
final class FinanceMessage
{
    private const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    private const MAX_BYTES = 10485760;

    public const MAX_FILES = 10;

    private const LOGO_CID = 'caesar-logo';

    /** Record rows in display order; catalog rows read the stored name snapshots. */
    private const FIELDS = [
        'request_mode', 'country', 'visa_type', 'service', 'supplier', 'custom_supplier_name', 'transport_from', 'transport_to', 'payment_status',
        'cash_location', 'cash_method', 'cash_channel', 'customer_type', 'customer_name', 'phone', 'passports', 'submission_date', 'status', 'currency_code', 'sale_amount',
        'cost_amount', 'profit_amount', 'refund_to_customer', 'refund_from_supplier', 'refund_result_amount', 'initial_notes',
    ];

    /** Stored codes shown through the request screen's own translations. */
    private const CODES = [
        'request_mode' => 'visa_request_ui.modes', 'status' => 'visa_request_ui.statuses', 'payment_status' => 'visa_request_ui.payment_statuses',
        'customer_type' => 'visa_request_ui.customer_types', 'cash_location' => 'visa_request_ui.cash_locations',
        'cash_method' => 'visa_request_ui.cash_method_options', 'cash_channel' => 'visa_request_ui.cash_channels',
    ];

    private const FLAGS = ['requires_transport_route_snapshot'];

    /** Air ticket record codes and their finance_mail.ticket translation groups. */
    private const TICKET_CODES = ['operation_type' => 'operations', 'customer_type' => 'customer_types', 'payment_status' => 'payment_statuses',
        'cash_location' => 'cash_locations', 'fare_mode' => 'fare_modes'];

    /** Frozen air ticket record keys whose correction row uses another ticket field label. */
    private const TICKET_CHANGE_LABELS = ['supplier_name_snapshot' => 'supplier', 'supplier_id' => 'supplier_id', 'flight_at_local' => 'flight_at',
        'sale_amount' => 'sale_amount', 'cost_amount' => 'cost_amount', 'result_amount' => 'result_amount', 'fare_lines' => 'fare_lines', 'attachments' => 'attachments'];

    /** Frozen air ticket amounts; a correction row shows each side with that side's frozen currency. */
    private const TICKET_AMOUNTS = ['sale_amount', 'cost_amount', 'result_amount', 'refund_from_supplier', 'refund_to_customer'];

    public function __construct(
        private readonly IdentityEmailTransport $guard,
        private readonly VisaFileReadiness $readiness,
        private readonly TicketFileReadiness $tickets,
        private readonly ReservationAttachmentStore $reservationFiles,
    ) {}

    /**
     * The guarded real SMTP transport, refused before any claim when misconfigured. Restarting after an accepted message
     * could throw after acceptance, so it is turned off: in the installed SmtpTransport a threshold of 0 restarts after
     * every message, hence the largest integer instead.
     */
    public function transport(): EsmtpTransport
    {
        $transport = $this->guard->mailer()->getSymfonyTransport();
        $from = config('mail.from.address');
        if (! $transport instanceof EsmtpTransport || ! is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('email_delivery_transport_not_allowed');
        }

        return $transport->setRestartThreshold(PHP_INT_MAX);
    }

    /**
     * $claimed is asked once more right before the message is handed to SMTP, after the file copy and the handshake; when
     * the claim is no longer valid nothing is transmitted.
     *
     * @param  Closure(): bool  $claimed
     * @return array{0: 'delivered'|'failed'|'unknown', 1: ?string} result and safe code
     */
    public function send(object $notification, #[SensitiveParameter] string $email, int $attempt, Closure $claimed): array
    {
        $spools = [];
        try {
            try {
                $files = $this->files($notification, $spools);
            } catch (Throwable) {
                return ['failed', 'attachment_unreadable'];
            }
            if (is_string($files)) {
                return ['failed', $files];
            }
            try {
                $payload = json_decode($notification->payload_snapshot, true, 512, JSON_THROW_ON_ERROR);
                if (($notification->air_ticket_id ?? null) !== null) {
                    // S-07-S1-T: the unscanned label follows the files checked just now, never the frozen payload.
                    $payload['unscanned_files'] = array_values(array_map(fn (array $file): string => $file[1], array_filter($files, fn (array $file): bool => $file[3] === true)));
                }
                $content = $this->render($payload, $attempt);
                $message = (new Email)->from(new Address(config('mail.from.address'), (string) config('mail.from.name')))->to($email)
                    ->subject($content['subject'])->html($content['html'])->text($content['text'])
                    ->embedFromPath(public_path('ui/vuexy/brand/logo.webp'), self::LOGO_CID, 'image/webp');
                foreach ($files as [$spool, $name, $mime]) {
                    $message->attach($spool, $name, $mime);
                }
                $transport = $this->transport();
            } catch (Throwable) {
                return ['failed', 'message_unavailable'];
            }

            return $this->deliver($transport, $message, $claimed);
        } finally {
            // Closing spools cannot change an outcome that was already decided above.
            foreach ($spools as $spool) {
                try {
                    if (is_resource($spool)) {
                        fclose($spool);
                    }
                } catch (Throwable) {
                }
            }
        }
    }

    /** Nothing was transmitted if the handshake fails or the claim lapsed; inside send only an SMTP 4xx/5xx reply proves refusal. */
    private function deliver(EsmtpTransport $transport, Email $message, Closure $claimed): array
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

    /**
     * The notification's own snapshotted files (1-10), copied by bounded streaming into private temporary spools and checked
     * there: size, SHA-256 and detected MIME must match the stored row and snapshot. A logically removed file keeps its
     * historical bytes (D-194) unless a scan after it became available (scanned_at later than available_at) marks a later
     * finding; quarantined files are never sent. A pending_scan file is sent only while the shared VisaFileReadiness S13
     * Staging exception is active, never in Production whatever the frozen payload or a flag says. No scan state is written.
     *
     * @param  list<resource>  $spools  every opened spool, closed by the caller on all exits
     * @return list<array{0: resource, 1: string, 2: string}>|string spools with filename and MIME, or a safe failure code
     */
    private function files(object $notification, array &$spools): array|string
    {
        if (($notification->air_ticket_id ?? null) !== null) {
            return $this->ticketFiles($notification, $spools);
        }
        if (($notification->ground_transport_order_id ?? null) !== null) {
            return $this->groundFiles($notification, $spools);
        }
        $rows = DB::connection('mariadb')->table('finance_notification_attachments as s')->join('visa_attachments as a', 'a.id', '=', 's.visa_attachment_id')
            ->where('s.finance_notification_id', $notification->id)->orderBy('s.id')->limit(self::MAX_FILES + 1)
            ->get(['s.filename_snapshot', 's.sha256_snapshot', 'a.visa_request_id', 'a.attachment_context', 'a.scan_status', 'a.scanned_at', 'a.available_at',
                'a.removed_at', 'a.storage_key', 'a.mime_type', 'a.size_bytes', 'a.sha256']);
        if ($rows->isEmpty() || $rows->count() > self::MAX_FILES) {
            return 'attachment_unavailable';
        }
        $root = $this->root('visa_attachments');
        $files = [];
        foreach ($rows as $row) {
            $historical = $row->scan_status === 'removed' && $row->available_at !== null && ($row->scanned_at === null || $row->scanned_at <= $row->available_at);
            if ((int) $row->visa_request_id !== (int) $notification->visa_request_id || $row->attachment_context !== 'approved'
                || ($row->scan_status !== 'available' && ! $historical && ! ($row->scan_status === 'pending_scan' && $this->readiness->usable($row)))
                || $row->sha256 !== $row->sha256_snapshot || ! in_array($row->mime_type, self::MIME_TYPES, true)
                || (int) $row->size_bytes < 1 || (int) $row->size_bytes > self::MAX_BYTES || preg_match('/\A[0-9a-f]{64}\z/', $row->storage_key) !== 1) {
                return 'attachment_unavailable';
            }
            $file = $this->spool($root, $row, $spools);
            if (is_string($file)) {
                return $file;
            }
            $files[] = $file;
        }

        return $files;
    }

    /**
     * Air ticket files: the ticket's own frozen rows, each ready through ticketFileReady (genuinely available now, or removed
     * later after genuine availability for a notice written before the removal, D-194) with the frozen hash, or (D-262)
     * an active pending_scan air ticket test file while the reservations Staging exception is active (TicketFileReadiness),
     * never in Production and never once removed, whatever the payload says. The same bounded
     * private spool copy then re-checks size, hash and MIME. The fourth element marks an unscanned test file. No scan
     * state is written.
     *
     * @param  list<resource>  $spools
     * @return list<array{0: resource, 1: string, 2: string, 3: bool}>|string
     */
    private function ticketFiles(object $notification, array &$spools): array|string
    {
        [$rows, $frozen] = $this->ticketRows((int) $notification->id, false);
        if ($rows->isEmpty() || $rows->count() > self::MAX_FILES || $rows->count() !== $frozen) {
            return 'attachment_unavailable';
        }
        $root = $this->root('reservation_attachments');
        $files = [];
        foreach ($rows as $row) {
            if (! $this->ticketRowUsable($row, $notification)) {
                return 'attachment_unavailable';
            }
            $file = $this->spool($root, $row, $spools);
            if (is_string($file)) {
                return $file;
            }
            $files[] = [...$file, $this->tickets->unscannedTest($row)];
        }

        return $files;
    }

    /**
     * What an air ticket notice's frozen file rows allow now, from metadata only; no byte is read and nothing is written (D-263).
     * held: a frozen row can never pass the sender, whatever the scanner or storage does later: another ticket's file, a changed
     * hash, invalid stored metadata, quarantined, or removed without the proven earlier availability of ticketFileReady (a
     * pending file removed before any scan included), or a snapshot row is missing. usable: every row passes the sender's
     * metadata rule now; the bytes are still unproven, so a missing or changed copy keeps the notice waiting, never sent.
     * waiting: anything else, such as a normal pending scan. With $lock the attachment rows are share-locked.
     *
     * @return 'held'|'usable'|'waiting'
     */
    public function ticketFileState(object $notification, bool $lock = false): string
    {
        [$rows, $frozen] = $this->ticketRows((int) $notification->id, $lock);

        return $this->ticketRowsState($rows, $frozen, $notification);
    }

    /**
     * ticketFileState's rule over already read rows, for batched readers: $rows are the notice's first frozen rows in snapshot
     * order (at most MAX_FILES + 1) with the columns of ticketRowColumns, and $frozen the notice's stored snapshot count.
     *
     * @return 'held'|'usable'|'waiting'
     */
    public function ticketRowsState(Collection $rows, int $frozen, object $notification): string
    {
        if ($rows->isEmpty() || $rows->count() > self::MAX_FILES || $rows->count() !== $frozen) {
            return 'held';
        }
        $held = $rows->contains(fn (object $row): bool => (int) $row->air_ticket_id !== (int) $notification->air_ticket_id || $row->sha256 !== $row->sha256_snapshot
            || ! $this->validStored($row) || $row->scan_status === 'quarantined'
            || (($row->removed_at !== null || $row->scan_status === 'removed') && ! self::ticketFileReady($row)));

        return match (true) {
            $held => 'held',
            $rows->every(fn (object $row): bool => $this->ticketRowUsable($row, $notification)) => 'usable',
            default => 'waiting',
        };
    }

    /** @return array{0: Collection, 1: int} the notice's frozen ticket rows (at most one over the limit) and their stored count */
    private function ticketRows(int $notificationId, bool $lock): array
    {
        $database = DB::connection('mariadb');
        $rows = $database->table('finance_notification_attachments as s')
            ->join('reservation_attachments as a', 'a.id', '=', 's.reservation_attachment_id')
            ->join('finance_notifications as n', 'n.id', '=', 's.finance_notification_id')
            ->where('s.finance_notification_id', $notificationId)->orderBy('s.id')->limit(self::MAX_FILES + 1)->when($lock, fn ($query) => $query->sharedLock())
            ->get(self::ticketRowColumns());

        return [$rows, $database->table('finance_notification_attachments')->where('finance_notification_id', $notificationId)->count()];
    }

    /** Columns of one frozen ticket row joined as s (snapshot), a (reservation_attachments) and n (finance_notifications). */
    public static function ticketRowColumns(): array
    {
        return ['s.filename_snapshot', 's.sha256_snapshot', 'a.air_ticket_id', 'a.scan_status', 'a.created_at', 'a.scanned_at', 'a.available_at', 'a.removed_at',
            'a.storage_key', 'a.storage_backend', 'a.purged_at', 'a.mime_type', 'a.size_bytes', 'a.sha256', 'n.created_at as notice_created_at', self::ticketRemovalProof(),
            DB::raw('UTC_TIMESTAMP(6) AS checked_at')];
    }

    /** The sender's metadata rule for one frozen ticket row: the ticket's own, ready or a Staging test file, the frozen hash, valid storage data. */
    private function ticketRowUsable(object $row, object $notification): bool
    {
        return (int) $row->air_ticket_id === (int) $notification->air_ticket_id && (self::ticketFileReady($row) || $this->tickets->unscannedTest($row))
            && $row->sha256 === $row->sha256_snapshot && $this->validStored($row);
    }

    private function validStored(object $row): bool
    {
        return in_array($row->mime_type, self::MIME_TYPES, true) && (int) $row->size_bytes >= 1 && (int) $row->size_bytes <= self::MAX_BYTES
            && preg_match('/\A[0-9a-f]{64}\z/', $row->storage_key) === 1;
    }

    /**
     * Whether an air ticket notice's frozen files would pass the sender's own checks now (owner, availability, private path,
     * size, SHA-256, MIME), through the same spool copy; nothing is sent and no state is written.
     */
    public function ticketFilesReady(object $notification): bool
    {
        $spools = [];
        try {
            return is_array($this->ticketFiles($notification, $spools));
        } finally {
            foreach ($spools as $spool) {
                if (is_resource($spool)) {
                    fclose($spool);
                }
            }
        }
    }

    /**
     * Ground transport files (D-054: 0-10): the order's own frozen rows, each genuinely available now and not removed, with the
     * frozen hash, through the same private spool copy. The frozen payload must name exactly the stored snapshot rows, so a
     * notice is sent without attachments only when it froze none. A removed file fails closed until a ground correction can
     * prove its revision; no test release or pending_scan exception exists. No scan state is written.
     *
     * @param  list<resource>  $spools
     * @return list<array{0: resource, 1: string, 2: string}>|string
     */
    private function groundFiles(object $notification, array &$spools): array|string
    {
        $database = DB::connection('mariadb');
        $rows = $database->table('finance_notification_attachments as s')->join('reservation_attachments as a', 'a.id', '=', 's.reservation_attachment_id')
            ->where('s.finance_notification_id', $notification->id)->orderBy('s.id')->limit(self::MAX_FILES + 1)
            ->get(['a.id as attachment_id', 's.filename_snapshot', 's.sha256_snapshot', 'a.ground_transport_order_id', 'a.scan_status', 'a.created_at', 'a.scanned_at', 'a.available_at',
                'a.removed_at', 'a.storage_key', 'a.storage_backend', 'a.purged_at', 'a.mime_type', 'a.size_bytes', 'a.sha256', DB::raw('UTC_TIMESTAMP(6) AS checked_at')]);
        $frozen = $database->table('finance_notification_attachments')->where('finance_notification_id', $notification->id)->count();
        $payload = json_decode($database->table('finance_notifications')->where('id', $notification->id)->value('payload_snapshot') ?? 'null', true);
        $snapshots = $rows->map(fn (object $row): array => ['id' => (int) $row->attachment_id, 'name' => $row->filename_snapshot, 'sha256' => $row->sha256_snapshot])->all();
        if (! is_array($payload['files'] ?? null) || ! array_is_list($payload['files']) || $snapshots !== $payload['files']
            || $rows->count() !== $frozen || $frozen > self::MAX_FILES) {
            return 'attachment_unavailable';
        }
        $root = $frozen === 0 ? null : $this->root('reservation_attachments');
        $files = [];
        foreach ($rows as $row) {
            if ((int) $row->ground_transport_order_id !== (int) $notification->ground_transport_order_id || ! self::groundFileReady($row)
                || $row->sha256 !== $row->sha256_snapshot || ! in_array($row->mime_type, self::MIME_TYPES, true)
                || (int) $row->size_bytes < 1 || (int) $row->size_bytes > self::MAX_BYTES || preg_match('/\A[0-9a-f]{64}\z/', $row->storage_key) !== 1) {
                return 'attachment_unavailable';
            }
            $file = $this->spool($root, $row, $spools);
            if (is_string($file)) {
                return $file;
            }
            $files[] = $file;
        }

        return $files;
    }

    /** Whether a ground notice's frozen files (possibly none) would pass the sender's own checks now; nothing is sent or written. */
    public function groundFilesReady(object $notification): bool
    {
        $spools = [];
        try {
            return is_array($this->groundFiles($notification, $spools));
        } finally {
            foreach ($spools as $spool) {
                if (is_resource($spool)) {
                    fclose($spool);
                }
            }
        }
    }

    /**
     * One frozen ground file row may be sent now: still active and genuinely available by ticketFileReady's availability rule.
     * Removed, pending and quarantined files never qualify. Needs created_at and the database checked_at on the row.
     */
    public static function groundFileReady(object $row): bool
    {
        return $row->scan_status === 'available' && $row->removed_at === null && self::ticketFileReady($row);
    }

    /**
     * One frozen reservation file row may be sent now, shared by the sender and TicketFinancePreparation. It was scanned and
     * made available after its scan and its own upload, not later than now. An active file must still be available; a
     * logically removed one keeps serving only a notice written before its removal, and only if the removal followed that
     * availability (D-194), and only with removal_proven (ticketRemovalProof): its own correction revision saw it available.
     * A pending or quarantined file, removed or not, never qualifies. Needs created_at, notice_created_at, removal_proven
     * and the database checked_at on the row.
     */
    public static function ticketFileReady(object $row): bool
    {
        $available = $row->scanned_at !== null && $row->available_at !== null && $row->available_at >= $row->scanned_at
            && $row->available_at >= $row->created_at && $row->available_at <= $row->checked_at;

        return $available && match ($row->scan_status) {
            'available' => $row->removed_at === null,
            'removed' => (bool) ($row->removal_proven ?? false) && $row->removed_at !== null && $row->available_at <= $row->removed_at
                && $row->removed_at <= $row->checked_at && $row->notice_created_at < $row->removed_at,
            default => false,
        };
    }

    /**
     * Select expression `removal_proven` for a row joined as `a` (reservation_attachments): the removing correction of the
     * same ticket, by the same correcting actor at the same instant, froze this file as available in its before snapshot. Timestamps
     * alone never requalify a file that was pending or quarantined when removed; revisions without the scan status prove
     * nothing, so such a removed file stays held.
     */
    public static function ticketRemovalProof(): Expression
    {
        return DB::raw("(a.removed_at IS NOT NULL AND EXISTS (SELECT 1 FROM reservation_revisions AS rp WHERE rp.air_ticket_id = a.air_ticket_id
            AND rp.created_at = a.removed_at AND rp.actor_user_id = a.removed_by_user_id
            AND JSON_CONTAINS(rp.before_snapshot, JSON_OBJECT('id', a.id, 'scan_status', 'available'), '$.files')
            AND NOT JSON_CONTAINS(rp.after_snapshot, JSON_OBJECT('id', a.id), '$.files'))) AS removal_proven");
    }

    /**
     * Bounded private spool copy of one checked row: present on the private root, not a link, then size, SHA-256 and MIME.
     * RES-B2-30: a reservation row stored on B2 is read through ReservationAttachmentStore into the same spool and checks; a row
     * whose bytes the monthly cleanup removed is missing. Visa rows have neither column and stay local.
     *
     * @param  list<resource>  $spools
     * @return array{0: resource, 1: string, 2: string}|string
     */
    private function spool(?string $root, object $row, array &$spools): array|string
    {
        $remote = ($row->storage_backend ?? ReservationAttachmentStore::LOCAL) !== ReservationAttachmentStore::LOCAL;
        $path = $root === null || $remote ? null : $root.DIRECTORY_SEPARATOR.$row->storage_key;
        if (($row->purged_at ?? null) !== null || (! $remote && ($path === null || is_link($path) || ! is_file($path) || ! $this->same(realpath($path), $path)))) {
            return 'attachment_missing';
        }
        $spool = tmpfile();
        if ($spool === false) {
            return 'attachment_unreadable';
        }
        $spools[] = $spool;
        $uri = stream_get_meta_data($spool)['uri'];
        if ($this->exposed($uri)) {
            return 'attachment_unreadable';
        }
        if ($remote) {
            try {
                $source = $this->reservationFiles->stream($row);
            } catch (Throwable) {
                return 'attachment_unreadable';
            }
            if ($source === null) {
                return 'attachment_missing';
            }
        } else {
            $source = @fopen($path, 'rb');
        }
        if (! $this->copy($source, $spool, (int) $row->size_bytes, $row->sha256_snapshot) || (new finfo(FILEINFO_MIME_TYPE))->file($uri) !== $row->mime_type) {
            return 'attachment_mismatch';
        }
        rewind($spool);

        return [$spool, $row->filename_snapshot, $row->mime_type];
    }

    /** A private local attachment root: never served, not a link and outside both public web roots. */
    private function root(string $name): ?string
    {
        $disk = config('filesystems.disks.'.$name);
        $configured = $disk['root'] ?? null;
        if (! is_array($disk) || ($disk['driver'] ?? null) !== 'local' || ($disk['visibility'] ?? null) !== 'private' || ($disk['serve'] ?? null) !== false
            || ! is_string($configured) || is_link(rtrim($configured, '/\\'))) {
            return null;
        }
        $root = realpath($configured);

        return $root === false || ! is_dir($root) || $this->exposed($root) ? null : $root;
    }

    /** Whether a resolved path is the public web root, the public storage disk (linked into it) or inside either. */
    private function exposed(string $path): bool
    {
        $path = realpath($path);
        if ($path === false) {
            return true;
        }
        foreach ([public_path(), storage_path('app/public')] as $public) {
            $resolved = realpath($public);
            if ($resolved !== false && ($this->same($path, $resolved) || str_starts_with($this->fold($path), $this->fold($resolved.DIRECTORY_SEPARATOR)))) {
                return true;
            }
        }

        return false;
    }

    private function same(string|false $resolved, string $path): bool
    {
        return $resolved !== false && $this->fold($resolved) === $this->fold($path);
    }

    /** Windows paths compare without case and with one separator; other systems compare exactly. */
    private function fold(string $path): string
    {
        return PHP_OS_FAMILY === 'Windows' ? strtolower(str_replace('/', '\\', $path)) : $path;
    }

    /**
     * @param  resource|false  $source  closed here
     * @param  resource  $spool
     */
    private function copy($source, $spool, int $size, string $sha256): bool
    {
        if ($source === false) {
            return false;
        }
        try {
            $hash = hash_init('sha256');
            $copied = 0;
            while (! feof($source) && $copied <= $size) {
                $chunk = @fread($source, 65536);
                if ($chunk === false) {
                    return false;
                }
                $copied += strlen($chunk);
                hash_update($hash, $chunk);
                if (@fwrite($spool, $chunk) !== strlen($chunk)) {
                    return false;
                }
            }
            fflush($spool);

            return $copied === $size && hash_equals($sha256, hash_final($hash));
        } finally {
            fclose($source);
        }
    }

    /**
     * Subject, HTML and plain text from the frozen payload only. A missing stored name falls back to the other stored
     * language, then to the stored ID, never to a current name; a payload without a locale is Arabic. Later attempts are
     * labelled as a resend of the same event.
     *
     * @return array{locale: string, subject: string, html: string, text: string, sections?: array}
     */
    public function render(array $payload, int $attempt): array
    {
        if (($payload['module'] ?? null) === 'air_ticket') {
            return $this->renderTicket($payload, $attempt);
        }
        if (($payload['module'] ?? null) === 'ground_transport') {
            return $this->renderGround($payload, $attempt);
        }
        // A request notice is the new record alone; an approved change and an administrative correction also carry before/after.
        $request = ($payload['event_type'] ?? null) === 'request';
        $correction = ($payload['event_type'] ?? null) === 'administrative_correction';
        if (! ($request || $correction || ($payload['event_type'] ?? null) === 'approved_change') || ! is_array($payload['record'] ?? null)
            || ! ($request ? ! array_key_exists('changes', $payload) : is_array($payload['changes'] ?? null))
            || ($correction && ! $this->correctionFrozen($payload))) {
            throw new RuntimeException('finance_payload_unsupported');
        }
        $locale = in_array($payload['locale'] ?? null, ['ar', 'en'], true) ? $payload['locale'] : 'ar';
        $other = $locale === 'ar' ? 'en' : 'ar';
        $copy = fn (string $key, array $replace = []): string => trans('finance_mail.'.$key, $replace, $locale);
        $record = $payload['record'];
        $rows = [];
        foreach (self::FIELDS as $field) {
            $value = $this->value($field, $record, $locale);
            if ($value !== null) {
                $rows[] = [$copy('fields.'.$field), $value];
            }
        }
        $changes = [];
        foreach ($request ? [] : $payload['changes'] as $field => $change) {
            $changes[] = [Lang::has('finance_mail.fields.'.$field, $locale, false) ? $copy('fields.'.$field) : (string) $field,
                $this->plain($field, $change['before'] ?? null, $locale), $this->plain($field, $change['after'] ?? null, $locale)];
        }
        $display = $payload['display'] ?? [];
        $name = fn (string $role, string $idKey): string => match (true) {
            is_string($display[$role][$locale] ?? null) && $display[$role][$locale] !== '' => $display[$role][$locale],
            is_string($display[$role][$other] ?? null) && $display[$role][$other] !== '' => $display[$role][$other],
            default => $copy('unavailable', ['id' => (string) ($payload[$idKey] ?? '—')]),
        };
        $approval = [
            [$copy('approval.department'), $name('department', 'department_id')], [$copy('approval.creator'), $name('creator', 'creator_user_id')],
            [$copy($correction ? 'correction.by' : 'approval.approver'), $name('approver', 'approved_by_user_id')],
            [$copy($correction ? 'correction.at' : 'approval.approved_at'), (string) $payload['approved_at'].' UTC'],
            ...($request ? [[$copy('approval.versions'), $copy('request.version', ['version' => (string) $payload['record_version']])]] : [
                [$copy('approval.versions'), $copy('versions', ['before' => (string) $payload['previous_version'], 'after' => (string) $payload['record_version']])],
            ]),
            // A correction has no proposal or employee note; it shows its own frozen role, reason and previous notice instead.
            ...($correction ? [
                [$copy('correction.role'), $copy('correction.roles.'.$payload['correction']['actor_role'])],
                [$copy('correction.reason'), $payload['correction']['reason']],
                [$copy('correction.previous'), $copy('correction.previous_value', ['id' => (string) $payload['correction']['previous_notification_id']])
                    .($payload['correction']['superseded_notification_id'] === null ? '' : "\n".$copy('correction.superseded'))],
            ] : ($request ? [] : [
                [$copy('approval.proposal'), (string) $payload['source_proposal_id']],
                [$copy('approval.note'), is_string($payload['employee_note'] ?? null) && $payload['employee_note'] !== '' ? $payload['employee_note'] : '—'],
            ])),
        ];
        $event = $request ? 'request.' : ($correction ? 'correction.' : '');
        $subject = ($attempt > 1 ? $copy('resend_prefix').' ' : '').$copy('modules.visa.tag').' '.$copy($event.'subject', ['id' => (string) $payload['public_id']]);
        // D-254: files released for testing without a scan are named as such in both parts of the message.
        $unscanned = is_array($payload['unscanned_files'] ?? null) && $payload['unscanned_files'] !== []
            ? $copy('unscanned', ['files' => implode(', ', array_map('strval', $payload['unscanned_files']))]) : null;
        $view = ['emailLocale' => $locale, 'logoCid' => self::LOGO_CID, 'title' => $copy($event.'title', ['id' => (string) $payload['public_id']]),
            'intro' => $copy($event.'intro'), 'resent' => $attempt > 1, 'rows' => $rows, 'changes' => $request ? null : $changes, 'approval' => $approval,
            'unscanned' => $unscanned, 'workspace' => $copy('modules.visa.workspace'), ...($correction ? ['contextTitle' => 'correction.context_title'] : [])];
        $text = [$subject, $copy('modules.visa.workspace'), '', ...($unscanned === null ? [] : [$unscanned, ''])];
        foreach ([$approval, $rows] as $section) {
            foreach ($section as [$label, $value]) {
                $text[] = $label.': '.$value;
            }
            $text[] = '';
        }
        foreach ($changes as [$label, $before, $after]) {
            $text[] = $label.' — '.$copy('before').': '.$before.' / '.$copy('after').': '.$after;
        }

        return ['locale' => $locale, 'subject' => $subject, 'html' => view('mail.finance', $view)->render(),
            'text' => implode("\n", [...$text, '', $copy('automatic')]), 'sections' => $this->sections($view, $copy)];
    }

    /**
     * FIN-WORKSPACE: the same labelled sections as the message, for the read-only Finance inbox screen. Built from the
     * view data above, so the screen never shows a value or label that the mail itself would not.
     */
    private function sections(array $view, Closure $copy): array
    {
        return ['title' => $view['title'], 'context_title' => $copy($view['contextTitle'] ?? 'approval_title'), 'context' => $view['approval'],
            'record_title' => $copy($view['recordTitle'] ?? 'record_title'), 'rows' => $view['rows'], 'changes' => $view['changes'], 'unscanned' => $view['unscanned']];
    }

    /**
     * Whether an administrative_correction payload carries exactly the frozen correction context FinanceNotifications writes:
     * a non-empty reason, a known role, the producing command, the previous notice it links (and supersedes, when it does), a
     * version right after the previous one, and no proposal or employee note, which a correction never has.
     */
    private function correctionFrozen(array $payload): bool
    {
        $correction = $payload['correction'] ?? null;
        $positive = fn (mixed $value): bool => is_int($value) && $value > 0;

        return is_array($correction) && $payload['changes'] !== []
            && ! array_key_exists('source_proposal_id', $payload) && ! array_key_exists('employee_note', $payload)
            && $positive($payload['record_version'] ?? null) && ($payload['previous_version'] ?? null) === $payload['record_version'] - 1
            && is_string($correction['reason'] ?? null) && trim($correction['reason']) !== ''
            && in_array($correction['actor_role'] ?? null, ['department_head', 'owner'], true)
            && $positive($correction['command_id'] ?? null) && $positive($correction['previous_notification_id'] ?? null)
            && array_key_exists('superseded_notification_id', $correction)
            && in_array($correction['superseded_notification_id'], [null, $correction['previous_notification_id']], true);
    }

    /**
     * The air ticket creation notice (D-091) from its frozen payload only: creation context instead of an approval (there is
     * none), the full saved values with the ordinary or refund result, per-category lines when stored, and the frozen files.
     *
     * @return array{locale: string, subject: string, html: string, text: string, sections: array}
     */
    private function renderTicket(array $payload, int $attempt): array
    {
        // A creation notice is the saved ticket alone; a correction (approved_change) also carries before/after and its reason.
        $correction = ($payload['event_type'] ?? null) === 'approved_change';
        if (! ($correction || ($payload['event_type'] ?? null) === 'request') || ! is_array($payload['record'] ?? null)
            || ($correction ? ! is_array($payload['changes'] ?? null) || ! is_string($payload['reason'] ?? null) : array_key_exists('changes', $payload))) {
            throw new RuntimeException('finance_payload_unsupported');
        }
        $locale = in_array($payload['locale'] ?? null, ['ar', 'en'], true) ? $payload['locale'] : 'ar';
        $other = $locale === 'ar' ? 'en' : 'ar';
        $copy = fn (string $key, array $replace = []): string => trans('finance_mail.'.$key, $replace, $locale);
        $record = $payload['record'];
        $code = fn (string $group, ?string $value): ?string => $value === null ? null
            : (Lang::has('finance_mail.ticket.'.$group.'.'.$value, $locale, false) ? $copy('ticket.'.$group.'.'.$value) : $value);
        $money = fn (?string $amount): ?string => $amount === null ? null : $amount.' '.($record['currency_code'] ?? '');
        $refund = in_array($record['operation_type'] ?? null, ['full_refund', 'partial_refund'], true);
        $supplier = $record['supplier_name_'.$locale.'_snapshot'] ?? $record['supplier_name_'.$other.'_snapshot'] ?? $record['supplier_name_snapshot'] ?? null;
        $values = [
            'operation_type' => $code('operations', $record['operation_type'] ?? null), 'passenger_name' => $record['passenger_name'] ?? null,
            'pnr' => $record['pnr'] ?? null, 'booking_reference' => $record['booking_reference'] ?? null,
            'customer_type' => $code('customer_types', $record['customer_type'] ?? null),
            'customer_name' => $record['customer_name'] ?? null, 'agent_rep_name' => $record['agent_rep_name'] ?? null, 'supplier' => $supplier,
            'payment_status' => $code('payment_statuses', $record['payment_status'] ?? null), 'cash_location' => $code('cash_locations', $record['cash_location'] ?? null),
            'cash_method' => $this->value('cash_method', $record, $locale), 'cash_channel' => $this->value('cash_channel', $record, $locale),
            'flight_at' => isset($record['flight_at_local']) ? $record['flight_at_local'].' '.$copy('ticket.damascus') : null,
            'currency_code' => $record['currency_code'] ?? null, 'adult_count' => (string) ($record['adult_count'] ?? 0),
            'child_count' => (string) ($record['child_count'] ?? 0), 'infant_count' => (string) ($record['infant_count'] ?? 0),
            'fare_mode' => $code('fare_modes', $record['fare_mode'] ?? null),
            ...($refund ? ['refund_from_supplier' => $money($record['refund_from_supplier'] ?? null), 'refund_to_customer' => $money($record['refund_to_customer'] ?? null)]
                : ['sale_amount' => $money($record['sale_amount'] ?? null), 'cost_amount' => $money($record['cost_amount'] ?? null)]),
            ($refund ? 'refund_result' : 'profit_amount') => $money($record['result_amount'] ?? null),
            'notes' => $record['notes'] ?? null,
        ];
        $rows = [];
        foreach ($values as $field => $value) {
            if ($value !== null && $value !== '') {
                $rows[] = [$copy('ticket.fields.'.$field), $value];
            }
        }
        foreach (is_array($record['fare_lines'] ?? null) ? $record['fare_lines'] : [] as $line) {
            $rows[] = [$copy('ticket.line', ['category' => (string) $code('categories', $line['passenger_category'] ?? null)]),
                $copy('ticket.line_value', ['count' => (string) ($line['passenger_count_snapshot'] ?? ''), 'sale' => (string) $money($line['unit_sale_amount'] ?? null),
                    'cost' => (string) $money($line['unit_cost_amount'] ?? null), 'line_sale' => (string) $money($line['line_sale_amount'] ?? null),
                    'line_cost' => (string) $money($line['line_cost_amount'] ?? null)])];
        }
        $display = $payload['display'] ?? [];
        $name = fn (string $role, string $idKey): string => match (true) {
            is_string($display[$role][$locale] ?? null) && $display[$role][$locale] !== '' => $display[$role][$locale],
            is_string($display[$role][$other] ?? null) && $display[$role][$other] !== '' => $display[$role][$other],
            default => $copy('unavailable', ['id' => (string) ($payload[$idKey] ?? '—')]),
        };
        $files = is_array($payload['files'] ?? null) ? array_map(fn (mixed $file): string => (string) ($file['name'] ?? ''), $payload['files']) : [];
        $context = [
            [$copy('approval.department'), $name('department', 'department_id')], [$copy('ticket.creator'), $name('creator', 'creator_user_id')],
            ...($correction ? [
                [$copy('ticket.correction.by'), $name('approver', 'corrected_by_user_id')], [$copy('ticket.correction.at'), (string) ($payload['corrected_at'] ?? '').' UTC'],
                [$copy('approval.versions'), $copy('versions', ['before' => (string) ($payload['previous_version'] ?? ''), 'after' => (string) ($payload['record_version'] ?? '')])],
                [$copy('ticket.correction.reason'), $payload['reason']],
            ] : [[$copy('ticket.created_at'), (string) ($payload['created_at'] ?? '').' UTC']]),
            [$copy('ticket.files'), $files === [] ? '—' : implode(', ', $files)],
        ];
        // Before/after are shown as frozen; each amount names its own side's frozen currency (older notices: the record's).
        $at = fn (mixed $amount, string $currency): string => (string) $amount.($currency === '' ? '' : ' '.$currency);
        $show = fn (string $field, mixed $value, string $currency): string => match (true) {
            $value === null || $value === '' || $value === [] => '—',
            $field === 'fare_lines' && is_array($value) => implode("\n", array_map(fn (mixed $line): string => (string) $code('categories', $line['passenger_category'] ?? null).': '
                .$copy('ticket.line_value', ['count' => (string) ($line['passenger_count_snapshot'] ?? ''), 'sale' => $at($line['unit_sale_amount'] ?? '', $currency),
                    'cost' => $at($line['unit_cost_amount'] ?? '', $currency), 'line_sale' => $at($line['line_sale_amount'] ?? '', $currency),
                    'line_cost' => $at($line['line_cost_amount'] ?? '', $currency)]), $value)),
            $field === 'attachments' && is_array($value) => implode(', ', array_map(fn (mixed $name): string => is_scalar($name) ? (string) $name : '', $value)),
            in_array($field, self::TICKET_AMOUNTS, true) && is_scalar($value) => $at($value, $currency),
            in_array($field, ['cash_method', 'cash_channel'], true) && is_string($value) => $this->plain($field, $value, $locale),
            isset(self::TICKET_CODES[$field]) && is_string($value) => (string) $code(self::TICKET_CODES[$field], $value),
            default => is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE),
        };
        $currencies = [is_string($payload['currency_before'] ?? null) ? $payload['currency_before'] : (string) ($record['currency_code'] ?? ''),
            is_string($payload['currency_after'] ?? null) ? $payload['currency_after'] : (string) ($record['currency_code'] ?? '')];
        $changes = [];
        foreach ($correction ? $payload['changes'] : [] as $field => $change) {
            $label = self::TICKET_CHANGE_LABELS[$field] ?? (string) $field;
            $changes[] = [Lang::has('finance_mail.ticket.fields.'.$label, $locale, false) ? $copy('ticket.fields.'.$label) : (string) $field,
                $show((string) $field, $change['before'] ?? null, $currencies[0]), $show((string) $field, $change['after'] ?? null, $currencies[1])];
        }
        $event = $correction ? 'ticket.correction.' : 'ticket.';
        $subject = ($attempt > 1 ? $copy('resend_prefix').' ' : '').$copy('modules.reservations.tag').' '.$copy($event.'subject', ['id' => (string) $payload['public_id']]);
        // D-262: unscanned test files are named in both parts; send() sets the list only after proving the bytes.
        $unscanned = is_array($payload['unscanned_files'] ?? null) && $payload['unscanned_files'] !== []
            ? $copy('unscanned', ['files' => implode(', ', array_map('strval', $payload['unscanned_files']))]) : null;
        $view = ['emailLocale' => $locale, 'logoCid' => self::LOGO_CID, 'title' => $copy($event.'title', ['id' => (string) $payload['public_id']]),
            'intro' => $copy($event.'intro'), 'resent' => $attempt > 1, 'rows' => $rows, 'changes' => $correction ? $changes : null, 'approval' => $context, 'unscanned' => $unscanned,
            'contextTitle' => $event.'context_title', 'recordTitle' => $event.'record_title', 'attachmentsNote' => 'ticket.attachments',
            'workspace' => $copy('modules.reservations.workspace')];
        $text = [$subject, $copy('modules.reservations.workspace'), '', ...($unscanned === null ? [] : [$unscanned, ''])];
        foreach ([$context, $rows] as $section) {
            foreach ($section as [$label, $value]) {
                $text[] = $label.': '.$value;
            }
            $text[] = '';
        }
        foreach ($changes as [$label, $before, $after]) {
            $text[] = $label.' — '.$copy('before').': '.$before.' / '.$copy('after').': '.$after;
        }
        if ($changes !== []) {
            $text[] = '';
        }

        return ['locale' => $locale, 'subject' => $subject, 'html' => view('mail.finance', $view)->render(),
            'text' => implode("\n", [...$text, $copy('automatic')]), 'sections' => $this->sections($view, $copy)];
    }

    /**
     * The ground transport creation notice from its frozen payload only: creation context (no approval exists), the full saved
     * order with the derived profit in its own currency, the Damascus trip time, the reminder and the frozen file names, if any.
     *
     * @return array{locale: string, subject: string, html: string, text: string}
     */
    private function renderGround(array $payload, int $attempt): array
    {
        if (($payload['event_type'] ?? null) !== 'request' || ! is_array($payload['record'] ?? null) || array_key_exists('changes', $payload)) {
            throw new RuntimeException('finance_payload_unsupported');
        }
        $locale = in_array($payload['locale'] ?? null, ['ar', 'en'], true) ? $payload['locale'] : 'ar';
        $other = $locale === 'ar' ? 'en' : 'ar';
        $copy = fn (string $key, array $replace = []): string => trans('finance_mail.'.$key, $replace, $locale);
        $record = $payload['record'];
        $code = fn (string $group, ?string $value): ?string => $value === null ? null
            : (Lang::has('finance_mail.ticket.'.$group.'.'.$value, $locale, false) ? $copy('ticket.'.$group.'.'.$value) : $value);
        $money = fn (?string $amount): ?string => $amount === null ? null : $amount.' '.($record['currency_code'] ?? '');
        $values = [
            'passenger_name' => $record['passenger_name'] ?? null, 'customer_type' => $code('customer_types', $record['customer_type'] ?? null),
            'customer_name' => $record['customer_name'] ?? null, 'agent_rep_name' => $record['agent_rep_name'] ?? null,
            'supplier' => $record['supplier_name_'.$locale.'_snapshot'] ?? $record['supplier_name_'.$other.'_snapshot'] ?? $record['supplier_name_snapshot'] ?? null,
            'payment_status' => $code('payment_statuses', $record['payment_status'] ?? null), 'cash_location' => $code('cash_locations', $record['cash_location'] ?? null),
            'cash_method' => $this->value('cash_method', $record, $locale), 'cash_channel' => $this->value('cash_channel', $record, $locale),
            'origin_location' => $record['origin_location'] ?? null, 'destination_location' => $record['destination_location'] ?? null,
            'trip_at' => isset($record['trip_at_local']) ? $record['trip_at_local'].' '.$copy('ticket.damascus') : null,
            'reminder_offset_hours' => isset($record['reminder_offset_hours']) ? $copy('ground.reminder', ['hours' => (string) $record['reminder_offset_hours']]) : null,
            'currency_code' => $record['currency_code'] ?? null, 'sale_amount' => $money($record['sale_amount'] ?? null),
            'cost_amount' => $money($record['cost_amount'] ?? null), 'profit_amount' => $money($record['profit_amount'] ?? null), 'notes' => $record['notes'] ?? null,
        ];
        $rows = [];
        foreach ($values as $field => $value) {
            if ($value !== null && $value !== '') {
                $rows[] = [$copy('ground.fields.'.$field), $value];
            }
        }
        $display = $payload['display'] ?? [];
        $name = fn (string $role, string $idKey): string => match (true) {
            is_string($display[$role][$locale] ?? null) && $display[$role][$locale] !== '' => $display[$role][$locale],
            is_string($display[$role][$other] ?? null) && $display[$role][$other] !== '' => $display[$role][$other],
            default => $copy('unavailable', ['id' => (string) ($payload[$idKey] ?? '—')]),
        };
        $files = is_array($payload['files'] ?? null) ? array_map(fn (mixed $file): string => (string) ($file['name'] ?? ''), $payload['files']) : [];
        $context = [
            [$copy('approval.department'), $name('department', 'department_id')], [$copy('ticket.creator'), $name('creator', 'creator_user_id')],
            [$copy('ticket.created_at'), (string) ($payload['created_at'] ?? '').' UTC'],
            [$copy('ticket.files'), $files === [] ? '—' : implode(', ', $files)],
        ];
        $subject = ($attempt > 1 ? $copy('resend_prefix').' ' : '').$copy('modules.reservations.tag').' '.$copy('ground.subject', ['id' => (string) $payload['public_id']]);
        $view = ['emailLocale' => $locale, 'logoCid' => self::LOGO_CID, 'title' => $copy('ground.title', ['id' => (string) $payload['public_id']]),
            'intro' => $copy('ground.intro'), 'resent' => $attempt > 1, 'rows' => $rows, 'changes' => null, 'approval' => $context, 'unscanned' => null,
            'contextTitle' => 'ground.context_title', 'recordTitle' => 'ground.record_title', 'attachmentsNote' => $files === [] ? 'ground.no_files' : 'ground.attachments',
            'workspace' => $copy('modules.reservations.workspace')];
        $text = [$subject, $copy('modules.reservations.workspace'), ''];
        foreach ([$context, $rows] as $section) {
            foreach ($section as [$label, $value]) {
                $text[] = $label.': '.$value;
            }
            $text[] = '';
        }

        return ['locale' => $locale, 'subject' => $subject, 'html' => view('mail.finance', $view)->render(),
            'text' => implode("\n", [...$text, $copy('automatic')])];
    }

    private function value(string $field, array $record, string $locale): ?string
    {
        $other = $locale === 'ar' ? 'en' : 'ar';

        return match ($field) {
            'country', 'visa_type', 'service', 'supplier' => $record[$field.'_name_'.$locale.'_snapshot'] ?? $record[$field.'_name_'.$other.'_snapshot'] ?? null,
            'sale_amount', 'cost_amount', 'profit_amount', 'refund_to_customer', 'refund_from_supplier' => isset($record[$field]) ? $record[$field].' '.($record['currency_code'] ?? '') : null,
            // S15-VISA-FIN: a refundable rejection recorded before its refund pair existed says so; older payloads have no key.
            'refund_result_amount' => isset($record[$field]) ? $record[$field].' '.($record['currency_code'] ?? '')
                : (array_key_exists($field, $record) && ($record['status'] ?? null) === 'rejected' ? trans('visa_request_ui.refund_unknown', [], $locale) : null),
            // A cash request stored before cash location existed says so instead of showing nothing.
            'cash_location' => ($record['cash_location'] ?? null) === null
                ? (($record['payment_status'] ?? null) === 'cash_customer' ? trans('visa_request_ui.cash_location_unknown', [], $locale) : null)
                : $this->plain($field, $record['cash_location'], $locale),
            // S14-B: a payload frozen before the cash detail existed has no key and renders as it always did.
            'cash_method' => ! array_key_exists('cash_method', $record) ? null : ($record['cash_method'] === null
                ? (in_array($record['payment_status'] ?? null, ['cash_customer', 'cash_payment'], true) ? trans('visa_request_ui.cash_detail_unknown', [], $locale) : null)
                : (Lang::has('visa_request_ui.cash_methods.'.($record['cash_location'] ?? '').'.'.$record['cash_method'], $locale, false)
                    ? trans('visa_request_ui.cash_methods.'.$record['cash_location'].'.'.$record['cash_method'], [], $locale)
                    : $this->plain($field, $record['cash_method'], $locale))),
            default => array_key_exists($field, $record) && $record[$field] !== null ? $this->plain($field, $record[$field], $locale) : null,
        };
    }

    private function plain(string|int $field, mixed $value, string $locale): string
    {
        $key = isset(self::CODES[$field]) && is_string($value) ? self::CODES[$field].'.'.$value : null;

        return match (true) {
            $key !== null && Lang::has($key, $locale, false) => trans($key, [], $locale),
            $value === null || $value === '' => '—',
            in_array($field, self::FLAGS, true) || is_bool($value) => trans('finance_mail.'.(in_array($value, [true, 1, '1'], true) ? 'yes' : 'no'), [], $locale),
            is_array($value) => implode(', ', array_map(fn (mixed $item): string => is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE), $value)),
            default => (string) $value,
        };
    }
}

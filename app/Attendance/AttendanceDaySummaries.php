<?php

namespace App\Attendance;

use App\Identity\IdentityEmailTransport;
use App\ReportRecipients\ReportCopies;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * HR-WORKSPACE "send today's summary" (D-284). One click by the HR role freezes the company's attendance as known at that
 * instant (AttendanceToday, one capture) into a summary row, in the same transaction that checks the form's key, so a
 * double submit or an HTTP retry of the same form returns the same row and never a second snapshot or mail. A new page
 * load carries a new key, so a deliberate new snapshot is always possible. After the commit the summary is mailed once to
 * the Owner (AttendanceDaySummaryMail) under a pending -> sending claim; the outcome is stored on the row, and a claim
 * abandoned mid-send is read as unknown after the identity lease, never sent again blindly. The Owner's additional recipients
 * then get private copies (ReportCopies) while the Owner has a verified address. Only a failed additional copy may be retried
 * deliberately from the same snapshot. The file itself is rendered
 * from the stored payload, whose SHA-256 is checked before every use.
 *
 * Access: the HR role sends and downloads only its own summaries; the Owner lists and downloads every summary and never
 * changes one. No other role reaches anything.
 */
final class AttendanceDaySummaries
{
    public const PER_PAGE = 25;

    public const RECENT = 5;

    private const COLUMNS = ['s.id', 's.work_date', 's.captured_at', 's.on_duty_count', 's.people_count', 's.delivery_state', 's.attempted_at',
        's.completed_at', 's.delivery_error', 's.created_at'];

    public function __construct(
        private readonly AttendanceToday $today,
        private readonly AttendanceAccess $access,
        private readonly AttendanceDaySummaryMail $mail,
        private readonly AttendanceDaySummaryRenderer $renderer,
        private readonly ReportCopies $copies,
    ) {}

    /**
     * Freezes and sends one summary, or returns the one this form already created without sending again.
     *
     * @return array{id: int, replayed: bool, state: string, error: ?string, copies: ?array}
     */
    public function send(Session $session, mixed $key): array
    {
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['summary' => __('hr_workspace.summary.resubmit')]);
        }
        try {
            $created = $this->today->forHr($session, fn (array $snapshot, object $viewer): array => $this->freeze($snapshot, $viewer, $key));
        } catch (UniqueConstraintViolationException) {
            // A concurrent request of the same form committed first; that row is the answer.
            $created = $this->access->asHrViewer($session, fn (object $viewer): array => ['id' => $this->prior($viewer->id, $key)
                ?? throw new RuntimeException('The day summary key collided without a row.'), 'replayed' => true]);
        }
        if (! $created['replayed']) {
            $this->deliver($created['id']);
        }

        return $this->outcome($created['id'], $created['replayed']);
    }

    /**
     * A new attempt for the HR requester's own summary: only what certainly was not sent to an additional
     * recipient; delivered, in-flight and uncertain mails are never sent again.
     *
     * @return array{id: int, replayed: bool, state: string, error: ?string, copies: ?array}
     */
    public function retry(Session $session, int $id): array
    {
        $this->access->asHrViewer($session, function (object $viewer) use ($id): void {
            $row = $this->database()->table('attendance_day_summaries as s')->where('s.id', $id)->where('s.requested_by_user_id', $viewer->id)
                ->select(['s.id', 's.delivery_state'])->selectRaw(self::leaseExpired())->first();
            if ($row === null) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            if (! $this->rows([$row])[0]->retryable) {
                throw ValidationException::withMessages(['summary' => __('hr_workspace.summary.not_retryable')]);
            }
            $this->copies->auditRetry(ReportCopies::DAY_SUMMARY, $id, $viewer->id);
        });
        $this->deliverCopies($id);

        return $this->outcome($id, false);
    }

    /** The current HR account's latest summaries, newest first. */
    public function recent(Session $session): array
    {
        return $this->access->asHrViewer($session, fn (object $viewer): array => $this->rows($this->summaries()->where('s.requested_by_user_id', $viewer->id)
            ->limit(self::RECENT)->get()));
    }

    /** The Owner's archive of every summary, newest first, with who asked for it. */
    public function forOwner(Session $session, int $page): LengthAwarePaginator
    {
        return $this->access->asOwner($session, function () use ($page): LengthAwarePaginator {
            $items = $this->summaries()->join('users as r', 'r.id', '=', 's.requested_by_user_id')->addSelect(['r.display_name_ar as requester_ar', 'r.display_name_en as requester_en'])
                ->paginate(self::PER_PAGE, ['*'], 'page', $page);
            $items->setCollection(collect($this->rows($items->getCollection())));

            return $items;
        });
    }

    /**
     * The HR requester's own summary as a new XLSX in $locale; another person's summary is unknown, alike.
     *
     * @return array{path: string, name: string}
     */
    public function download(Session $session, int $id, string $locale): array
    {
        $payload = $this->access->asHrViewer($session, fn (object $viewer): ?array => $this->payload($id, $viewer->id));

        return $this->file($payload, $locale);
    }

    /** @return array{path: string, name: string} */
    public function ownerDownload(Session $session, int $id, string $locale): array
    {
        return $this->file($this->access->asOwner($session, fn (): ?array => $this->payload($id, null)), $locale);
    }

    private function freeze(array $snapshot, object $viewer, string $key): array
    {
        $prior = $this->prior($viewer->id, $key);
        if ($prior !== null) {
            return ['id' => $prior, 'replayed' => true];
        }
        $database = $this->database();
        $user = $database->table('users')->where('id', $viewer->id)->first(['account_code', 'display_name_ar', 'display_name_en']);
        $snapshot['requested_by'] = ['account_code' => (string) $user->account_code, 'name_ar' => (string) $user->display_name_ar, 'name_en' => (string) $user->display_name_en];
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $id = (int) $database->table('attendance_day_summaries')->insertGetId([
            'requested_by_user_id' => $viewer->id, 'idempotency_key' => $key, 'work_date' => $snapshot['work_date'], 'captured_at' => $snapshot['captured_at'],
            'on_duty_count' => $snapshot['counts']['on_duty'], 'people_count' => $snapshot['counts']['people_today'], 'payload_json' => $json,
            'payload_sha256' => hash('sha256', $json), 'delivery_state' => 'pending', 'created_at' => $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now,
        ]);
        $this->copies->freeze(ReportCopies::DAY_SUMMARY, $id);

        return ['id' => $id, 'replayed' => false];
    }

    /** The Owner's mail, then the additional recipients' copies; without a verified Owner address nobody receives the summary. */
    private function deliver(int $id): void
    {
        $this->deliverToOwner($id);
        $this->deliverCopies($id);
    }

    private function deliverCopies(int $id): void
    {
        $row = $this->database()->table('attendance_day_summaries')->where('id', $id)->first(['payload_json', 'payload_sha256']);
        if (! $this->mail->hasVerifiedOwner()) {
            return;
        }
        $this->copies->deliver(ReportCopies::DAY_SUMMARY, $id, fn (string $address, callable $claimed): array => $this->mail->send($this->decode($row), $claimed, $address));
    }

    /** @return array{id: int, replayed: bool, state: string, error: ?string, copies: ?array} */
    private function outcome(int $id, bool $replayed): array
    {
        $row = $this->database()->table('attendance_day_summaries as s')->where('s.id', $id)
            ->select(['s.delivery_state', 's.delivery_error'])->selectRaw(self::leaseExpired())->first();

        return ['id' => $id, 'replayed' => $replayed, 'state' => $this->state($row), 'error' => $row->delivery_error,
            'copies' => $this->copies->counts(ReportCopies::DAY_SUMMARY, [$id])[$id] ?? null];
    }

    /** One mail attempt under the failed or pending -> sending claim; only this request can finish it. */
    private function deliverToOwner(int $id): void
    {
        $database = $this->database();
        if ($database->table('attendance_day_summaries')->where('id', $id)->whereIn('delivery_state', ['pending', 'failed'])
            ->update(['delivery_state' => 'sending', 'attempted_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => null, 'delivery_error' => null]) !== 1) {
            return;
        }
        $row = $database->table('attendance_day_summaries')->where('id', $id)->first(['payload_json', 'payload_sha256', 'attempted_at']);
        $claimed = fn (): bool => $database->table('attendance_day_summaries')->where('id', $id)->where('delivery_state', 'sending')
            ->where('attempted_at', $row->attempted_at)->exists();
        try {
            [$state, $error, $recipient] = $this->mail->send($this->decode($row), $claimed);
        } catch (Throwable) {
            [$state, $error, $recipient] = ['unknown', 'delivery_interrupted', null];
        }
        $database->table('attendance_day_summaries')->where('id', $id)->where('delivery_state', 'sending')->where('attempted_at', $row->attempted_at)
            ->update(['delivery_state' => $state, 'delivery_error' => $error, 'recipient_user_id' => $recipient, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function prior(int $userId, string $key): ?int
    {
        $id = $this->database()->table('attendance_day_summaries')->where('requested_by_user_id', $userId)->where('idempotency_key', $key)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** The verified payload of one summary ($requester: only that account's own), or refused like an unknown one. */
    private function payload(int $id, ?int $requester): array
    {
        $row = $this->database()->table('attendance_day_summaries')->where('id', $id)
            ->when($requester !== null, fn (Builder $query) => $query->where('requested_by_user_id', $requester))->first(['payload_json', 'payload_sha256']);
        if ($row === null) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }

        return $this->decode($row);
    }

    private function decode(object $row): array
    {
        if (! hash_equals($row->payload_sha256, hash('sha256', $row->payload_json))) {
            throw new RuntimeException('A stored day summary does not match its fingerprint.');
        }

        return json_decode($row->payload_json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{path: string, name: string} rendered outside the read transaction */
    private function file(array $payload, string $locale): array
    {
        return ['path' => $this->renderer->render($payload, $locale), 'name' => AttendanceDaySummaryRenderer::filename($payload)];
    }

    private function summaries(): Builder
    {
        return $this->database()->table('attendance_day_summaries as s')->select(self::COLUMNS)->selectRaw(self::leaseExpired())
            ->orderByDesc('s.captured_at')->orderByDesc('s.id');
    }

    private function rows(iterable $rows): array
    {
        $list = [];
        $copies = $this->copies->counts(ReportCopies::DAY_SUMMARY, collect($rows)->map(fn (object $row): int => (int) $row->id)->values()->all());
        foreach ($rows as $row) {
            $row->state = $this->state($row);
            $row->copies = $copies[(int) $row->id] ?? null;
            $row->retryable = ($row->copies['retryable'] ?? 0) > 0;
            $list[] = $row;
        }

        return $list;
    }

    /** A claim left in flight past the identity lease may or may not have been accepted: it reads as unknown, never as sent. */
    private function state(object $row): string
    {
        return $row->delivery_state === 'sending' && (int) $row->lease_expired === 1 ? 'unknown' : $row->delivery_state;
    }

    private static function leaseExpired(): string
    {
        return '(s.attempted_at <= UTC_TIMESTAMP(6) - INTERVAL '.IdentityEmailTransport::LEASE_SECONDS.' SECOND) AS lease_expired';
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}

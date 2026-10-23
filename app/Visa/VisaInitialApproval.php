<?php

namespace App\Visa;

use App\Finance\FinanceNotifications;
use App\Identity\UserSessionRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The head's first administrative approval of a new visa request (D-255): "اعتماد الطلب وإرساله للمالية". Before it the
 * request can still be returned for entry correction; the approval locks the current version as approved by the head now,
 * so later changes go only through change requests, and queues the request finance notice. The operational status stays
 * submitted, so no transition row is written. This is neither an entry-correction decision nor a visa issuance.
 *
 * One transaction under HeadVisaAccess (users and department locks) -> request row lock and scope -> command ledger (same
 * key and payload replays the original result, a different payload is refused) -> state -> guard -> version -> files ->
 * version lock -> finance intent with recipient and file snapshots -> audit. Any failure rolls all of it back; SMTP never
 * runs here, the existing worker sends later.
 */
final class VisaInitialApproval
{
    private const TYPE = 'visa_request.initial_approval';

    private const RESULT = 'finance_notification';

    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly FinanceNotifications $finance,
        private readonly UserSessionRows $digests,
    ) {}

    /**
     * Head: {expected_version}. Returns public_id, the approved version, the request notice ID and whether it was a replay.
     *
     * @return array{public_id: string, version: int, finance_notification_id: int, replayed: bool}
     */
    public function approve(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_initial_approval.idempotency_key')]]);
        }
        $expected = $this->payload($payload);

        return $this->heads->asHead($session, function (object $user) use ($publicId, $key, $expected): array {
            $database = DB::connection('mariadb');
            $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) === 1
                ? $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first()
                : null;
            if ($request === null || (int) $request->department_id !== (int) $user->current_department_id) {
                throw new AuthorizationException(__('visa_entry.not_found'));
            }
            $scope = 'visa_request:'.$request->id;
            $hash = $this->digests->digest('caesar:command:'.self::TYPE.':v1', json_encode(
                ['public_id' => $request->public_id, 'payload' => ['expected_version' => $expected]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', self::TYPE)
                ->where('scope_key', $scope)->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($attempt !== null) {
                if (! hash_equals($attempt->payload_hash, $hash)) {
                    throw ValidationException::withMessages(['idempotency_key' => [__('visa_initial_approval.idempotency_conflict')]]);
                }

                return $this->replay($request, $attempt);
            }

            $version = (int) $request->current_version;
            if ($expected !== $version) {
                throw ValidationException::withMessages(['expected_version' => [__('visa_initial_approval.stale')]]);
            }
            $row = $database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', $version)
                ->lockForUpdate()->first(['attachment_ids_snapshot', 'locked_at']);
            if ($row === null) {
                throw new RuntimeException('Visa request version is missing.');
            }
            if ($request->status !== 'submitted' || $row->locked_at !== null) {
                throw ValidationException::withMessages(['review' => [__('visa_initial_approval.not_approvable')]]);
            }
            if ($database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['review' => [__('visa_initial_approval.review_active')]]);
            }
            $this->assertReady($request, json_decode($row->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR));

            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $commandId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $user->id, 'command_type' => self::TYPE, 'scope_key' => $scope, 'idempotency_key' => $key,
                'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            // Snapshot, travelers, files and source stay exactly as stored; only the approval and lock metadata are set.
            $database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', $version)
                ->update(['approved_by_user_id' => $user->id, 'approved_at' => $now, 'locked_at' => $now]);
            $notification = $this->finance->request($request, $version, $user, $now);
            $database->table('audit_events')->insert([
                'event_type' => 'visa_request.initially_approved', 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
                'department_id' => $request->department_id,
                'after_json' => json_encode(['public_id' => $request->public_id, 'version' => $version, 'locked' => true,
                    'finance_notification_id' => $notification], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'result' => 'success', 'occurred_at' => $now,
            ]);
            $database->table('command_attempts')->where('id', $commandId)->update([
                'state' => 'completed', 'result_kind' => self::RESULT, 'result_id' => $notification, 'completed_at' => $now,
            ]);

            return ['public_id' => $request->public_id, 'version' => $version, 'finance_notification_id' => $notification, 'replayed' => false];
        });
    }

    /** The original result: the request notice a completed approval produced; its request and version never change. */
    private function replay(object $request, object $attempt): array
    {
        $notification = $attempt->state === 'completed' && $attempt->result_kind === self::RESULT
            ? DB::connection('mariadb')->table('finance_notifications')->where('id', $attempt->result_id)->first(['id', 'visa_request_id', 'record_version', 'event_type'])
            : null;
        if ($notification === null || (int) $notification->visa_request_id !== (int) $request->id || $notification->event_type !== 'request') {
            throw new RuntimeException('Visa initial approval result is inconsistent.');
        }

        return ['public_id' => $request->public_id, 'version' => (int) $notification->record_version,
            'finance_notification_id' => (int) $notification->id, 'replayed' => true];
    }

    /** D-163, the same rule as VisaEntryCorrection::assertReady: preparation ready and every listed file approved and available. */
    private function assertReady(object $request, array $ids): void
    {
        $rows = $ids === [] ? collect() : DB::connection('mariadb')->table('visa_attachments')->whereIn('id', $ids)
            ->where('visa_request_id', $request->id)->orderBy('id')->sharedLock()->get(['attachment_context', 'scan_status', 'removed_at']);
        $ready = $request->preparation_status === 'ready' && $ids !== [] && $rows->count() === count(array_unique($ids))
            && $rows->every(fn (object $file): bool => $file->attachment_context === 'approved' && $file->scan_status === 'available' && $file->removed_at === null);
        if (! $ready) {
            throw ValidationException::withMessages(['attachments' => [__('visa_initial_approval.not_ready')]]);
        }
    }

    /** Exactly {expected_version}: a positive version number as an integer or canonical decimal string. */
    private function payload(array $payload): int
    {
        $unknown = array_diff(array_map('strval', array_keys($payload)), ['expected_version']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, [__('visa_initial_approval.unknown_field')]));
        }
        $value = $payload['expected_version'] ?? null;
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1) {
            return (int) $value;
        }

        throw ValidationException::withMessages(['expected_version' => [__('visa_initial_approval.invalid')]]);
    }
}

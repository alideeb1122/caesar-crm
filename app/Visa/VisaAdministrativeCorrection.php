<?php

namespace App\Visa;

use App\Finance\FinanceNotifications;
use App\Identity\OwnerSessions;
use App\Identity\UserSessionRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;

/**
 * Reasoned administrative correction of a visa request after its version was locked (D-143/D-144/D-152/D-155/D-157/D-160/D-167).
 * The active VISA head corrects requests of the current department; the Owner only as an audited exception through the same
 * command. It changes the approved entry fields and/or the operational status into a new locked version N+1 with source
 * administrative_correction; the approved file set stays exactly as it is (this slice adds and removes no files) and must be
 * usable now. The employee change workflow stays closed: VisaChangeEligibility is not involved and never loosened.
 *
 * The finance history must be settled (FinanceNotifications::correctionGate): the latest notice delivered, or failed_attention
 * everywhere, which the correction's administrative_correction notice then supersedes in the same transaction.
 * Every command: fresh session/role check -> department row then request row lock in the actor's scope -> command ledger (same
 * key and payload replays the original outcome, even after later versions; a different payload is refused) -> version, guard and
 * finance locks -> clock -> writes -> finance intent -> audit. Nothing is sent from here.
 */
final class VisaAdministrativeCorrection
{
    /** Correctable fields: the entry fields, the operational status and its refund pair. The file set and the derived profit are not. */
    public const FIELDS = [...VisaRequestInput::FIELDS, 'status', ...VisaVersionChange::REFUND];

    public const TYPE = 'visa_request.administrative_correction';

    public const REASON_CHARS = 1000;

    private const KEYS = ['expected_version', 'expected_notification_id', 'reason', 'values', 'currency_only_confirmed'];

    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly OwnerSessions $owners,
        private readonly VisaVersionChange $next,
        private readonly FinanceNotifications $finance,
        private readonly VisaFileReadiness $readiness,
        private readonly CatalogNames $names,
        private readonly UserSessionRows $digests,
    ) {}

    /**
     * Head of the request's current department: {expected_version, expected_notification_id, reason, values: {field: value},
     * currency_only_confirmed?}. Returns {public_id, version, finance_notification_id, replayed}.
     */
    public function head(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($key, $payload);

        return $this->heads->asHead($session, fn (object $user): array => $this->command($user, 'department_head',
            $this->request($publicId, (int) $user->current_department_id), $key, $payload));
    }

    /** The Owner's exception, for a request of any department; same payload, reason required as for the head. */
    public function owner(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->owners->transactionAsCurrent($session, static fn (): null => null);
        $payload = $this->payload($key, $payload);

        return $this->owners->transactionAsCurrent($session, fn (object $owner): array => $this->command($owner, 'owner',
            $this->request($publicId, null), $key, $payload));
    }

    /**
     * The request row under lock, in the head's department ($department) or any department for the Owner. The Owner locks the
     * request's own department row first, the order the head's access check already has, so its finance recipients cannot
     * change underneath. Anything outside the scope is simply not found.
     */
    private function request(string $publicId, ?int $department): object
    {
        $database = DB::connection('mariadb');
        $owner = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) === 1
            ? $database->table('visa_requests')->where('public_id', $publicId)->value('department_id') : null;
        if ($owner === null || ($department !== null && (int) $owner !== $department)) {
            throw new AuthorizationException(__('visa_admin.not_found'));
        }
        if ($department === null) {
            $database->table('departments')->where('id', $owner)->sharedLock()->first(['id']);
        }
        $request = $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first();
        if ($request === null || (int) $request->department_id !== (int) $owner) {
            throw new AuthorizationException(__('visa_admin.not_found'));
        }

        return $request;
    }

    private function command(object $actor, string $role, object $request, string $key, array $payload): array
    {
        $database = DB::connection('mariadb');
        $scope = 'visa_request:'.$request->id;
        $hash = $this->digests->digest('caesar:command:'.self::TYPE.':v1', $this->json(['public_id' => $request->public_id, 'payload' => $payload]));
        $attempt = $database->table('command_attempts')->where('actor_user_id', $actor->id)->where('command_type', self::TYPE)
            ->where('scope_key', $scope)->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($attempt !== null) {
            if (! hash_equals($attempt->payload_hash, $hash)) {
                throw ValidationException::withMessages(['idempotency_key' => [__('visa_admin.idempotency_conflict')]]);
            }

            return $this->replayed($request, $attempt);
        }

        $current = (int) $request->current_version;
        $version = $database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', $current)
            ->lockForUpdate()->first(['approved_snapshot', 'traveler_passports_snapshot', 'attachment_ids_snapshot', 'locked_at']);
        if ($version === null) {
            throw new RuntimeException('Visa request version is missing.');
        }
        if ($current !== $payload['expected_version']) {
            throw ValidationException::withMessages(['expected_version' => [__('visa_admin.stale')]]);
        }
        // Before the head's first approval the request is corrected through entry correction, not here (D-255).
        if ($version->locked_at === null) {
            throw ValidationException::withMessages(['review' => [__('visa_admin.not_locked')]]);
        }
        if ($database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['review' => [__('visa_admin.review_active')]]);
        }
        $gate = $this->finance->correctionGate((int) $request->id, $current, true);
        if ($gate['notice'] === null || $gate['notice']->id !== $payload['expected_notification_id']) {
            throw ValidationException::withMessages(['expected_notification_id' => [__('visa_admin.stale')]]);
        }
        if (! in_array($gate['verdict'], ['delivered', 'failed_attention'], true)) {
            throw ValidationException::withMessages(['finance' => [__('visa_admin.finance.'.$gate['verdict'])]]);
        }
        $snapshot = $this->decode($version->approved_snapshot);
        $travelers = $this->decode($version->traveler_passports_snapshot);
        $files = $this->decode($version->attachment_ids_snapshot);
        if (! $this->readiness->ready($request, $files)) {
            throw ValidationException::withMessages(['attachments' => [__('visa_admin.not_ready')]]);
        }
        $entered = $database->table('visa_travelers')->where('visa_request_id', $request->id)->orderBy('display_order')->pluck('passport_number')->all();
        $next = $this->next->apply($snapshot, $entered, ['snapshot' => $snapshot, 'travelers' => $travelers], $payload['values']);
        $this->next->assertChange($next['changed'], $payload['currency_only_confirmed']);

        // The clock is read after every lock is held, so the stored times order after anything those rows recorded.
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $commandId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $actor->id, 'command_type' => self::TYPE, 'scope_key' => $scope, 'idempotency_key' => $key,
            'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
        ]);
        $number = $current + 1;
        $status = $next['snapshot']['status'];
        $database->table('visa_requests')->where('id', $request->id)->update($next['snapshot'] + ['current_version' => $number, 'updated_at' => $now]);
        if ($next['passports'] !== $travelers) {
            $this->next->replaceTravelers($request, $next['passports']);
        }
        $versionId = (int) $database->table('visa_request_versions')->insertGetId([
            'visa_request_id' => $request->id, 'version_number' => $number, 'approved_snapshot' => $this->json($next['snapshot']),
            'traveler_passports_snapshot' => $this->json($next['passports']), 'attachment_ids_snapshot' => $version->attachment_ids_snapshot,
            'source_kind' => 'administrative_correction', 'source_id' => $commandId, 'approved_by_user_id' => $actor->id, 'approved_at' => $now, 'locked_at' => $now,
        ]);
        if ($status !== $request->status) {
            $database->table('visa_state_transitions')->insert([
                'visa_request_id' => $request->id, 'from_status' => $request->status, 'to_status' => $status, 'event_type' => 'administrative_correction',
                'source_kind' => 'administrative_correction', 'source_id' => $commandId, 'actor_user_id' => $actor->id, 'actor_role_snapshot' => $role,
                'reason' => $payload['reason'], 'occurred_at' => $now, 'command_id' => $commandId,
            ]);
        }
        $supersede = $gate['verdict'] === 'failed_attention';
        $notice = $this->finance->administrativeCorrection($request, $number, [
            'actor' => $actor, 'at' => $now,
            'reason' => $payload['reason'], 'actor_role' => $role, 'command_id' => $commandId, 'previous' => $gate['notice']->id, 'supersede' => $supersede,
        ]);
        // Identifiers, versions, states and field keys; the reason has its own column. No values, addresses or payloads.
        $database->table('audit_events')->insert([
            'event_type' => self::TYPE, 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->current_role_id,
            'actor_department_id' => $actor->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
            'department_id' => $request->department_id, 'reason' => $payload['reason'],
            'before_json' => $this->json(['public_id' => $request->public_id, 'version' => $current, 'status' => $request->status, 'finance_notification_id' => $gate['notice']->id]),
            'after_json' => $this->json([
                'public_id' => $request->public_id, 'version' => $number, 'status' => $status, 'actor_role' => $role, 'field_keys' => array_keys($next['changed']),
                'finance_notification_id' => $notice, 'superseded_notification_id' => $supersede ? $gate['notice']->id : null,
            ]),
            'result' => 'success', 'occurred_at' => $now,
        ]);
        $database->table('command_attempts')->where('id', $commandId)->update([
            'state' => 'completed', 'result_kind' => 'visa_request_version', 'result_id' => $versionId, 'completed_at' => $now,
        ]);

        return ['public_id' => $request->public_id, 'version' => $number, 'finance_notification_id' => $notice, 'replayed' => false];
    }

    /** The outcome a completed command recorded; its version and notice never change, whatever happened since. */
    private function replayed(object $request, object $attempt): array
    {
        $database = DB::connection('mariadb');
        $version = $attempt->state === 'completed' && $attempt->result_kind === 'visa_request_version'
            ? $database->table('visa_request_versions')->where('id', $attempt->result_id)->where('visa_request_id', $request->id)
                ->where('source_kind', 'administrative_correction')->where('source_id', $attempt->id)->value('version_number')
            : null;
        $notice = $version === null ? null : $database->table('finance_notifications')->where('visa_request_id', $request->id)
            ->where('record_version', $version)->where('event_type', 'administrative_correction')->value('id');
        if ($notice === null) {
            throw new RuntimeException('Visa administrative correction command result is inconsistent.');
        }

        return ['public_id' => $request->public_id, 'version' => (int) $version, 'finance_notification_id' => (int) $notice, 'replayed' => true];
    }

    /**
     * Pure canonical payload: exactly the known keys (currency_only_confirmed optional), positive expected numbers, the cleaned
     * required reason and a non-empty selection of correctable fields in self::FIELDS order. Values are judged under the locks.
     */
    private function payload(string $key, array $payload): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_admin.idempotency_key')]]);
        }
        $unknown = array_diff(array_map('strval', array_keys($payload)), self::KEYS);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, [__('visa_change.unknown_field')]));
        }
        $values = $payload['values'] ?? null;
        if (! is_array($values) || $values === [] || array_is_list($values)) {
            throw ValidationException::withMessages(['values' => [__('visa_change.selection_required')]]);
        }
        $errors = [];
        foreach (array_keys($values) as $field) {
            if (! in_array($field, self::FIELDS, true)) {
                $errors["values.$field"] = [__(match ($field) {
                    'profit_amount' => 'visa_change.profit_derived',
                    VisaFileCandidate::FIELD => 'visa_admin.files_unchanged',
                    default => 'visa_change.unknown_field',
                })];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $confirmed = $payload['currency_only_confirmed'] ?? null;
        $clean = [
            'expected_version' => $this->number($payload['expected_version'] ?? null, 'expected_version'),
            'expected_notification_id' => $this->number($payload['expected_notification_id'] ?? null, 'expected_notification_id'),
            'reason' => $this->reason($payload['reason'] ?? null),
            'values' => array_intersect_key(array_replace(array_fill_keys(self::FIELDS, null), $values), $values),
            'currency_only_confirmed' => $confirmed === null || is_bool($confirmed) ? $confirmed === true
                : throw ValidationException::withMessages(['currency_only_confirmed' => [__('visa_change.invalid')]]),
        ];
        try {
            $this->json($clean);
        } catch (JsonException) {
            // Submitted values are hashed as given; invalid UTF-8 or non-finite numbers are input errors, not server faults.
            throw ValidationException::withMessages(['values' => [__('visa_change.invalid')]]);
        }

        return $clean;
    }

    private function number(mixed $value, string $field): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1) {
            return (int) $value;
        }

        throw ValidationException::withMessages([$field => [__('visa_change.invalid')]]);
    }

    /** Required, multi-line, cleaned line by line like change notes, at most the audit column's 1000 characters. */
    private function reason(mixed $value): string
    {
        if (! is_string($value)) {
            throw ValidationException::withMessages(['reason' => [__($value === null ? 'visa_admin.reason_required' : 'visa_change.invalid')]]);
        }
        $lines = preg_split('/\r\n|\r|\n/', str_replace("\t", ' ', $value));
        foreach ($lines as $line) {
            if (! $this->names->isSafe($line)) {
                throw ValidationException::withMessages(['reason' => [__('visa_change.invalid')]]);
            }
        }
        $clean = trim(implode("\n", array_map(fn (string $line): string => $this->names->display($line), $lines)), "\n");
        if ($clean === '') {
            throw ValidationException::withMessages(['reason' => [__('visa_admin.reason_required')]]);
        }
        if (mb_strlen($clean, 'UTF-8') > self::REASON_CHARS) {
            throw ValidationException::withMessages(['reason' => [__('visa_admin.reason_too_long', ['max' => self::REASON_CHARS])]]);
        }

        return $clean;
    }

    private function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

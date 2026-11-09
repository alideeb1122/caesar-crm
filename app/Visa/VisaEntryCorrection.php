<?php

namespace App\Visa;

use App\Identity\UserSessionRows;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Entry correction of a submitted visa request (D-142/D-153/D-154/D-162/D-163/D-165/D-167, VISA_WORKFLOW_SPEC أ-1).
 * The VISA head returns selected fields with a reason, the creator resubmits exactly those fields, and a claiming head
 * accepts the complete candidate as a new approved version or rejects it and opens the next round.
 *
 * Every command: fresh role/department check -> request row lock and scope -> command ledger (same key and payload
 * replays the original result, a different payload is refused) -> guard -> round -> fields -> catalog -> attachments,
 * all in one transaction with its audit. The operational status stays as it is (D-155), so no transition row is written.
 * Return, claim and decisions need real readiness: preparation ready and only available files in the base version (D-163).
 * The head may also return the file set (VisaFileCandidate::FIELD): the creator keeps base files and uploads new ones, which stay
 * proposed until acceptance publishes them into the new version. Notifications and finance events are not produced here.
 */
final class VisaEntryCorrection
{
    /** Command => [stable result kind, state reported for that result]. */
    private const RESULTS = [
        'return' => ['visa_entry_returned', 'awaiting_employee'],
        'resubmit' => ['visa_entry_resubmitted', 'awaiting_head'],
        'claim' => ['visa_entry_claimed', 'awaiting_head'],
        'accept' => ['visa_entry_accepted', 'accepted'],
        'reject' => ['visa_entry_reopened', 'awaiting_employee'],
    ];

    /** Reasons and notes are MariaDB TEXT columns: 65,535 bytes. */
    private const TEXT_BYTES = 65535;

    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly EmployeeVisaAccess $employees,
        private readonly VisaEntryCorrectionCandidate $candidate,
        private readonly CatalogNames $names,
        private readonly UserSessionRows $digests,
        private readonly VisaFileReadiness $readiness,
        private readonly VisaFileCandidate $files,
    ) {}

    /** Head: {expected_version, reason, fields: {field: note|null}} opens round 1 or the next round after an accepted one. */
    public function returnForCorrection(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_version', 'reason', 'fields']);

        return $this->command('return', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload): int {
            if ((int) $request->current_version !== $payload['expected_version']) {
                throw ValidationException::withMessages(['expected_version' => [__('visa_entry.stale')]]);
            }
            if ($this->guard($request) !== null) {
                throw ValidationException::withMessages(['review' => [__('visa_entry.review_active')]]);
            }
            $this->assertWholePayment($payload['fields']);
            $this->assertReady($request, (int) $request->current_version);
            $roundId = $this->openRound($user, $request, $payload, $now);
            $this->audit($user, $request, 'visa_entry.returned', $roundId, ['field_keys' => array_keys($payload['fields'])], $now);

            return $roundId;
        });
    }

    /**
     * Creator: {expected_round, expected_version, values: {selected field: value}} with exactly the selected fields. When the
     * file set was returned, values.attachments is the list of kept base file IDs and $uploads the new files (none otherwise).
     */
    public function resubmit(Session $session, string $publicId, string $key, array $payload, mixed $uploads = []): array
    {
        $this->employees->asEmployee($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_round', 'expected_version', 'values']);
        $fileInput = null;
        if (array_key_exists(VisaFileCandidate::FIELD, $payload['values'])) {
            $fileInput = $this->files->input($payload['values'][VisaFileCandidate::FIELD], $uploads);
            unset($payload['values'][VisaFileCandidate::FIELD]);
        } elseif ($uploads !== [] && $uploads !== null) {
            throw ValidationException::withMessages([VisaFileCandidate::FIELD => [__('visa_entry.not_selected')]]);
        }
        $files = $fileInput === null ? null : $this->files->canonical($fileInput);

        return $this->files->staged($fileInput ?? ['keep' => [], 'files' => []], fn (array $staged): array => $this->command('resubmit', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload, $fileInput, $staged): int {
            $round = $this->activeRound($request, $payload, 'awaiting_employee');
            if ($fileInput !== null) {
                $payload['values'][VisaFileCandidate::FIELD] = null;
            }
            $fields = $this->roundFields($round);
            $errors = [];
            foreach (array_keys($payload['values']) as $field) {
                if (! isset($fields[$field])) {
                    $errors[$field] = [__('visa_entry.not_selected')];
                }
            }
            foreach (array_keys($fields) as $field) {
                if (! array_key_exists($field, $payload['values'])) {
                    $errors[$field] = [__('visa_entry.required')];
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $version = $this->version($request, (int) $round->base_version);
            $candidate = $this->candidate->complete($version['snapshot'], $this->candidate->base($version['snapshot'], $this->travelers($request)),
                array_diff_key($payload['values'], [VisaFileCandidate::FIELD => true]), $this->legacyPayment($version['snapshot'], array_keys($fields)));
            $proposedFiles = $fileInput === null ? null : $this->files->store($user, $request, $version['attachments'], $staged);
            foreach ($fields as $field => $row) {
                $value = match ($field) {
                    VisaFileCandidate::FIELD => $proposedFiles,
                    'passports' => array_column($candidate['passports'], 'passport_number'),
                    default => $candidate['fields'][$field],
                };
                DB::connection('mariadb')->table('visa_review_fields')->where('id', $row->id)->update(['proposed_value' => $this->json($value)]);
            }
            DB::connection('mariadb')->table('visa_entry_correction_rounds')->where('id', $round->id)
                ->update(['state' => 'awaiting_head', 'resubmitted_at' => $now]);
            $this->audit($user, $request, 'visa_entry.resubmitted', (int) $round->id, ['field_keys' => array_keys($fields)], $now);

            return (int) $round->id;
        }, fn (object $request, object $round): array => [
            'expected_round' => $payload['expected_round'], 'expected_version' => $payload['expected_version'],
            'values' => $this->selectedValues($request, $round, $payload['values']) + ($files === null ? [] : [VisaFileCandidate::FIELD => $files]),
        ]));
    }

    /** Head: {expected_round, expected_version}. Claiming again as the same head changes nothing; another head's claim is refused. */
    public function claim(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_round', 'expected_version']);

        return $this->command('claim', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload): int {
            $round = $this->activeRound($request, $payload, 'awaiting_head');
            $this->assertReady($request, (int) $round->base_version);
            if ($round->claimed_by_user_id === null) {
                DB::connection('mariadb')->table('visa_entry_correction_rounds')->where('id', $round->id)
                    ->update(['claimed_by_user_id' => $user->id, 'claimed_at' => $now]);
                $this->audit($user, $request, 'visa_entry.claimed', (int) $round->id, [], $now);
            } elseif ((int) $round->claimed_by_user_id !== (int) $user->id) {
                throw ValidationException::withMessages(['review' => [__('visa_entry.claimed_by_other')]]);
            }

            return (int) $round->id;
        });
    }

    /** Claiming head: {expected_round, expected_version}. Applies the complete validated candidate as the next approved version. */
    public function accept(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_round', 'expected_version']);

        return $this->command('accept', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload): int {
            $round = $this->activeRound($request, $payload, 'awaiting_head');
            $this->assertClaimedBy($round, $user);
            $proposed = [];
            foreach ($this->roundFields($round) as $field => $row) {
                if ($row->proposed_value === null) {
                    throw new RuntimeException('A resubmitted entry round has a field without a proposed value.');
                }
                $proposed[$field] = json_decode($row->proposed_value, true, 512, JSON_THROW_ON_ERROR);
            }
            $base = (int) $round->base_version;
            $version = $this->version($request, $base);
            $attachments = $proposed[VisaFileCandidate::FIELD] ?? $version['attachments'];
            unset($proposed[VisaFileCandidate::FIELD]);
            $candidate = $this->candidate->complete($version['snapshot'], $this->candidate->base($version['snapshot'], $this->travelers($request)), $proposed,
                $this->legacyPayment($version['snapshot'], array_keys($this->roundFields($round))));
            // The accepted file set must be usable now: kept approved files and the round's proposed uploads alike.
            if (! $this->readiness->ready($request, $attachments, true, ['approved', 'proposed'])) {
                throw ValidationException::withMessages(['attachments' => [__('visa_entry.not_ready')]]);
            }
            $this->files->publish($request, $attachments);

            $database = DB::connection('mariadb');
            $database->table('visa_requests')->where('id', $request->id)
                ->update($candidate['fields'] + ['current_version' => $base + 1, 'updated_at' => $now]);
            $database->table('visa_travelers')->where('visa_request_id', $request->id)->delete();
            foreach ($candidate['passports'] as $index => $passport) {
                $database->table('visa_travelers')->insert($passport + ['visa_request_id' => $request->id, 'display_order' => $index + 1]);
            }
            $database->table('visa_request_versions')->insert([
                'visa_request_id' => $request->id, 'version_number' => $base + 1,
                'approved_snapshot' => $this->json($candidate['fields'] + ['status' => $request->status]),
                'traveler_passports_snapshot' => $this->json(array_column($candidate['passports'], 'normalized_passport_number')),
                'attachment_ids_snapshot' => $this->json($attachments),
                'source_kind' => 'entry_correction', 'source_id' => $round->id, 'approved_by_user_id' => $user->id, 'approved_at' => $now, 'locked_at' => null,
            ]);
            $database->table('visa_entry_correction_rounds')->where('id', $round->id)->update([
                'state' => 'accepted', 'decided_by_user_id' => $user->id, 'decided_at' => $now, 'claimed_by_user_id' => null, 'claimed_at' => null,
            ]);
            $database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->delete();
            $this->audit($user, $request, 'visa_entry.accepted', (int) $round->id, [
                'version' => $base + 1, 'claimed_at' => $round->claimed_at, 'field_keys' => array_keys($this->roundFields($round)),
            ], $now);

            return (int) $round->id;
        });
    }

    /** Claiming head: {expected_round, expected_version, reason, fields}. Closes the round as rejected and opens the next one. */
    public function reject(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_round', 'expected_version', 'reason', 'fields']);

        return $this->command('reject', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload): int {
            $round = $this->activeRound($request, $payload, 'awaiting_head');
            $this->assertClaimedBy($round, $user);
            $this->assertReady($request, (int) $round->base_version);
            $this->assertWholePayment($payload['fields']);
            $database = DB::connection('mariadb');
            $database->table('visa_entry_correction_rounds')->where('id', $round->id)->update([
                'state' => 'rejected', 'decided_by_user_id' => $user->id, 'decided_at' => $now, 'decision_reason' => $payload['reason'],
                'claimed_by_user_id' => null, 'claimed_at' => null,
            ]);
            $database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->delete();
            $next = $this->openRound($user, $request, $payload, $now);
            $this->audit($user, $request, 'visa_entry.rejected', (int) $round->id, [
                'claimed_at' => $round->claimed_at, 'next_round_number' => (int) $round->round_number + 1, 'field_keys' => array_keys($payload['fields']),
            ], $now);

            return $next;
        });
    }

    /**
     * @param  Closure(object, object, string): int  $apply  performs the command and returns its result round ID
     * @param  ?Closure(object, object): array  $canonical  the hashed payload when it depends on the round's approved base
     */
    private function command(string $command, Session $session, string $publicId, string $key, array $payload, Closure $apply, ?Closure $canonical = null): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_entry.idempotency_key')]]);
        }
        $run = function (object $user) use ($command, $publicId, $key, $payload, $apply, $canonical): array {
            $database = DB::connection('mariadb');
            $request = $this->request($user, $publicId, $command === 'resubmit');
            $type = 'visa_entry.'.$command;
            $scope = 'visa_request:'.$request->id;
            $hash = fn (object $round): string => $this->hash($type, $request, $canonical === null ? $payload : $canonical($request, $round));
            $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', $type)
                ->where('scope_key', $scope)->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($attempt !== null) {
                $round = $this->resultRound($request, $attempt, self::RESULTS[$command][0]);
                if (! hash_equals($attempt->payload_hash, $hash($round))) {
                    throw ValidationException::withMessages(['idempotency_key' => [__('visa_entry.idempotency_conflict')]]);
                }

                return $this->result($command, $request, $round, true);
            }

            // Replays report a previous outcome; a new entry command must never bypass the locked-correction path.
            if ($request->status !== 'submitted' || $this->version($request, (int) $request->current_version)['locked_at'] !== null) {
                throw ValidationException::withMessages(['review' => [__('visa_entry.not_editable')]]);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $round = $database->table('visa_entry_correction_rounds')->where('id', $apply($user, $request, $now))->first();
            $database->table('command_attempts')->insert([
                'actor_user_id' => $user->id, 'command_type' => $type, 'scope_key' => $scope, 'idempotency_key' => $key,
                'payload_hash' => $hash($round), 'state' => 'completed', 'result_kind' => self::RESULTS[$command][0], 'result_id' => $round->id,
                'created_at' => $now, 'completed_at' => $now,
            ]);

            return $this->result($command, $request, $round, false);
        };

        return $command === 'resubmit' ? $this->employees->asEmployee($session, $run) : $this->heads->asHead($session, $run);
    }

    /** The request row under lock, in the actor's own department and, for the employee, created by them. */
    private function request(object $user, string $publicId, bool $creatorOnly): object
    {
        $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) === 1
            ? DB::connection('mariadb')->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first()
            : null;
        if ($request === null || (int) $request->department_id !== (int) $user->current_department_id
            || ($creatorOnly && (int) $request->creator_user_id !== (int) $user->id)) {
            throw new AuthorizationException(__('visa_entry.not_found'));
        }

        return $request;
    }

    /** The round a completed command referenced; its number and base never change, so the original result is reported. */
    private function resultRound(object $request, object $attempt, string $kind): object
    {
        $round = $attempt->state === 'completed' && $attempt->result_kind === $kind
            ? DB::connection('mariadb')->table('visa_entry_correction_rounds')->where('id', $attempt->result_id)->first()
            : null;
        if ($round === null || (int) $round->visa_request_id !== (int) $request->id) {
            throw new RuntimeException('Visa entry command result is inconsistent.');
        }

        return $round;
    }

    private function result(string $command, object $request, object $round, bool $replayed): array
    {
        return [
            'public_id' => $request->public_id, 'round_number' => (int) $round->round_number, 'state' => self::RESULTS[$command][1],
            'version' => (int) $round->base_version + ($command === 'accept' ? 1 : 0), 'replayed' => $replayed,
        ];
    }

    private function hash(string $type, object $request, array $payload): string
    {
        $canonical = json_encode(['public_id' => $request->public_id, 'payload' => $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->digests->digest('caesar:command:'.$type.':v1', $canonical);
    }

    /** Normalized submitted values in field order, judged against the round's immutable approved base. */
    private function selectedValues(object $request, object $round, array $submitted): array
    {
        $version = $this->version($request, (int) $round->base_version);
        $values = $this->candidate->normalize($this->candidate->base($version['snapshot'], $version['travelers']), $submitted,
            $this->legacyPayment($version['snapshot'], array_keys($this->roundFields($round))));
        $selected = [];
        foreach (VisaRequestInput::FIELDS as $field) {
            if (array_key_exists($field, $submitted)) {
                $selected[$field] = $field === 'passports' ? array_column($values['passports'], 'passport_number') : $values[$field];
            }
        }

        return $selected;
    }

    private function guard(object $request): ?object
    {
        return DB::connection('mariadb')->table('visa_active_review_guards')->where('visa_request_id', $request->id)->lockForUpdate()->first();
    }

    /** The guarded entry round matching the caller's expected round and base version, in the required state. */
    private function activeRound(object $request, array $payload, string $state): object
    {
        $guard = $this->guard($request);
        $round = $guard?->entry_round_id === null ? null
            : DB::connection('mariadb')->table('visa_entry_correction_rounds')->where('id', $guard->entry_round_id)->lockForUpdate()->first();
        if ($round === null || (int) $round->round_number !== $payload['expected_round']) {
            throw ValidationException::withMessages(['expected_round' => [__('visa_entry.stale')]]);
        }
        if ((int) $round->base_version !== $payload['expected_version'] || (int) $request->current_version !== $payload['expected_version']) {
            throw ValidationException::withMessages(['expected_version' => [__('visa_entry.stale')]]);
        }
        if ($round->state !== $state) {
            throw ValidationException::withMessages(['review' => [__('visa_entry.wrong_state')]]);
        }

        return $round;
    }

    private function assertClaimedBy(object $round, object $user): void
    {
        if ($round->claimed_by_user_id === null) {
            throw ValidationException::withMessages(['review' => [__('visa_entry.claim_required')]]);
        }
        if ((int) $round->claimed_by_user_id !== (int) $user->id) {
            throw ValidationException::withMessages(['review' => [__('visa_entry.claimed_by_other')]]);
        }
    }

    /** @return array<string, object> field key => row, in display order */
    private function roundFields(object $round): array
    {
        return DB::connection('mariadb')->table('visa_review_fields')->where('entry_round_id', $round->id)->orderBy('display_order')
            ->lockForUpdate()->get()->keyBy('field_key')->all();
    }

    /**
     * S14-B3: a payment edit selects the whole group, so the creator can always enter a complete, consistent combination.
     * Checked inside the command, after completed replays, so a historical return or rejection still reports its result.
     */
    private function assertWholePayment(array $fields): void
    {
        if ($this->candidate->partialPayment(array_keys($fields))) {
            throw ValidationException::withMessages(['fields' => [__('visa_entry.payment_group')]]);
        }
    }

    /**
     * A round opened before S14-B, proven by stored rows only: its base snapshot has no cash detail key and its selection holds part
     * of the payment group, which no later return or rejection accepts. It finishes as it was opened, method and channel unrecorded.
     */
    private function legacyPayment(array $snapshot, array $fieldKeys): bool
    {
        return ! $this->candidate->recordsCashDetail($snapshot) && $this->candidate->partialPayment($fieldKeys);
    }

    /** New awaiting_employee round on the current version, its selected fields with approved values, and the guard. */
    private function openRound(object $user, object $request, array $payload, string $now): int
    {
        $database = DB::connection('mariadb');
        $current = (int) $request->current_version;
        $version = $this->version($request, $current);
        $before = $this->candidate->base($version['snapshot'], $this->travelers($request)) + [VisaFileCandidate::FIELD => $version['attachments']];
        $roundId = (int) $database->table('visa_entry_correction_rounds')->insertGetId([
            'visa_request_id' => $request->id,
            'round_number' => 1 + (int) $database->table('visa_entry_correction_rounds')->where('visa_request_id', $request->id)->max('round_number'),
            'state' => 'awaiting_employee', 'returned_by_user_id' => $user->id, 'return_reason' => $payload['reason'], 'returned_at' => $now,
            'base_version' => $current,
        ]);
        $order = 0;
        foreach ($payload['fields'] as $field => $note) {
            $database->table('visa_review_fields')->insert([
                'entry_round_id' => $roundId, 'proposal_id' => null, 'field_key' => $field, 'before_value' => $this->json($before[$field]),
                'proposed_value' => null, 'is_flagged' => 1, 'reviewer_note' => $note, 'display_order' => ++$order,
            ]);
        }
        $database->table('visa_active_review_guards')->insert([
            'visa_request_id' => $request->id, 'entry_round_id' => $roundId, 'change_request_id' => null, 'created_by_user_id' => $user->id, 'created_at' => $now,
        ]);

        return $roundId;
    }

    /** D-163/D-254 through the shared VisaFileReadiness rule: the base version's approved files are usable. */
    private function assertReady(object $request, int $versionNumber): void
    {
        if (! $this->readiness->ready($request, $this->version($request, $versionNumber)['attachments'])) {
            throw ValidationException::withMessages(['attachments' => [__('visa_entry.not_ready')]]);
        }
    }

    /** @return array{snapshot: array, travelers: list<string>, attachments: list<int>, locked_at: ?string} */
    private function version(object $request, int $number): array
    {
        $row = DB::connection('mariadb')->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', $number)
            ->sharedLock()->first(['approved_snapshot', 'traveler_passports_snapshot', 'attachment_ids_snapshot', 'locked_at']);
        if ($row === null) {
            throw new RuntimeException('Visa request version is missing.');
        }

        return [
            'locked_at' => $row->locked_at,
            'snapshot' => json_decode($row->approved_snapshot, true, 512, JSON_THROW_ON_ERROR),
            'travelers' => json_decode($row->traveler_passports_snapshot, true, 512, JSON_THROW_ON_ERROR),
            'attachments' => json_decode($row->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    /** @return list<string> the current traveler passport numbers as entered, in order */
    private function travelers(object $request): array
    {
        return DB::connection('mariadb')->table('visa_travelers')->where('visa_request_id', $request->id)->orderBy('display_order')
            ->pluck('passport_number')->all();
    }

    /** Bounded allowlist: identifiers, round, states, versions and field keys only; no reasons, notes or field values. */
    private function audit(object $user, object $request, string $event, int $roundId, array $after, string $now): void
    {
        $round = DB::connection('mariadb')->table('visa_entry_correction_rounds')->where('id', $roundId)->first(['round_number', 'state', 'base_version']);
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
            'department_id' => $request->department_id,
            'after_json' => $this->json([
                'public_id' => $request->public_id, 'round_number' => (int) $round->round_number, 'round_state' => $round->state,
                'base_version' => (int) $round->base_version,
            ] + $after),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Pure canonical payload: exactly the command's keys, positive expected numbers, cleaned reason and notes,
     * selected fields in VisaRequestInput::FIELDS order. Submitted values are judged later against the approved base.
     *
     * @param  list<string>  $keys
     */
    private function payload(array $payload, array $keys): array
    {
        $unknown = array_diff(array_map('strval', array_keys($payload)), $keys);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, [__('visa_entry.unknown_field')]));
        }
        $clean = [];
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;
            $clean[$key] = match ($key) {
                'expected_round', 'expected_version' => $this->number($value, $key),
                'reason' => $this->text($value, 'reason', true),
                'fields' => $this->fields($value),
                'values' => is_array($value) && $value !== [] && ! array_is_list($value) ? $value
                    : throw ValidationException::withMessages(['values' => [__('visa_entry.invalid')]]),
            };
        }

        return $clean;
    }

    private function number(mixed $value, string $field): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1) {
            return (int) $value;
        }

        throw ValidationException::withMessages([$field => [__('visa_entry.invalid')]]);
    }

    /** Multi-line text cleaned line by line like the request notes; returns null only when optional and empty. */
    private function text(mixed $value, string $field, bool $required): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw ValidationException::withMessages([$field => [__('visa_entry.invalid')]]);
        }
        $lines = preg_split('/\r\n|\r|\n/', str_replace("\t", ' ', $value ?? ''));
        foreach ($lines as $line) {
            if (! $this->names->isSafe($line)) {
                throw ValidationException::withMessages([$field => [__('visa_entry.invalid')]]);
            }
        }
        $clean = trim(implode("\n", array_map(fn (string $line): string => $this->names->display($line), $lines)), "\n");
        if ($clean === '') {
            return $required ? throw ValidationException::withMessages([$field => [__('visa_entry.required')]]) : null;
        }
        if (strlen($clean) > self::TEXT_BYTES) {
            throw ValidationException::withMessages([$field => [__('visa_entry.too_long')]]);
        }

        return $clean;
    }

    /** @return array<string, ?string> selected entry field or the file set => optional note; profit, status and identity are not selectable */
    private function fields(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            throw ValidationException::withMessages(['fields' => [__('visa_entry.fields_required')]]);
        }
        $errors = [];
        foreach (array_keys($value) as $field) {
            if (! in_array($field, [...VisaRequestInput::FIELDS, VisaFileCandidate::FIELD], true)) {
                $errors["fields.$field"] = [__('visa_entry.not_correctable')];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $fields = [];
        foreach ([...VisaRequestInput::FIELDS, VisaFileCandidate::FIELD] as $field) {
            if (array_key_exists($field, $value)) {
                $fields[$field] = $this->text($value[$field], "fields.$field", false);
            }
        }

        return $fields;
    }
}

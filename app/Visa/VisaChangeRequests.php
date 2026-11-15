<?php

namespace App\Visa;

use App\Finance\FinanceNotifications;
use App\Identity\UserSessionRows;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;

/**
 * Operational change requests (VISA_WORKFLOW_SPEC ب/ج/د/هـ; D-143/D-152/D-153/D-157/D-160/D-162/D-165/D-167).
 * The creator proposes a change of the supplier and/or the status (S19 EMPLOYEE_FIELDS) on a version still open to changes (VisaChangeEligibility):
 * a new request directly after creation, or a historical D-255 initial lock; never after an approved change. A head claims it,
 * rejects it with a reason and flagged fields (the creator resubmits exactly those, anchored to the previous proposal),
 * or accepts it: the next version is applied and locked at once, with its transition, audit and the approved_change
 * finance notification snapshot in the same transaction.
 *
 * Every command: fresh role/department check -> request row lock and scope -> command ledger (same key and payload replays
 * the original outcome, even after later decisions; a different payload is refused) -> state checks -> writes -> audit.
 * The file set (VisaFileCandidate::FIELD) is kept from the anchor or replaced: new uploads stay proposed until acceptance publishes them.
 */
final class VisaChangeRequests
{
    public const STATUSES = ['submitted', 'under_review', 'issued', 'rejected', 'rejected_non_refundable', 'cancelled'];

    /** Stored change fields, including historical file changes; new returns exclude the file set. */
    public const FIELDS = [...VisaRequestInput::FIELDS, 'status', ...VisaVersionChange::REFUND, VisaFileCandidate::FIELD];

    /** The two forms of one supplier choice: a catalog supplier or a custom name (VisaRequestInput keeps them exclusive). */
    public const SUPPLIER = ['supplier_id', 'custom_supplier_name'];

    /**
     * S19: a new employee-initiated proposal may touch only supplier or status and its refund pair.
     * A head's explicit return can reopen other fields in that one proposal.
     */
    public const EMPLOYEE_FIELDS = [...self::SUPPLIER, 'status', ...VisaVersionChange::REFUND];

    /** Command => [stable result kind, state reported for that result]. */
    private const RESULTS = [
        'propose' => ['visa_change_proposed', 'awaiting_head'],
        'resubmit' => ['visa_change_resubmitted', 'awaiting_head'],
        'claim' => ['visa_change_claimed', 'awaiting_head'],
        'reject' => ['visa_change_rejected', 'awaiting_employee'],
        'accept' => ['visa_change_approved', 'approved'],
    ];

    /** Notes and reasons are MariaDB TEXT columns: 65,535 bytes. */
    private const TEXT_BYTES = 65535;

    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly EmployeeVisaAccess $employees,
        private readonly VisaEntryCorrectionCandidate $candidate,
        private readonly FinanceNotifications $finance,
        private readonly CatalogNames $names,
        private readonly UserSessionRows $digests,
        private readonly VisaChangeEligibility $eligibility,
        private readonly VisaFileReadiness $readiness,
        private readonly VisaFileCandidate $files,
        private readonly VisaVersionChange $next,
    ) {}

    /**
     * Creator: {expected_version, values: {field: value}, employee_note?, currency_only_confirmed?}. values.attachments, when
     * given, lists the kept file IDs of the approved version and $uploads carries the new files.
     */
    public function propose(Session $session, string $publicId, string $key, array $payload, mixed $uploads = []): array
    {
        $this->employees->asEmployee($session, static fn (): null => null);
        [$payload, $fileInput] = $this->withFiles($this->employeeValues($this->payload($payload, ['expected_version', 'values', 'employee_note', 'currency_only_confirmed'])), $uploads);

        return $this->files->staged($fileInput, fn (array $staged): array => $this->command('propose', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload, $staged): int {
            if ((int) $request->current_version !== $payload['expected_version']) {
                throw ValidationException::withMessages(['expected_version' => [__('visa_change.stale')]]);
            }
            if ($this->guard($request) !== null) {
                throw ValidationException::withMessages(['review' => [__('visa_change.review_active')]]);
            }
            $version = $this->version($request, (int) $request->current_version);
            if ($version['attachments'] === []) {
                throw ValidationException::withMessages(['attachments' => [__('visa_change.attachments_required')]]);
            }
            $attachments = array_key_exists(VisaFileCandidate::FIELD, $payload['values'])
                ? $this->files->store($user, $request, $version['attachments'], $staged) : $version['attachments'];
            $proposal = $this->proposal($version['snapshot'], $this->travelers($request), $version, $payload, $attachments);

            $database = DB::connection('mariadb');
            $changeId = (int) $database->table('visa_change_requests')->insertGetId([
                'visa_request_id' => $request->id, 'requested_by_user_id' => $user->id, 'state' => 'awaiting_head',
                'created_at' => $now, 'submitted_at' => $now, 'base_version' => $request->current_version,
            ]);
            $proposalId = $this->insertProposal($user, $changeId, 1, $proposal, $version, $payload['employee_note'], $now);
            $database->table('visa_active_review_guards')->insert([
                'visa_request_id' => $request->id, 'entry_round_id' => null, 'change_request_id' => $changeId, 'created_by_user_id' => $user->id, 'created_at' => $now,
            ]);
            $this->audit($user, $request, 'visa_change.proposed', $proposalId, ['field_keys' => array_keys($proposal['changed'])], $now);

            return $proposalId;
        }));
    }

    /**
     * Creator: {expected_proposal, expected_version, values: {flagged field: value}, employee_note?, currency_only_confirmed?}.
     * A flagged file set is given like in propose, its kept IDs taken from the previous proposal; otherwise that set carries over.
     */
    public function resubmit(Session $session, string $publicId, string $key, array $payload, mixed $uploads = []): array
    {
        $this->employees->asEmployee($session, static fn (): null => null);
        [$payload, $fileInput] = $this->withFiles($this->payload($payload, ['expected_proposal', 'expected_version', 'values', 'employee_note', 'currency_only_confirmed']), $uploads);

        return $this->files->staged($fileInput, fn (array $staged): array => $this->command('resubmit', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload, $staged): int {
            [$change, $previous] = $this->active($request, $payload, 'rejected');
            // Only fields explicitly returned by the head are editable; an employee-initiated proposal remains narrower.
            $flagged = self::forCorrection(DB::connection('mariadb')->table('visa_review_fields')->where('proposal_id', $previous->id)->where('is_flagged', 1)
                ->pluck('field_key')->all());
            $errors = [];
            foreach (array_keys($payload['values']) as $field) {
                if (! in_array($field, $flagged, true)) {
                    $errors[$field] = [__('visa_change.not_selected')];
                }
            }
            // The refund pair may be left out; the next values still require it for a new refundable rejection. A flagged
            // supplier needs one of its two forms; the other keeps the previous value and the create rules judge the pair.
            foreach (array_diff($flagged, VisaVersionChange::REFUND, self::SUPPLIER) as $field) {
                if (! array_key_exists($field, $payload['values'])) {
                    $errors[$field] = [__('visa_change.required')];
                }
            }
            if (array_intersect($flagged, self::SUPPLIER) !== [] && array_intersect_key($payload['values'], array_flip(self::SUPPLIER)) === []) {
                $errors['supplier_id'] = [__('visa_change.required')];
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $version = $this->version($request, (int) $change->base_version);
            $anchor = $this->decode($previous->attachment_ids_snapshot);
            $attachments = array_key_exists(VisaFileCandidate::FIELD, $payload['values'])
                ? $this->files->store($user, $request, $anchor, $staged) : $anchor;
            $proposal = $this->proposal($this->decode($previous->proposed_snapshot), $this->decode($previous->traveler_passports_snapshot), $version, $payload, $attachments,
                $this->legacyPayment($change));

            $number = (int) $previous->proposal_number + 1;
            $proposalId = $this->insertProposal($user, (int) $change->id, $number, $proposal, $version, $payload['employee_note'], $now);
            DB::connection('mariadb')->table('visa_change_requests')->where('id', $change->id)->update([
                'state' => 'awaiting_head', 'submitted_at' => $now, 'decided_by_user_id' => null, 'decided_at' => null, 'decision_reason' => null,
            ]);
            $this->audit($user, $request, 'visa_change.resubmitted', $proposalId, ['field_keys' => array_keys($proposal['changed'])], $now);

            return $proposalId;
        }));
    }

    /** Head: {expected_proposal, expected_version}. Claiming again as the same head changes nothing; another head's claim is refused. */
    public function claim(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_proposal', 'expected_version']);

        return $this->command('claim', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload): int {
            [$change, $proposal] = $this->active($request, $payload, 'awaiting_head');
            $this->assertReady($request, $this->version($request, (int) $change->base_version));
            if ($change->claimed_by_user_id === null) {
                DB::connection('mariadb')->table('visa_change_requests')->where('id', $change->id)->update(['claimed_by_user_id' => $user->id, 'claimed_at' => $now]);
                $this->audit($user, $request, 'visa_change.claimed', (int) $proposal->id, [], $now);
            } elseif ((int) $change->claimed_by_user_id !== (int) $user->id) {
                throw ValidationException::withMessages(['review' => [__('visa_change.claimed_by_other')]]);
            }

            return (int) $proposal->id;
        });
    }

    /** Claiming head: {expected_proposal, expected_version, reason, fields: {field: note|null}}. The creator corrects the flagged fields next. */
    public function reject(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_proposal', 'expected_version', 'reason', 'fields']);

        return $this->command('reject', $session, $publicId, $key, $payload, function (object $user, object $request, string $now) use ($payload): int {
            [$change, $proposal] = $this->active($request, $payload, 'awaiting_head');
            $this->assertClaimedBy($change, $user);
            $version = $this->version($request, (int) $change->base_version);
            $this->assertReady($request, $version);
            if (array_key_exists(VisaFileCandidate::FIELD, $payload['fields'])) {
                throw ValidationException::withMessages(['fields.'.VisaFileCandidate::FIELD => [__('visa_change.attachments_not_returnable')]]);
            }
            if ($this->candidate->partialPayment(array_keys($payload['fields']))) {
                throw ValidationException::withMessages(['fields' => [__('visa_entry.payment_group')]]);
            }
            // A flagged status opens its refund pair; a flagged supplier opens both catalog and custom forms.
            $payload['fields'] += array_fill_keys(array_diff(self::forCorrection(array_keys($payload['fields'])), array_keys($payload['fields'])), null);

            $database = DB::connection('mariadb');
            $rows = $database->table('visa_review_fields')->where('proposal_id', $proposal->id)->lockForUpdate()->get()->keyBy('field_key');
            $approved = $this->comparable($version['snapshot'], $version['travelers']) + [VisaFileCandidate::FIELD => $version['attachments']];
            $proposed = $this->comparable($this->decode($proposal->proposed_snapshot), $this->decode($proposal->traveler_passports_snapshot))
                + [VisaFileCandidate::FIELD => $this->decode($proposal->attachment_ids_snapshot)];
            $order = (int) $rows->max('display_order');
            foreach ($payload['fields'] as $field => $note) {
                // A field the proposal did not change is flagged through its own row; recorded values are never rewritten.
                if ($rows->has($field)) {
                    $database->table('visa_review_fields')->where('id', $rows[$field]->id)->update(['is_flagged' => 1, 'reviewer_note' => $note]);
                } else {
                    $database->table('visa_review_fields')->insert([
                        'entry_round_id' => null, 'proposal_id' => $proposal->id, 'field_key' => $field, 'before_value' => $this->json($approved[$field]),
                        'proposed_value' => $this->json($proposed[$field]), 'is_flagged' => 1, 'reviewer_note' => $note, 'display_order' => ++$order,
                    ]);
                }
            }
            $decision = ['state' => 'rejected', 'decided_by_user_id' => $user->id, 'decided_at' => $now, 'decision_reason' => $payload['reason']];
            $database->table('visa_change_proposals')->where('id', $proposal->id)->update($decision);
            $database->table('visa_change_requests')->where('id', $change->id)->update($decision + ['claimed_by_user_id' => null, 'claimed_at' => null]);
            $this->audit($user, $request, 'visa_change.rejected', (int) $proposal->id, [
                'claimed_at' => $change->claimed_at, 'field_keys' => array_keys($payload['fields']),
            ], $now);

            return (int) $proposal->id;
        });
    }

    /** Claiming head: {expected_proposal, expected_version}. Applies the proposal as the next version, locked immediately. */
    public function accept(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        $payload = $this->payload($payload, ['expected_proposal', 'expected_version']);

        return $this->command('accept', $session, $publicId, $key, $payload, function (object $user, object $request, string $now, int $commandId) use ($payload): int {
            [$change, $proposal] = $this->active($request, $payload, 'awaiting_head');
            $this->assertClaimedBy($change, $user);
            $base = (int) $change->base_version;
            $version = $this->version($request, $base);
            $this->assertReady($request, $version);
            // The proposal's file set (kept approved files and its own proposed uploads) must be usable now; acceptance publishes it.
            $attachments = $this->decode($proposal->attachment_ids_snapshot);
            if (! $this->readiness->ready($request, $attachments, true, ['approved', 'proposed'])) {
                throw ValidationException::withMessages(['attachments' => [__('visa_change.not_ready')]]);
            }
            $this->files->publish($request, $attachments);

            // The complete candidate is validated again now: changed catalog choices must still be active.
            $approved = $this->comparable($version['snapshot'], $version['travelers']);
            $proposed = $this->comparable($this->decode($proposal->proposed_snapshot), $this->decode($proposal->traveler_passports_snapshot));
            $differs = array_filter($proposed, fn (mixed $value, string $field): bool => $value !== $approved[$field], ARRAY_FILTER_USE_BOTH);
            $candidate = $this->candidate->complete($version['snapshot'], $this->candidate->base($version['snapshot'], $this->travelers($request)),
                array_diff_key($differs, ['status' => true] + array_flip(VisaVersionChange::REFUND)), $this->legacyPayment($change));
            $passports = array_column($candidate['passports'], 'normalized_passport_number');
            $status = $proposed['status'];
            // The refund pair was judged when proposed against the same anchor; the request's CHECK holds it to the status.
            $refund = array_intersect_key($proposed, array_flip(VisaVersionChange::REFUND));
            if ($this->comparable($candidate['fields'] + ['status' => $status] + $refund, $passports) !== $proposed) {
                throw new RuntimeException('A visa change proposal no longer matches its validated candidate.');
            }

            $database = DB::connection('mariadb');
            $database->table('visa_requests')->where('id', $request->id)
                ->update($candidate['fields'] + ['status' => $status] + $refund + ['current_version' => $base + 1, 'updated_at' => $now]);
            if ($passports !== $version['travelers']) {
                $this->next->replaceTravelers($request, $passports);
            }
            $database->table('visa_request_versions')->insert([
                'visa_request_id' => $request->id, 'version_number' => $base + 1,
                'approved_snapshot' => $this->json($candidate['fields'] + ['status' => $status] + $refund),
                'traveler_passports_snapshot' => $this->json($passports), 'attachment_ids_snapshot' => $this->json($attachments),
                'source_kind' => 'change_proposal', 'source_id' => $proposal->id, 'approved_by_user_id' => $user->id, 'approved_at' => $now, 'locked_at' => $now,
            ]);
            if ($status !== $request->status) {
                $database->table('visa_state_transitions')->insert([
                    'visa_request_id' => $request->id, 'from_status' => $request->status, 'to_status' => $status, 'event_type' => 'change_approved',
                    'source_kind' => 'change_proposal', 'source_id' => $proposal->id, 'actor_user_id' => $user->id, 'actor_role_snapshot' => 'department_head',
                    'reason' => null, 'occurred_at' => $now, 'command_id' => $commandId,
                ]);
            }
            $decision = ['state' => 'approved', 'decided_by_user_id' => $user->id, 'decided_at' => $now];
            $database->table('visa_change_proposals')->where('id', $proposal->id)->update($decision);
            $database->table('visa_change_requests')->where('id', $change->id)->update($decision + ['claimed_by_user_id' => null, 'claimed_at' => null]);
            $database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->delete();
            $notification = $this->finance->approvedChange($request, $base + 1, $user, $now);
            $this->audit($user, $request, 'visa_change.approved', (int) $proposal->id, [
                'version' => $base + 1, 'claimed_at' => $change->claimed_at,
                'field_keys' => [...array_keys($differs), ...($attachments === $version['attachments'] ? [] : [VisaFileCandidate::FIELD])],
                'finance_notification_id' => $notification,
            ], $now);

            return (int) $proposal->id;
        });
    }

    /**
     * @param  Closure(object, object, string, int): int  $apply  performs the command and returns its result proposal ID
     */
    private function command(string $command, Session $session, string $publicId, string $key, array $payload, Closure $apply): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_change.idempotency_key')]]);
        }
        $employee = in_array($command, ['propose', 'resubmit'], true);
        $run = function (object $user) use ($command, $publicId, $key, $payload, $apply, $employee): array {
            $database = DB::connection('mariadb');
            $request = $this->request($user, $publicId, $employee);
            $type = 'visa_change.'.$command;
            $scope = 'visa_request:'.$request->id;
            try {
                $canonical = json_encode(['public_id' => $request->public_id, 'payload' => $payload], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (JsonException) {
                // Submitted values are hashed as given; invalid UTF-8 or non-finite numbers are input errors, not server faults.
                throw ValidationException::withMessages(['values' => [__('visa_change.invalid')]]);
            }
            $hash = $this->digests->digest('caesar:command:'.$type.':v1', $canonical);
            $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', $type)
                ->where('scope_key', $scope)->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($attempt !== null) {
                if (! hash_equals($attempt->payload_hash, $hash)) {
                    throw ValidationException::withMessages(['idempotency_key' => [__('visa_change.idempotency_conflict')]]);
                }

                return $this->result($command, $request, $this->resultProposal($request, $attempt, self::RESULTS[$command][0]), true);
            }

            // Replays report a previous outcome. A new command needs a version still open to changes (S14): a new request never
            // locked, or a historical D-255 initial lock; a version locked by an approved change or a correction stays closed
            // (D-152). Accepted history is never rewritten by this check.
            $locked = $this->version($request, (int) $request->current_version)['locked_at'];
            if (! $this->eligibility->open((int) $request->id, (int) $request->current_version, $locked)) {
                throw ValidationException::withMessages(['review' => [__('visa_change.not_editable')]]);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $commandId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $user->id, 'command_type' => $type, 'scope_key' => $scope, 'idempotency_key' => $key,
                'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            $proposalId = $apply($user, $request, $now, $commandId);
            $database->table('command_attempts')->where('id', $commandId)->update([
                'state' => 'completed', 'result_kind' => self::RESULTS[$command][0], 'result_id' => $proposalId, 'completed_at' => $now,
            ]);

            return $this->result($command, $request, $database->table('visa_change_proposals')->where('id', $proposalId)->first(), false);
        };

        return $employee ? $this->employees->asEmployee($session, $run) : $this->heads->asHead($session, $run);
    }

    /** The request row under lock, in the actor's own department and, for the employee, created by them. */
    private function request(object $user, string $publicId, bool $creatorOnly): object
    {
        $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) === 1
            ? DB::connection('mariadb')->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first()
            : null;
        if ($request === null || (int) $request->department_id !== (int) $user->current_department_id
            || ($creatorOnly && (int) $request->creator_user_id !== (int) $user->id)) {
            throw new AuthorizationException(__('visa_change.not_found'));
        }

        return $request;
    }

    /** The proposal a completed command referenced; proposal numbers and base versions never change. */
    private function resultProposal(object $request, object $attempt, string $kind): object
    {
        $proposal = $attempt->state === 'completed' && $attempt->result_kind === $kind
            ? DB::connection('mariadb')->table('visa_change_proposals as p')->join('visa_change_requests as c', 'c.id', '=', 'p.change_request_id')
                ->where('p.id', $attempt->result_id)->first(['p.id', 'p.proposal_number', 'c.visa_request_id'])
            : null;
        if ($proposal === null || (int) $proposal->visa_request_id !== (int) $request->id) {
            throw new RuntimeException('Visa change command result is inconsistent.');
        }

        return $proposal;
    }

    private function result(string $command, object $request, object $proposal, bool $replayed): array
    {
        $base = (int) DB::connection('mariadb')->table('visa_change_proposals as p')->join('visa_change_requests as c', 'c.id', '=', 'p.change_request_id')
            ->where('p.id', $proposal->id)->value('c.base_version');

        return [
            'public_id' => $request->public_id, 'proposal_number' => (int) $proposal->proposal_number, 'state' => self::RESULTS[$command][1],
            'version' => $base + ($command === 'accept' ? 1 : 0), 'replayed' => $replayed,
        ];
    }

    private function guard(object $request): ?object
    {
        return DB::connection('mariadb')->table('visa_active_review_guards')->where('visa_request_id', $request->id)->lockForUpdate()->first();
    }

    /** @return array{0: object, 1: object} the guarded change request and its latest proposal, matching the caller's view and state */
    private function active(object $request, array $payload, string $state): array
    {
        $database = DB::connection('mariadb');
        $guard = $this->guard($request);
        $change = $guard?->change_request_id === null ? null
            : $database->table('visa_change_requests')->where('id', $guard->change_request_id)->lockForUpdate()->first();
        $proposal = $change === null ? null
            : $database->table('visa_change_proposals')->where('change_request_id', $change->id)->orderByDesc('proposal_number')->lockForUpdate()->first();
        if ($proposal === null || (int) $proposal->proposal_number !== $payload['expected_proposal']) {
            throw ValidationException::withMessages(['expected_proposal' => [__('visa_change.stale')]]);
        }
        if ((int) $change->base_version !== $payload['expected_version'] || (int) $request->current_version !== $payload['expected_version']) {
            throw ValidationException::withMessages(['expected_version' => [__('visa_change.stale')]]);
        }
        if ($change->state !== $state) {
            throw ValidationException::withMessages(['review' => [__('visa_change.wrong_state')]]);
        }

        return [$change, $proposal];
    }

    private function assertClaimedBy(object $change, object $user): void
    {
        if ($change->claimed_by_user_id === null) {
            throw ValidationException::withMessages(['review' => [__('visa_change.claim_required')]]);
        }
        if ((int) $change->claimed_by_user_id !== (int) $user->id) {
            throw ValidationException::withMessages(['review' => [__('visa_change.claimed_by_other')]]);
        }
    }

    /**
     * The complete proposed record: the anchor (approved version or previous proposal) with the submitted values applied and
     * validated by the create rules, compared with the approved version.
     *
     * @param  list<string>  $passports  the anchor's traveler passport numbers
     * @return array{snapshot: array, passports: list<string>, changed: array<string, array{0: mixed, 1: mixed}>}
     */
    private function proposal(array $anchor, array $passports, array $version, array $payload, array $attachments, bool $legacyPayment = false): array
    {
        $proposal = $this->next->apply($anchor, $passports, $version, array_diff_key($payload['values'], [VisaFileCandidate::FIELD => true]), $legacyPayment);
        if ($attachments !== $version['attachments']) {
            $proposal['changed'][VisaFileCandidate::FIELD] = [$version['attachments'], $attachments];
        }
        $this->next->assertChange($proposal['changed'], $payload['currency_only_confirmed']);

        return $proposal + ['attachments' => $attachments];
    }

    /**
     * The file part of a creator payload: values.attachments becomes its canonical keep/new form, so the command hash covers
     * the exact bytes; uploads without a file selection are refused. Returns the payload and the inspected input.
     *
     * @return array{0: array, 1: array{keep: list<int>, files: list<array>}}
     */
    private function withFiles(array $payload, mixed $uploads): array
    {
        if (! array_key_exists(VisaFileCandidate::FIELD, $payload['values'])) {
            if ($uploads !== [] && $uploads !== null) {
                throw ValidationException::withMessages([VisaFileCandidate::FIELD => [__('visa_change.not_selected')]]);
            }

            return [$payload, ['keep' => [], 'files' => []]];
        }
        $input = $this->files->input($payload['values'][VisaFileCandidate::FIELD], $uploads);
        $payload['values'][VisaFileCandidate::FIELD] = $this->files->canonical($input);

        return [$payload, $input];
    }

    /** @return list<string> $fields in self::FIELDS order, with the refund pair added when the status is among them */
    public static function withRefund(array $fields): array
    {
        $fields = in_array('status', $fields, true) ? [...$fields, ...VisaVersionChange::REFUND] : $fields;

        return array_values(array_intersect(self::FIELDS, $fields));
    }

    /** @return list<string> the self::EMPLOYEE_FIELDS among $fields in self::FIELDS order; a supplier opens both forms, a status its refund pair */
    public static function forEmployee(array $fields): array
    {
        $fields = array_intersect($fields, self::EMPLOYEE_FIELDS);
        if (! in_array('status', $fields, true)) {
            $fields = array_diff($fields, VisaVersionChange::REFUND);
        }

        return self::withRefund(array_intersect($fields, self::SUPPLIER) !== [] ? [...$fields, ...self::SUPPLIER] : $fields);
    }

    /** @return list<string> all fields explicitly returned by the head, with coupled supplier and status fields. */
    public static function forCorrection(array $fields): array
    {
        $fields = array_intersect($fields, self::FIELDS);

        return self::withRefund(array_intersect($fields, self::SUPPLIER) !== [] ? [...$fields, ...self::SUPPLIER] : $fields);
    }

    /** S19: a creator payload whose values touch only self::EMPLOYEE_FIELDS, refused before any upload is inspected. */
    private function employeeValues(array $payload): array
    {
        $this->assertEmployeeFields(array_keys($payload['values']), 'visa_change.not_changeable');

        return $payload;
    }

    /** Refuses every field outside self::EMPLOYEE_FIELDS, keyed by $prefix.field. */
    private function assertEmployeeFields(array $fields, string $message, string $prefix = ''): void
    {
        $closed = array_diff($fields, self::EMPLOYEE_FIELDS);
        if (! in_array('status', $fields, true)) {
            $closed = [...$closed, ...array_intersect($fields, VisaVersionChange::REFUND)];
        }
        if ($closed !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_map(fn (string $field): string => $prefix.$field, $closed), [__($message)]));
        }
    }

    /** @return array<string, mixed> the changeable values of a stored snapshot in self::FIELDS order; passports as given */
    private function comparable(array $snapshot, array $passports): array
    {
        return $this->next->comparable($snapshot, $passports);
    }

    /**
     * S14-B3: a change request opened before S14-B, proven by its stored first proposal, whose snapshot has no cash detail key
     * (every later proposal records it). Its old payment edit finishes with method and channel unrecorded; a submitted one is judged in full.
     */
    private function legacyPayment(object $change): bool
    {
        $first = DB::connection('mariadb')->table('visa_change_proposals')->where('change_request_id', $change->id)->where('proposal_number', 1)
            ->value('proposed_snapshot');

        return $first !== null && ! $this->candidate->recordsCashDetail($this->decode($first));
    }

    /** The pending proposal with the retained file snapshot, its note and one review row per changed field. */
    private function insertProposal(object $user, int $changeId, int $number, array $proposal, array $version, ?string $note, string $now): int
    {
        $database = DB::connection('mariadb');
        $id = (int) $database->table('visa_change_proposals')->insertGetId([
            'change_request_id' => $changeId, 'proposal_number' => $number, 'proposed_snapshot' => $this->json($proposal['snapshot']),
            'traveler_passports_snapshot' => $this->json($proposal['passports']), 'attachment_ids_snapshot' => $this->json($proposal['attachments']),
            'employee_note' => $note, 'created_by_user_id' => $user->id, 'created_at' => $now, 'submitted_at' => $now, 'state' => 'pending',
        ]);
        $order = 0;
        foreach ($proposal['changed'] as $field => [$before, $after]) {
            $database->table('visa_review_fields')->insert([
                'entry_round_id' => null, 'proposal_id' => $id, 'field_key' => $field, 'before_value' => $this->json($before),
                'proposed_value' => $this->json($after), 'is_flagged' => 0, 'reviewer_note' => null, 'display_order' => ++$order,
            ]);
        }

        return $id;
    }

    /** D-163/D-254 through the shared VisaFileReadiness rule: the version's approved files are usable. */
    private function assertReady(object $request, array $version): void
    {
        if (! $this->readiness->ready($request, $version['attachments'])) {
            throw ValidationException::withMessages(['attachments' => [__('visa_change.not_ready')]]);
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
            'locked_at' => $row->locked_at, 'snapshot' => $this->decode($row->approved_snapshot),
            'travelers' => $this->decode($row->traveler_passports_snapshot), 'attachments' => $this->decode($row->attachment_ids_snapshot),
        ];
    }

    /** @return list<string> the current traveler passport numbers as entered, in order */
    private function travelers(object $request): array
    {
        return DB::connection('mariadb')->table('visa_travelers')->where('visa_request_id', $request->id)->orderBy('display_order')
            ->pluck('passport_number')->all();
    }

    /** Bounded allowlist: identifiers, proposal, states, versions and field keys only; no notes, reasons or field values. */
    private function audit(object $user, object $request, string $event, int $proposalId, array $after, string $now): void
    {
        $database = DB::connection('mariadb');
        $proposal = $database->table('visa_change_proposals as p')->join('visa_change_requests as c', 'c.id', '=', 'p.change_request_id')
            ->where('p.id', $proposalId)->first(['p.proposal_number', 'p.state as proposal_state', 'c.state as change_state', 'c.base_version']);
        $database->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
            'department_id' => $request->department_id,
            'after_json' => $this->json([
                'public_id' => $request->public_id, 'proposal_number' => (int) $proposal->proposal_number, 'proposal_state' => $proposal->proposal_state,
                'change_state' => $proposal->change_state, 'base_version' => (int) $proposal->base_version,
            ] + $after),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Pure canonical payload: exactly the command's keys (employee_note and currency_only_confirmed optional), positive expected
     * numbers, cleaned note/reason, values and flags in self::FIELDS order. Values are judged later against the stored records.
     *
     * @param  list<string>  $keys
     */
    private function payload(array $payload, array $keys): array
    {
        $unknown = array_diff(array_map('strval', array_keys($payload)), $keys);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, [__('visa_change.unknown_field')]));
        }
        $clean = [];
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;
            $clean[$key] = match ($key) {
                'expected_proposal', 'expected_version' => $this->number($value, $key),
                'values' => $this->selection($value, 'values', fn (mixed $item): mixed => $item),
                'fields' => $this->selection($value, 'fields', fn (mixed $note, string $field): ?string => $this->text($note, "fields.$field", false)),
                'employee_note' => $this->text($value, 'employee_note', false),
                'reason' => $this->text($value, 'reason', true),
                'currency_only_confirmed' => $value === null || is_bool($value) ? $value === true
                    : throw ValidationException::withMessages([$key => [__('visa_change.invalid')]]),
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

        throw ValidationException::withMessages([$field => [__('visa_change.invalid')]]);
    }

    /**
     * A non-empty map keyed by changeable fields, in self::FIELDS order. Attachments and the derived profit are refused explicitly.
     *
     * @param  Closure(mixed, string): mixed  $item
     */
    private function selection(mixed $value, string $name, Closure $item): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            throw ValidationException::withMessages([$name => [__('visa_change.selection_required')]]);
        }
        $errors = [];
        foreach (array_keys($value) as $field) {
            if (! in_array($field, self::FIELDS, true)) {
                $errors["$name.$field"] = [__(match ($field) {
                    'profit_amount' => 'visa_change.profit_derived',
                    default => 'visa_change.unknown_field',
                })];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $selected = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $value)) {
                $selected[$field] = $item($value[$field], $field);
            }
        }

        return $selected;
    }

    /** Multi-line text cleaned line by line like the request notes; returns null only when optional and empty. */
    private function text(mixed $value, string $field, bool $required): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw ValidationException::withMessages([$field => [__('visa_change.invalid')]]);
        }
        $lines = preg_split('/\r\n|\r|\n/', str_replace("\t", ' ', $value ?? ''));
        foreach ($lines as $line) {
            if (! $this->names->isSafe($line)) {
                throw ValidationException::withMessages([$field => [__('visa_change.invalid')]]);
            }
        }
        $clean = trim(implode("\n", array_map(fn (string $line): string => $this->names->display($line), $lines)), "\n");
        if ($clean === '') {
            return $required ? throw ValidationException::withMessages([$field => [__('visa_change.required')]]) : null;
        }
        if (strlen($clean) > self::TEXT_BYTES) {
            throw ValidationException::withMessages([$field => [__('visa_change.too_long')]]);
        }

        return $clean;
    }
}

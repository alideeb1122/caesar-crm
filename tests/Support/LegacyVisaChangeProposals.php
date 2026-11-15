<?php

namespace Tests\Support;

use App\Visa\EmployeeVisaAccess;
use App\Visa\HeadVisaAccess;
use App\Visa\VisaVersionChange;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * S19 test history: change proposals and head returns recorded before the employee set was narrowed to the supplier and
 * the status (VisaChangeRequests::EMPLOYEE_FIELDS). They are written as the earlier commands wrote them (the shared
 * VisaVersionChange rules, one review row per changed field, the guard and the audit), so the tests can prove that such
 * stored history stays readable, decidable and replayable. Never a production path.
 */
trait LegacyVisaChangeProposals
{
    /** A pending first proposal of any entry fields on the current version, like the pre-S19 propose (file set kept). */
    protected function legacyProposal(Session $employee, string $publicId, array $values, bool $currencyOnlyConfirmed = false, ?string $note = null): void
    {
        app(EmployeeVisaAccess::class)->asEmployee($employee, function (object $user) use ($publicId, $values, $currencyOnlyConfirmed, $note): void {
            $database = DB::connection('mariadb');
            $request = $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first();
            if ($request === null || (int) $request->creator_user_id !== (int) $user->id
                || $database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->exists()) {
                throw new RuntimeException('A legacy proposal needs an own request without an open review.');
            }
            $row = $database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', $request->current_version)->first();
            $snapshot = json_decode($row->approved_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $travelers = json_decode($row->traveler_passports_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $passports = $database->table('visa_travelers')->where('visa_request_id', $request->id)->orderBy('display_order')->pluck('passport_number')->all();
            $rules = app(VisaVersionChange::class);
            $proposal = $rules->apply($snapshot, $passports, ['snapshot' => $snapshot, 'travelers' => $travelers], $values);
            $rules->assertChange($proposal['changed'], $currencyOnlyConfirmed);
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $changeId = (int) $database->table('visa_change_requests')->insertGetId([
                'visa_request_id' => $request->id, 'requested_by_user_id' => $user->id, 'state' => 'awaiting_head',
                'created_at' => $now, 'submitted_at' => $now, 'base_version' => $request->current_version,
            ]);
            $proposalId = (int) $database->table('visa_change_proposals')->insertGetId([
                'change_request_id' => $changeId, 'proposal_number' => 1, 'proposed_snapshot' => $this->legacyJson($proposal['snapshot']),
                'traveler_passports_snapshot' => $this->legacyJson($proposal['passports']), 'attachment_ids_snapshot' => $row->attachment_ids_snapshot,
                'employee_note' => $note, 'created_by_user_id' => $user->id, 'created_at' => $now, 'submitted_at' => $now, 'state' => 'pending',
            ]);
            $order = 0;
            foreach ($proposal['changed'] as $field => [$before, $after]) {
                $database->table('visa_review_fields')->insert([
                    'entry_round_id' => null, 'proposal_id' => $proposalId, 'field_key' => $field, 'before_value' => $this->legacyJson($before),
                    'proposed_value' => $this->legacyJson($after), 'is_flagged' => 0, 'reviewer_note' => null, 'display_order' => ++$order,
                ]);
            }
            $database->table('visa_active_review_guards')->insert([
                'visa_request_id' => $request->id, 'entry_round_id' => null, 'change_request_id' => $changeId, 'created_by_user_id' => $user->id, 'created_at' => $now,
            ]);
            $this->legacyAudit($database, $user, $request, 'visa_change.proposed', 1, 'pending', 'awaiting_head', (int) $request->current_version, [
                'field_keys' => array_keys($proposal['changed']),
            ], $now);
        });
    }

    /** The claiming head's pre-S19 return of fields of the latest pending proposal, including fields the employee can no longer change. */
    protected function legacyReturn(Session $head, string $publicId, string $reason, array $fields): void
    {
        app(HeadVisaAccess::class)->asHead($head, function (object $user) use ($publicId, $reason, $fields): void {
            $database = DB::connection('mariadb');
            $request = $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first();
            $change = $database->table('visa_change_requests')->where('visa_request_id', $request->id)->where('state', 'awaiting_head')->lockForUpdate()->first();
            $proposal = $change === null ? null : $database->table('visa_change_proposals')->where('change_request_id', $change->id)->where('state', 'pending')->first();
            if ($proposal === null || (int) $change->claimed_by_user_id !== (int) $user->id) {
                throw new RuntimeException('A legacy return needs a claimed pending proposal.');
            }
            $rows = $database->table('visa_review_fields')->where('proposal_id', $proposal->id)->get()->keyBy('field_key');
            $order = (int) $rows->max('display_order');
            foreach ($fields as $field => $note) {
                if ($rows->has($field)) {
                    $database->table('visa_review_fields')->where('id', $rows[$field]->id)->update(['is_flagged' => 1, 'reviewer_note' => $note]);
                } else {
                    $value = json_decode($proposal->proposed_snapshot, true, 512, JSON_THROW_ON_ERROR)[$field] ?? null;
                    $database->table('visa_review_fields')->insert([
                        'entry_round_id' => null, 'proposal_id' => $proposal->id, 'field_key' => $field, 'before_value' => $this->legacyJson($value),
                        'proposed_value' => $this->legacyJson($value), 'is_flagged' => 1, 'reviewer_note' => $note, 'display_order' => ++$order,
                    ]);
                }
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $decision = ['state' => 'rejected', 'decided_by_user_id' => $user->id, 'decided_at' => $now, 'decision_reason' => $reason];
            $database->table('visa_change_proposals')->where('id', $proposal->id)->update($decision);
            $database->table('visa_change_requests')->where('id', $change->id)->update($decision + ['claimed_by_user_id' => null, 'claimed_at' => null]);
            $this->legacyAudit($database, $user, $request, 'visa_change.rejected', (int) $proposal->proposal_number, 'rejected', 'rejected', (int) $change->base_version, [
                'claimed_at' => $change->claimed_at, 'field_keys' => array_keys($fields),
            ], $now);
        });
    }

    private function legacyAudit(object $database, object $user, object $request, string $event, int $number, string $proposalState, string $changeState, int $base, array $after, string $now): void
    {
        $database->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
            'department_id' => $request->department_id,
            'after_json' => $this->legacyJson(['public_id' => $request->public_id, 'proposal_number' => $number, 'proposal_state' => $proposalState,
                'change_state' => $changeState, 'base_version' => $base] + $after),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function legacyJson(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

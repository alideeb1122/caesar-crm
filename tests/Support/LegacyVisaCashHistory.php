<?php

namespace Tests\Support;

use App\Identity\UserSessionRows;
use App\Visa\HeadVisaAccess;
use App\Visa\VisaRequestInput;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Visa rows as they were stored before S14-B. Migration 000072 adds cash_method and cash_channel as NULL and backfills nothing,
 * and S14-B changed nothing else these commands store: VisaRequestInput::FIELDS gained the two keys, so every snapshot and review
 * written since carries them. A history written by the real commands minus the two keys is therefore the old shape; reviews the
 * current commands refuse to open (part of the payment group) are written row by row as the old commands wrote them.
 */
trait LegacyVisaCashHistory
{
    private const LEGACY_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** The request row without cash detail and every approved or proposed snapshot of it without either key. */
    protected function legacyCashShape(int $requestId): void
    {
        $database = DB::connection('mariadb');
        $strip = fn (string $json): string => json_encode(array_diff_key(json_decode($json, true, 512, JSON_THROW_ON_ERROR), ['cash_method' => 0, 'cash_channel' => 0]), self::LEGACY_FLAGS);
        $database->table('visa_requests')->where('id', $requestId)->update(['cash_method' => null, 'cash_channel' => null]);
        foreach ($database->table('visa_request_versions')->where('visa_request_id', $requestId)->get(['id', 'approved_snapshot']) as $row) {
            $database->table('visa_request_versions')->where('id', $row->id)->update(['approved_snapshot' => $strip($row->approved_snapshot)]);
        }
        $proposals = $database->table('visa_change_proposals')->whereIn('change_request_id', $database->table('visa_change_requests')->where('visa_request_id', $requestId)->select('id'));
        foreach ($proposals->get(['id', 'proposed_snapshot']) as $row) {
            if ($database->table('visa_review_fields')->where('proposal_id', $row->id)->whereIn('field_key', ['cash_method', 'cash_channel'])->exists()) {
                throw new RuntimeException('A proposal that changed the cash detail has no pre-S14-B shape.');
            }
            $database->table('visa_change_proposals')->where('id', $row->id)->update(['proposed_snapshot' => $strip($row->proposed_snapshot)]);
        }
    }

    /**
     * The rows the pre-S14-B return wrote for a selection with part of the payment group: the round on the current version, one
     * flagged field per selected key with its approved value, the guard, the audit row and the completed ledger entry whose hash
     * is the same canonical payload, so the command replays it. $fields must be canonical (FIELDS order, cleaned notes).
     *
     * @param  array<string, ?string>  $fields
     */
    protected function legacyEntryReturn(Session $head, string $publicId, string $key, string $reason, array $fields): void
    {
        app(HeadVisaAccess::class)->asHead($head, function (object $user) use ($publicId, $key, $reason, $fields): void {
            $database = DB::connection('mariadb');
            $request = $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first();
            $snapshot = json_decode($database->table('visa_request_versions')->where('visa_request_id', $request->id)
                ->where('version_number', $request->current_version)->value('approved_snapshot'), true, 512, JSON_THROW_ON_ERROR);
            $scalar = array_diff(VisaRequestInput::FIELDS, ['cash_method', 'cash_channel', 'passports']);
            if (array_key_exists('cash_method', $snapshot) || array_diff(array_keys($fields), $scalar) !== []
                || $database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->exists()) {
                throw new RuntimeException('A legacy entry return needs a pre-S14-B, unguarded version and existing scalar fields.');
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $roundId = (int) $database->table('visa_entry_correction_rounds')->insertGetId([
                'visa_request_id' => $request->id,
                'round_number' => 1 + (int) $database->table('visa_entry_correction_rounds')->where('visa_request_id', $request->id)->max('round_number'),
                'state' => 'awaiting_employee', 'returned_by_user_id' => $user->id, 'return_reason' => $reason, 'returned_at' => $now,
                'base_version' => $request->current_version,
            ]);
            $order = 0;
            foreach ($fields as $field => $note) {
                $database->table('visa_review_fields')->insert([
                    'entry_round_id' => $roundId, 'proposal_id' => null, 'field_key' => $field, 'before_value' => json_encode($snapshot[$field], self::LEGACY_FLAGS),
                    'proposed_value' => null, 'is_flagged' => 1, 'reviewer_note' => $note, 'display_order' => ++$order,
                ]);
            }
            $database->table('visa_active_review_guards')->insert([
                'visa_request_id' => $request->id, 'entry_round_id' => $roundId, 'change_request_id' => null, 'created_by_user_id' => $user->id, 'created_at' => $now,
            ]);
            $database->table('audit_events')->insert([
                'event_type' => 'visa_entry.returned', 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
                'department_id' => $request->department_id,
                'after_json' => json_encode(['public_id' => $request->public_id, 'round_number' => (int) $database->table('visa_entry_correction_rounds')->where('id', $roundId)->value('round_number'),
                    'round_state' => 'awaiting_employee', 'base_version' => (int) $request->current_version, 'field_keys' => array_keys($fields)], self::LEGACY_FLAGS),
                'result' => 'success', 'occurred_at' => $now,
            ]);
            $payload = ['expected_version' => (int) $request->current_version, 'reason' => $reason, 'fields' => $fields];
            $database->table('command_attempts')->insert([
                'actor_user_id' => $user->id, 'command_type' => 'visa_entry.return', 'scope_key' => 'visa_request:'.$request->id, 'idempotency_key' => $key,
                'payload_hash' => app(UserSessionRows::class)->digest('caesar:command:visa_entry.return:v1', json_encode(['public_id' => $request->public_id, 'payload' => $payload], self::LEGACY_FLAGS)),
                'state' => 'completed', 'result_kind' => 'visa_entry_returned', 'result_id' => $roundId, 'created_at' => $now, 'completed_at' => $now,
            ]);
        });
    }

    /**
     * The rows the pre-S14-B rejection of a claimed proposal wrote when flagging only fields the proposal changed: those rows
     * flagged with their notes, the proposal and change request decided and unclaimed, and the audit row. No ledger row is
     * written; nothing replays it.
     *
     * @param  array<string, ?string>  $fields
     */
    protected function legacyChangeRejection(Session $head, string $publicId, string $reason, array $fields): void
    {
        app(HeadVisaAccess::class)->asHead($head, function (object $user) use ($publicId, $reason, $fields): void {
            $database = DB::connection('mariadb');
            $request = $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first();
            $change = $database->table('visa_change_requests')->where('visa_request_id', $request->id)->where('state', 'awaiting_head')->lockForUpdate()->first();
            $proposal = $change === null ? null : $database->table('visa_change_proposals')->where('change_request_id', $change->id)->where('state', 'pending')->first();
            $rows = $proposal === null ? collect() : $database->table('visa_review_fields')->where('proposal_id', $proposal->id)->get()->keyBy('field_key');
            if ($proposal === null || (int) $change->claimed_by_user_id !== (int) $user->id || array_diff(array_keys($fields), $rows->keys()->all()) !== []
                || array_key_exists('cash_method', json_decode($proposal->proposed_snapshot, true, 512, JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('A legacy change rejection needs a claimed pre-S14-B proposal and only fields it changed.');
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            foreach ($fields as $field => $note) {
                $database->table('visa_review_fields')->where('id', $rows[$field]->id)->update(['is_flagged' => 1, 'reviewer_note' => $note]);
            }
            $decision = ['state' => 'rejected', 'decided_by_user_id' => $user->id, 'decided_at' => $now, 'decision_reason' => $reason];
            $database->table('visa_change_proposals')->where('id', $proposal->id)->update($decision);
            $database->table('visa_change_requests')->where('id', $change->id)->update($decision + ['claimed_by_user_id' => null, 'claimed_at' => null]);
            $database->table('audit_events')->insert([
                'event_type' => 'visa_change.rejected', 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
                'department_id' => $request->department_id,
                'after_json' => json_encode(['public_id' => $request->public_id, 'proposal_number' => (int) $proposal->proposal_number, 'proposal_state' => 'rejected',
                    'change_state' => 'rejected', 'base_version' => (int) $change->base_version, 'claimed_at' => $change->claimed_at, 'field_keys' => array_keys($fields)], self::LEGACY_FLAGS),
                'result' => 'success', 'occurred_at' => $now,
            ]);
        });
    }
}

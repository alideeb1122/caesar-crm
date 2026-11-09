<?php

namespace Tests\Support;

use App\Finance\FinanceNotifications;
use App\Identity\UserSessionRows;
use App\Visa\HeadVisaAccess;
use App\Visa\VisaFileReadiness;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The rows a head's D-255 initial approval wrote before S14 retired the command: one transaction under HeadVisaAccess with the
 * request row lock, a completed visa_request.initial_approval ledger entry (the same canonical payload hash, so the retired
 * command still replays it), the current version locked as approved now, the request notice through the unchanged
 * FinanceNotifications::request producer, and the same audit row. Tests use it to stand for real historical records; it
 * refuses the shapes the command refused instead of writing an impossible history.
 */
trait LegacyVisaInitialApproval
{
    /** @return array{public_id: string, version: int, finance_notification_id: int, replayed: bool} */
    protected function legacyInitialApproval(Session $session, string $publicId, string $key, int $version = 1): array
    {
        return app(HeadVisaAccess::class)->asHead($session, function (object $user) use ($publicId, $key, $version): array {
            $database = DB::connection('mariadb');
            $request = $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first();
            $row = $request === null ? null : $database->table('visa_request_versions')->where('visa_request_id', $request->id)
                ->where('version_number', $version)->lockForUpdate()->first(['attachment_ids_snapshot', 'locked_at']);
            if ($request === null || (int) $request->department_id !== (int) $user->current_department_id || (int) $request->current_version !== $version
                || $row === null || $request->status !== 'submitted' || $row->locked_at !== null
                || $database->table('visa_active_review_guards')->where('visa_request_id', $request->id)->exists()
                || ! app(VisaFileReadiness::class)->ready($request, json_decode($row->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('A legacy initial approval needs a ready, unlocked, unguarded submitted current version.');
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $hash = app(UserSessionRows::class)->digest('caesar:command:visa_request.initial_approval:v1', json_encode(
                ['public_id' => $request->public_id, 'payload' => ['expected_version' => $version]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $commandId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $user->id, 'command_type' => 'visa_request.initial_approval', 'scope_key' => 'visa_request:'.$request->id,
                'idempotency_key' => $key, 'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            $database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', $version)
                ->update(['approved_by_user_id' => $user->id, 'approved_at' => $now, 'locked_at' => $now]);
            $notification = app(FinanceNotifications::class)->request($request, $version, $user, $now);
            $database->table('audit_events')->insert([
                'event_type' => 'visa_request.initially_approved', 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
                'department_id' => $request->department_id,
                'after_json' => json_encode(['public_id' => $request->public_id, 'version' => $version, 'locked' => true,
                    'finance_notification_id' => $notification], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'result' => 'success', 'occurred_at' => $now,
            ]);
            $database->table('command_attempts')->where('id', $commandId)->update([
                'state' => 'completed', 'result_kind' => 'finance_notification', 'result_id' => $notification, 'completed_at' => $now,
            ]);

            return ['public_id' => $request->public_id, 'version' => $version, 'finance_notification_id' => $notification, 'replayed' => false];
        });
    }
}

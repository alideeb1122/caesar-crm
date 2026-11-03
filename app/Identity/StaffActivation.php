<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StaffActivation
{
    public function __construct(
        private readonly StaffFirstLogin $setup,
        private readonly EligibilityHistory $eligibility,
    ) {}

    public function activate(Session $session): void
    {
        $id = $this->setup->current($session)->id;
        $eligible = $this->setup->pendingStaff()->where('users.id', $id);
        $database = DB::connection('mariadb');
        $database->transaction(function () use ($session, $eligible, $database): void {
            // The eligibility activation row is always locked before the user row (ATT5 lock contract).
            $activatedAt = $this->eligibility->activatedAt();
            $user = (clone $eligible)->lockForUpdate()->first();
            if ($user === null) {
                $this->setup->forget($session);
                throw ValidationException::withMessages(['staff_first_login' => __('staff_first_login.reauthenticate')]);
            }
            if ((int) $user->must_change_password !== 0 || $user->password_changed_at === null
                || $user->recovery_email === null || $user->recovery_email_verified_at === null) {
                throw ValidationException::withMessages(['activation' => __('staff_first_login.activation_requirements')]);
            }
            // A lock may wait: recheck the original restricted proof at the write boundary.
            $this->setup->assertProof($session, $user);
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if ($database->table('users')->where('id', $user->id)->where('status', 'pending_first_login')
                ->update(['status' => 'active', 'updated_at' => $now]) !== 1) {
                throw ValidationException::withMessages(['activation' => __('staff_first_login.reauthenticate')]);
            }
            $database->table('user_status_changes')->insert([
                'user_id' => $user->id, 'from_status' => 'pending_first_login', 'to_status' => 'active',
                'changed_by_user_id' => $user->id, 'effective_at' => $now, 'created_at' => $now,
            ]);
            $auditId = (int) $database->table('audit_events')->insertGetId([
                'event_type' => 'user.activated', 'actor_user_id' => $user->id,
                'actor_role_id' => $user->current_role_id, 'actor_department_id' => $user->current_department_id,
                'subject_type' => 'user', 'subject_id' => $user->id, 'department_id' => $user->current_department_id,
                'before_json' => '{"status":"pending_first_login"}', 'after_json' => '{"status":"active"}',
                'result' => 'success', 'occurred_at' => $now,
            ]);
            $this->eligibility->recordUser((int) $user->id, (int) $user->current_role_id,
                $user->current_department_id === null ? null : (int) $user->current_department_id, 'active', 'account_activated', $auditId, $now, $activatedAt);
        }, 3);
        // Never destroy the retry proof on a persistence failure, and never grant a login here.
        $this->setup->forget($session);
    }
}

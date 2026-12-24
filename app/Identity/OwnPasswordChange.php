<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

/**
 * The signed-in user's own password only (D-062): the account always comes from the server-side session, never from input.
 * A committed change ends every session including the current one (D-133), so the user signs in again.
 */
final class OwnPasswordChange
{
    public const STAFF = 'staff';

    public const OWNER = 'owner';

    public const NOTICE_EVENT = 'identity.password_change_notice';

    public function __construct(
        private readonly OwnerSessions $owners,
        private readonly StaffSessions $staff,
        private readonly FirstOwnerCredentials $ownerCredentials,
        private readonly PasswordCredentials $credentials,
        private readonly PasswordChangeRevocations $revocations,
    ) {}

    public function change(Session $session, string $space, #[SensitiveParameter] string $current, #[SensitiveParameter] string $password): void
    {
        $sessions = $this->sessions($space);
        $user = $sessions->current($session);
        // Counts failures and locks exactly as sign-in does (D-234).
        $verified = $space === self::OWNER
            ? $this->ownerCredentials->verifyActive($user->account_code, $current)
            : $this->credentials->verify($this->staff->staff(), $user->account_code, $current);
        if ($verified !== (int) $user->id) {
            throw ValidationException::withMessages(['credentials' => __('credentials.rejected')]);
        }
        // Policy and hashing (including the external breach check) run before any lock is taken.
        if (hash_equals($current, $password)) {
            throw ValidationException::withMessages(['password' => __('password_recovery.different')]);
        }
        (new PermanentPassword)->validate('password', $password, function (string $message): void {
            throw ValidationException::withMessages(['password' => $message]);
        });
        $newHash = Hash::make($password);

        // After the user-lock wait, the session stamp rejects any changed password, role, email, status or session.
        $sessions->transactionAsCurrent($session, function (object $locked) use ($newHash): void {
            $database = DB::connection('mariadb');
            // SQL's UTC_TIMESTAMP is fixed at statement start, before a possible lock wait.
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if ($database->table('users')->where('id', $locked->id)->where('password_hash', $locked->password_hash)->update([
                'password_hash' => $newHash, 'password_changed_at' => $now,
                'failed_login_attempts' => 0, 'locked_until' => null, 'updated_at' => $now,
            ]) !== 1) {
                throw new RuntimeException('own_password_change_lost_lock');
            }
            $revoked = $this->revocations->sessions($locked, $now, 'password_changed');
            $requests = $this->revocations->resetRequests($locked, $now);
            $auditId = $database->table('audit_events')->insertGetId([
                'event_type' => 'user.password_changed', 'actor_user_id' => $locked->id, 'actor_role_id' => $locked->current_role_id,
                'actor_department_id' => $locked->current_department_id, 'subject_type' => 'user', 'subject_id' => $locked->id,
                'department_id' => $locked->current_department_id,
                'after_json' => json_encode(['password_changed' => true, 'sessions_revoked' => $revoked, 'reset_tokens_revoked' => $requests], JSON_THROW_ON_ERROR),
                'result' => 'success', 'occurred_at' => $now,
            ]);
            // Queued in the same commit and sent later, so a mail failure never undoes or blocks the change.
            $database->table('outbox_events')->insert([
                'event_key' => self::NOTICE_EVENT.':'.$auditId, 'event_type' => self::NOTICE_EVENT,
                'aggregate_kind' => 'audit_event', 'aggregate_id' => $auditId, 'payload_ref' => 'audit_events:'.$auditId,
                'state' => 'queued', 'available_at' => $now, 'created_at' => $now,
            ]);
        });
        $session->invalidate();
        $session->regenerateToken();
    }

    private function sessions(string $space): OwnerSessions|StaffSessions
    {
        return match ($space) {
            self::OWNER => $this->owners,
            self::STAFF => $this->staff,
        };
    }
}

<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Reset link consumption: never issues a session. A staff link needs nothing else (D-241); an Owner link also spends
 * an unused code of the newest backup set in the same transaction (D-247). The link's authenticated purpose decides.
 */
final class PasswordResetConsumption
{
    public const NOTICE_EVENT = 'identity.staff_password_reset_notice';

    public const OWNER_NOTICE_EVENT = 'identity.owner_password_reset_notice';

    public function __construct(
        private readonly PasswordResetSubjects $subjects,
        private readonly PasswordResetToken $tokens,
        private readonly OwnerRecoveryCodeUsage $codes,
    ) {}

    public function consume(#[SensitiveParameter] string $token, #[SensitiveParameter] string $password, #[SensitiveParameter] ?string $recoveryCode = null): void
    {
        $database = DB::connection('mariadb');
        $hash = $this->tokens->hash($token);
        $purpose = $hash === null ? null : $this->tokens->purpose($token);
        $eligible = $purpose === null ? null : $this->subjects->eligible($purpose);
        $request = $eligible === null ? null : $database->table('password_reset_tokens')->where('token_hash', $hash)
            ->whereNull('used_at')->whereNull('revoked_at')->whereRaw('expires_at > UTC_TIMESTAMP(6)')->first();
        $before = $request === null ? null : (clone $eligible)->where('users.id', $request->user_id)->first();
        if ($before === null || $this->emailChangePending((int) $before->id)
            || ! $this->tokens->matches($token, $purpose, $this->subjects->fingerprint($purpose, $before))) {
            $this->reject();
        }
        $codeHash = null;
        if ($purpose === PasswordResetSubjects::OWNER) {
            // Only reached with a valid Owner link, so the extra factor reveals nothing to someone without the email.
            $codeHash = $recoveryCode === null ? null : $this->codes->hash($recoveryCode);
            if ($codeHash === null || ! $this->codes->usable((int) $before->id, $codeHash)) {
                $this->rejectCode();
            }
        }
        // Policy and hashing (including the external breach check) run before any lock is taken.
        if (Hash::check($password, $before->password_hash)) {
            throw ValidationException::withMessages(['password' => __('password_recovery.different')]);
        }
        (new PermanentPassword)->validate('password', $password, function (string $message): void {
            throw ValidationException::withMessages(['password' => $message]);
        });
        $newHash = Hash::make($password);

        $changed = $database->transaction(function () use ($database, $eligible, $purpose, $request, $before, $hash, $newHash, $codeHash): bool {
            $database->table('users')->where('id', $before->id)->lockForUpdate()->first();
            $user = (clone $eligible)->where('users.id', $before->id)->lockForUpdate()->first();
            $current = $database->table('password_reset_tokens')->where('id', $request->id)->lockForUpdate()->first();
            // SQL's UTC_TIMESTAMP is fixed at statement start, before a possible lock wait.
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if ($user === null || $this->emailChangePending((int) $user->id)
                || ! hash_equals($this->subjects->fingerprint($purpose, $before), $this->subjects->fingerprint($purpose, $user))
                || $current === null || (int) $current->user_id !== (int) $user->id || $current->token_hash !== $hash
                || $current->used_at !== null || $current->revoked_at !== null || $current->expires_at <= $now) {
                return false;
            }
            if ($database->table('password_reset_tokens')->where('id', $current->id)->where('token_hash', $hash)
                ->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', $now)->update(['used_at' => $now]) !== 1
                || ($codeHash !== null && ! $this->codes->consumeLocked((int) $user->id, $codeHash, $now))
                || $database->table('users')->where('id', $user->id)->where('password_hash', $user->password_hash)->update([
                    'password_hash' => $newHash, 'password_changed_at' => $now, 'must_change_password' => 0,
                    'temporary_password_expires_at' => null, 'failed_login_attempts' => 0, 'locked_until' => null, 'updated_at' => $now,
                ]) !== 1) {
                // Throwing rolls back a partial write instead of committing a used token or code without a new password.
                $this->reject();
            }
            $sessions = $this->revokeSessions($user, $now);
            $requests = $this->revokeOtherRequests($user, (int) $current->id, $now);
            $after = ['password_changed' => true, 'sessions_revoked' => $sessions, 'reset_tokens_revoked' => $requests];
            $this->audit($user, $now, ['type' => 'user.password_reset', 'subject_type' => 'user', 'subject_id' => (int) $user->id,
                'after' => $codeHash === null ? $after : $after + ['recovery_code_used' => true]]);
            $notice = PasswordResetSubjects::noticeEvent($purpose);
            $database->table('outbox_events')->insert([
                'event_key' => $notice.':'.$current->id,
                'event_type' => $notice, 'aggregate_kind' => 'password_reset_token',
                'aggregate_id' => $current->id, 'payload_ref' => 'password_reset_tokens:'.$current->id,
                'state' => 'queued', 'available_at' => $now, 'created_at' => $now,
            ]);

            return true;
        }, 3);
        if (! $changed) {
            $this->reject();
        }
    }

    private function emailChangePending(int $userId): bool
    {
        return DB::connection('mariadb')->table('recovery_email_changes')->where('user_id', $userId)
            ->whereNull('verified_at')->whereNull('cancelled_at')->exists();
    }

    /** Every unrevoked row, including expired history, so no older session row can ever be revived. Caller holds the user lock. */
    private function revokeSessions(object $user, string $now): int
    {
        $database = DB::connection('mariadb');
        $sessions = $database->table('user_sessions')->where('user_id', $user->id)->whereNull('revoked_at')
            ->orderBy('id')->lockForUpdate()->pluck('id');
        foreach ($sessions as $sessionId) {
            $database->table('user_sessions')->where('id', $sessionId)->update([
                'revoked_at' => $now, 'revoked_by_user_id' => $user->id, 'revocation_reason' => 'password_reset',
            ]);
            $this->audit($user, $now, ['type' => 'session.revoked', 'subject_type' => 'session', 'subject_id' => (int) $sessionId,
                'after' => ['issued' => false, 'revoked' => true]]);
        }

        return $sessions->count();
    }

    /** Unused requests other than the consumed one; used history stays as is. Caller holds the user lock. */
    private function revokeOtherRequests(object $user, int $usedId, string $now): int
    {
        $database = DB::connection('mariadb');
        $others = $database->table('password_reset_tokens')->where('user_id', $user->id)->where('id', '!=', $usedId)
            ->whereNull('used_at')->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->pluck('id');
        if ($others->isNotEmpty()) {
            $database->table('password_reset_tokens')->whereIn('id', $others)->update(['revoked_at' => $now]);
            PasswordResetRequests::cancelQueued($others, $now);
        }

        return $others->count();
    }

    /** @param array{type: string, subject_type: 'user'|'session', subject_id: int, after: array<string, bool|int>} $event */
    private function audit(object $user, string $now, array $event): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event['type'], 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => $event['subject_type'], 'subject_id' => $event['subject_id'],
            'department_id' => $event['subject_type'] === 'user' ? $user->current_department_id : null,
            'after_json' => json_encode($event['after'], JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['password_recovery' => __('password_recovery.rejected')]);
    }

    private function rejectCode(): never
    {
        throw ValidationException::withMessages(['recovery_code' => __('password_recovery.code_rejected')]);
    }
}

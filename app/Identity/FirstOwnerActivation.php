<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FirstOwnerActivation
{
    public function __construct(private readonly FirstOwnerOnboarding $onboarding) {}

    public function activate(Session $session): void
    {
        $id = $this->onboarding->ownerId($session);
        // Build before starting the transaction: onboarding guards against nested transactions.
        $owners = $this->onboarding->pendingOwner()->where('users.id', $id);
        $database = DB::connection('mariadb');
        $database->transaction(fn () => $this->activateLocked($session, clone $owners, $database), 3);
        // A persistence failure must leave the restricted proof available for an explicit retry.
        $this->onboarding->forget($session);
    }

    private function activateLocked(Session $session, Builder $owners, ConnectionInterface $database): void
    {
        $owner = $owners->lockForUpdate()->first();
        if ($owner === null) {
            $this->onboarding->forget($session);
            $this->reject();
        }
        $this->assertPreparedOwner($owner);
        $this->assertPreparedTotp($database, (int) $owner->id);
        // Both locks may wait; the original proof must still be valid at the write boundary.
        $this->onboarding->assertProof($session, $owner);
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->writeStatusHistory($database, $owner, $now);
        $this->writeAudit($database, $owner, $now);
    }

    private function assertPreparedOwner(object $owner): void
    {
        if ((int) $owner->must_change_password !== 0 || $owner->password_changed_at === null
            || $owner->recovery_email === null || $owner->recovery_email_verified_at === null) {
            $this->reject();
        }
    }

    private function assertPreparedTotp(ConnectionInterface $database, int $ownerId): void
    {
        $credential = $database->table('user_totp_credentials')->where('user_id', $ownerId)
            ->select('*')->selectRaw('locked_until > UTC_TIMESTAMP(6) AS is_locked')->lockForUpdate()->first();
        if ($credential === null || $credential->confirmed_at === null || $credential->disabled_at !== null
            || $credential->is_locked || $credential->recovery_codes_acknowledged_at === null
            || (int) $credential->recovery_set_version < 1) {
            throw ValidationException::withMessages(['totp' => __('totp.rejected')]);
        }
    }

    private function writeStatusHistory(ConnectionInterface $database, object $owner, string $now): void
    {
        $changed = $database->table('users')->where('id', $owner->id)->where('status', 'pending_first_login')
            ->update(['status' => 'active', 'updated_at' => $now]);
        if ($changed !== 1) {
            $this->reject();
        }
        $database->table('user_status_changes')->insert([
            'user_id' => $owner->id, 'from_status' => 'pending_first_login', 'to_status' => 'active',
            'changed_by_user_id' => $owner->id, 'effective_at' => $now, 'created_at' => $now,
        ]);
    }

    private function writeAudit(ConnectionInterface $database, object $owner, string $now): void
    {
        $database->table('audit_events')->insert([
            'event_type' => 'user.activated', 'actor_user_id' => $owner->id,
            'actor_role_id' => $owner->current_role_id, 'actor_department_id' => $owner->current_department_id,
            'subject_type' => 'user', 'subject_id' => $owner->id, 'department_id' => null,
            'result' => 'success', 'occurred_at' => $now,
            'before_json' => json_encode(['status' => 'pending_first_login'], JSON_THROW_ON_ERROR),
            'after_json' => json_encode(['status' => 'active'], JSON_THROW_ON_ERROR),
        ]);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['onboarding' => __('onboarding.reauthenticate')]);
    }
}

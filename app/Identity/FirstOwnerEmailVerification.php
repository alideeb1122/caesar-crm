<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class FirstOwnerEmailVerification
{
    public function __construct(private readonly FirstOwnerOnboarding $onboarding) {}

    public function request(Session $session): void
    {
        $ownerId = $this->onboarding->ownerId($session);
        $owners = $this->onboarding->pendingOwner()->where('users.id', $ownerId);
        DB::connection('mariadb')->transaction(function () use ($session, $owners): void {
            $owner = $this->lockedOwner($session, clone $owners);
            $this->assertRequestLimit((int) $owner->id);
            $this->cancelPrevious((int) $owner->id);
            $this->onboarding->assertProof($session, $owner);
            $challengeId = DB::connection('mariadb')->table('recovery_email_changes')->insertGetId([
                'user_id' => $owner->id, 'old_email' => null, 'pending_email' => $owner->recovery_email,
                'requested_by_user_id' => $owner->id, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            DB::connection('mariadb')->table('outbox_events')->insert([
                'event_key' => 'identity.recovery_email_verification:'.$challengeId,
                'event_type' => 'identity.recovery_email_verification', 'aggregate_kind' => 'recovery_email_change',
                'aggregate_id' => $challengeId, 'payload_ref' => 'recovery_email_changes:'.$challengeId,
                'state' => 'queued', 'available_at' => DB::raw('UTC_TIMESTAMP(6)'), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        }, 3);
    }

    public function consume(Session $session, #[SensitiveParameter] string $token): void
    {
        $ownerId = $this->onboarding->ownerId($session);
        $owners = $this->onboarding->pendingOwner()->where('users.id', $ownerId);
        $tokenHash = hash('sha256', $token);
        $before = DB::connection('mariadb')->transaction(function () use ($session, $owners, $tokenHash): object {
            $owner = $this->lockedOwner($session, clone $owners);
            $challenge = DB::connection('mariadb')->table('recovery_email_changes')
                ->where('user_id', $owner->id)->where('verification_token_hash', $tokenHash)
                ->whereNull('old_email')->whereRaw('BINARY pending_email = BINARY ?', [$owner->recovery_email])
                ->whereNull('verified_at')->whereNull('cancelled_at')->whereRaw('expires_at > UTC_TIMESTAMP(6)')
                ->lockForUpdate()->first();
            if ($challenge === null) {
                $this->reject();
            }
            $this->onboarding->assertProof($session, $owner);
            DB::connection('mariadb')->table('recovery_email_changes')->where('id', $challenge->id)
                ->update(['verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            DB::connection('mariadb')->table('users')->where('id', $owner->id)
                ->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);

            return $owner;
        }, 3);
        $this->onboarding->refreshAfterEmailVerification($session, $before);
    }

    private function lockedOwner(Session $session, Builder $owners): object
    {
        $owner = $owners->lockForUpdate()->first();
        if ($owner === null) {
            $this->onboarding->forget($session);
            $this->reject();
        }
        $this->onboarding->assertProof($session, $owner);
        if (! $this->awaitingVerification($owner)) {
            $this->reject();
        }

        return $owner;
    }

    public function awaitingVerification(object $owner): bool
    {
        return (int) $owner->must_change_password === 0 && $owner->password_changed_at !== null
            && $owner->recovery_email !== null && $owner->recovery_email_verified_at === null;
    }

    private function assertRequestLimit(int $ownerId): void
    {
        // Count cancelled requests too; replacing a link must not bypass the rolling cap.
        $recent = DB::connection('mariadb')->table('recovery_email_changes')->where('user_id', $ownerId)
            ->whereRaw('created_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR');
        if ((clone $recent)->count() >= 5 || (clone $recent)->whereRaw('created_at > UTC_TIMESTAMP(6) - INTERVAL 60 SECOND')->exists()) {
            throw ValidationException::withMessages(['email_verification' => __('email_verification.throttled')]);
        }
    }

    private function cancelPrevious(int $ownerId): void
    {
        $active = DB::connection('mariadb')->table('recovery_email_changes')->where('user_id', $ownerId)
            ->whereNull('verified_at')->whereNull('cancelled_at')->lockForUpdate()->first();
        if ($active === null) {
            return;
        }
        DB::connection('mariadb')->table('recovery_email_changes')->where('id', $active->id)
            ->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        // An in-flight worker must separately recheck the cancelled challenge before mint/send.
        DB::connection('mariadb')->table('outbox_events')->where('event_key', 'identity.recovery_email_verification:'.$active->id)
            ->where('state', 'queued')->update(['state' => 'cancelled', 'completed_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['email_verification' => __('email_verification.rejected')]);
    }
}

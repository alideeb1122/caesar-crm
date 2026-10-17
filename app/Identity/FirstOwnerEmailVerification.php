<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class FirstOwnerEmailVerification
{
    public function __construct(private readonly FirstOwnerOnboarding $onboarding, private readonly RecoveryEmailChallenges $challenges) {}

    public function request(Session $session): void
    {
        $ownerId = $this->onboarding->ownerId($session);
        $owners = $this->onboarding->pendingOwner()->where('users.id', $ownerId);
        DB::connection('mariadb')->transaction(function () use ($session, $owners): void {
            $owner = $this->lockedOwner($session, clone $owners);
            $this->challenges->assertRequestLimit((int) $owner->id);
            $this->challenges->cancelActive((int) $owner->id, 'identity.recovery_email_verification');
            $this->onboarding->assertProof($session, $owner);
            $this->challenges->enqueue($owner, 'identity.recovery_email_verification');
        }, 3);
    }

    public function consume(Session $session, #[SensitiveParameter] string $token): void
    {
        $ownerId = $this->onboarding->ownerId($session);
        $owners = $this->onboarding->pendingOwner()->where('users.id', $ownerId);
        $tokenHash = hash('sha256', $token);
        $before = DB::connection('mariadb')->transaction(function () use ($session, $owners, $tokenHash): object {
            $owner = $this->lockedOwner($session, clone $owners);
            $challenge = $this->challenges->lockUsable((int) $owner->id, $owner->recovery_email, $tokenHash);
            if ($challenge === null) {
                $this->reject();
            }
            $this->onboarding->assertProof($session, $owner);
            $this->challenges->markVerified((int) $challenge->id, (int) $owner->id);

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
        return $this->challenges->awaitingVerification($owner);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['email_verification' => __('email_verification.rejected')]);
    }
}

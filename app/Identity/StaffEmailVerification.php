<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class StaffEmailVerification
{
    public const EVENT = 'identity.staff_recovery_email_verification';

    public function __construct(private readonly StaffFirstLogin $setup, private readonly RecoveryEmailChallenges $challenges) {}

    public function request(Session $session): void
    {
        $users = $this->setup->pendingStaff()->where('users.id', $this->setup->current($session)->id);
        DB::connection('mariadb')->transaction(function () use ($session, $users): void {
            $user = $this->lockedUser($session, clone $users);
            $this->challenges->assertRequestLimit((int) $user->id);
            $this->challenges->cancelActive((int) $user->id, self::EVENT);
            $this->setup->assertProof($session, $user);
            $this->challenges->enqueue($user, self::EVENT);
        }, 3);
    }

    public function consume(Session $session, #[SensitiveParameter] string $token): void
    {
        $users = $this->setup->pendingStaff()->where('users.id', $this->setup->current($session)->id);
        $tokenHash = hash('sha256', $token);
        $before = DB::connection('mariadb')->transaction(function () use ($session, $users, $tokenHash): object {
            $user = $this->lockedUser($session, clone $users);
            $challenge = $this->challenges->lockUsable((int) $user->id, $user->recovery_email, $tokenHash);
            if ($challenge === null || ! $this->staffEventExists((int) $challenge->id)) {
                $this->reject();
            }
            $this->setup->assertProof($session, $user);
            $this->challenges->markVerified((int) $challenge->id, (int) $user->id);

            return $user;
        }, 3);
        $this->setup->refreshAfterEmailVerification($session, $before);
    }

    private function lockedUser(Session $session, Builder $users): object
    {
        $user = $users->lockForUpdate()->first();
        if ($user === null) {
            $this->setup->forget($session);
            $this->reject();
        }
        $this->setup->assertProof($session, $user);
        if (! $this->challenges->awaitingVerification($user)) {
            $this->reject();
        }

        return $user;
    }

    private function staffEventExists(int $challengeId): bool
    {
        return DB::connection('mariadb')->table('outbox_events')
            ->where('event_type', self::EVENT)->where('event_key', self::EVENT.':'.$challengeId)
            ->where('aggregate_kind', 'recovery_email_change')->where('aggregate_id', $challengeId)
            ->where('payload_ref', 'recovery_email_changes:'.$challengeId)->exists();
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['email_verification' => __('email_verification.rejected')]);
    }
}

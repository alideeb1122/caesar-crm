<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Throwable;

/** One SMTP attempt per challenge; an uncertain outcome is never retried. */
final class FirstOwnerEmailDelivery
{
    private const EVENT = 'identity.recovery_email_verification';

    private const LEASE_SECONDS = 300;

    public function __construct(
        private readonly FirstOwnerOnboarding $onboarding,
        private readonly FirstOwnerEmailVerification $verification,
    ) {}

    /** @return array{completed: int, cancelled: int, unknown: int} */
    public function deliverDue(int $limit = 10): array
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('email_delivery_invalid_context');
        }
        $mailer = $this->mailer();
        $origin = (string) config('app.url');
        $parts = parse_url($origin);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new RuntimeException('email_delivery_origin_invalid');
        }
        $owners = $this->onboarding->pendingOwner(); // Build outside the domain transaction.
        $ids = $database->table('outbox_events')->where('event_type', self::EVENT)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $queued) => $queued->where('state', 'queued')->whereRaw('available_at <= UTC_TIMESTAMP(6)'))
                ->orWhere(fn (Builder $expired) => $expired->where('state', 'processing')->whereRaw('locked_until <= UTC_TIMESTAMP(6)')))
            ->orderBy('id')->limit($limit)->pluck('id');
        $counts = ['completed' => 0, 'cancelled' => 0, 'unknown' => 0];
        foreach ($ids as $id) {
            $claim = $this->claim((int) $id, $owners);
            if ($claim === null) {
                continue;
            }
            if (isset($claim['terminal'])) {
                $counts[$claim['terminal']]++;

                continue;
            }
            if (! $this->confirmBeforeSend($claim, $owners)) {
                if ($this->finalize($claim, 'cancelled', 'ineligible_before_send')) {
                    $counts['cancelled']++;
                }

                continue;
            }
            $state = 'unknown';
            try {
                // HTTP receiver is a future reviewed card; the console command remains hard-disabled.
                $link = rtrim($origin, '/').'/onboarding/email/verify#token='.$claim['token'];
                $body = trans('email_verification.message', ['link' => $link], $claim['locale']);
                $sent = $mailer->raw($body, function (Message $message) use ($claim): void {
                    $message->to($claim['email'])->subject(trans('email_verification.subject', [], $claim['locale']));
                });
                $state = $sent === null ? 'unknown' : 'completed';
            } catch (Throwable) {
                // SMTP may have accepted it: never report exception text, address, link or raw token.
            }
            if ($this->finalize($claim, $state, $state === 'unknown' ? 'smtp_outcome_unknown' : null)) {
                $counts[$state]++;
            }
        }

        return $counts;
    }

    private function mailer(): Mailer
    {
        $timeout = config('mail.mailers.smtp.timeout');
        if (config('mail.default') !== 'smtp' || config('mail.mailers.smtp.transport') !== 'smtp'
            || ! is_int($timeout) || $timeout < 1 || $timeout >= self::LEASE_SECONDS) {
            throw new RuntimeException('email_delivery_transport_not_allowed');
        }
        $mailer = Mail::mailer('smtp');
        $transport = $mailer->getSymfonyTransport();
        if (! $transport instanceof EsmtpTransport || $transport->getStream()->getTimeout() !== (float) $timeout) {
            throw new RuntimeException('email_delivery_transport_not_allowed');
        }

        return $mailer;
    }

    /** Claim and token mint commit together; the token is never reconstructed after a crash. */
    private function claim(int $id, Builder $owners): ?array
    {
        $database = DB::connection('mariadb');
        $event = $database->table('outbox_events')->where('id', $id)->where('event_type', self::EVENT)->first();
        $challenge = $event === null ? null : $database->table('recovery_email_changes')->where('id', $event->aggregate_id)->first();
        if ($challenge === null) {
            return null;
        }

        return $database->transaction(function () use ($database, $id, $challenge, $owners): ?array {
            // Lock the actual user even if ineligible, preserving the request/consume lock order.
            $database->table('users')->where('id', $challenge->user_id)->lockForUpdate()->first();
            $owner = (clone $owners)->where('users.id', $challenge->user_id)->first();
            $current = $database->table('recovery_email_changes')->where('id', $challenge->id)->lockForUpdate()->first();
            $event = $database->table('outbox_events')->where('id', $id)->where('event_type', self::EVENT)
                ->select('*')->selectRaw('locked_until <= UTC_TIMESTAMP(6) AS lease_expired, available_at <= UTC_TIMESTAMP(6) AS is_due')
                ->lockForUpdate()->first();
            if ($event === null || $event->aggregate_id !== $current?->id || $current->user_id !== $challenge->user_id) {
                return null;
            }
            if ($event->state === 'processing' && $event->lease_expired) {
                $database->table('outbox_events')->where('id', $id)->update([
                    'state' => 'unknown', 'locked_until' => null, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'),
                    'last_safe_error_code' => 'lease_expired_after_mint',
                ]);

                return ['terminal' => 'unknown'];
            }
            if ($event->state !== 'queued' || ! $event->is_due) {
                return null;
            }
            if (! $this->eligibleChallenge($owner, $current) || $current->verification_token_hash !== null
                || $event->aggregate_kind !== 'recovery_email_change' || $event->payload_ref !== 'recovery_email_changes:'.$current->id
                || $event->event_key !== self::EVENT.':'.$current->id) {
                $database->table('recovery_email_changes')->where('id', $current->id)->whereNull('verified_at')->whereNull('cancelled_at')
                    ->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                $database->table('outbox_events')->where('id', $id)->update([
                    'state' => 'cancelled', 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'last_safe_error_code' => 'ineligible',
                ]);

                return ['terminal' => 'cancelled'];
            }
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
            $database->table('recovery_email_changes')->where('id', $current->id)->update([
                'verification_token_hash' => $hash, 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND'),
            ]);
            $database->table('outbox_events')->where('id', $id)->update([
                'state' => 'processing', 'attempt_count' => $event->attempt_count + 1,
                'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.self::LEASE_SECONDS.' SECOND'),
            ]);

            return ['id' => $id, 'challenge_id' => $current->id, 'user_id' => $current->user_id,
                'attempt' => $event->attempt_count + 1, 'token' => $token, 'hash' => $hash,
                'email' => $current->pending_email, 'locale' => $owner->preferred_locale];
        }, 3);
    }

    private function eligibleChallenge(?object $owner, object $challenge): bool
    {
        return $owner !== null && $this->verification->awaitingVerification($owner)
            && $challenge->old_email === null && $challenge->verified_at === null && $challenge->cancelled_at === null
            && $challenge->pending_email === $owner->recovery_email;
    }

    private function confirmBeforeSend(#[SensitiveParameter] array $claim, Builder $owners): bool
    {
        $database = DB::connection('mariadb');
        $owner = (clone $owners)->where('users.id', $claim['user_id'])->first();
        $challenge = $database->table('recovery_email_changes')->where('id', $claim['challenge_id'])
            ->where('verification_token_hash', $claim['hash'])->whereRaw('expires_at > UTC_TIMESTAMP(6)')->first();

        return $database->transactionLevel() === 0 && $challenge !== null && $this->eligibleChallenge($owner, $challenge)
            && $database->table('outbox_events')->where('id', $claim['id'])->where('state', 'processing')
                ->where('attempt_count', $claim['attempt'])->whereRaw('locked_until > UTC_TIMESTAMP(6)')->exists();
    }

    private function finalize(#[SensitiveParameter] array $claim, string $state, ?string $code): bool
    {
        return DB::connection('mariadb')->table('outbox_events')->where('id', $claim['id'])
            ->where('state', 'processing')->where('attempt_count', $claim['attempt'])->update([
                'state' => $state, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'locked_until' => null,
                'last_safe_error_code' => $code,
            ]) === 1;
    }
}

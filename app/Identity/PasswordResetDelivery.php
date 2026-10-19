<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** One SMTP attempt per staff or Owner reset request; an uncertain outcome is never retried. */
final class PasswordResetDelivery
{
    private const PATH = '/password/reset';

    private const EVENTS = [PasswordResetRequests::EVENT, PasswordResetRequests::OWNER_EVENT];

    public function __construct(private readonly PasswordResetSubjects $subjects, private readonly PasswordResetToken $tokens, private readonly IdentityEmailTransport $transport) {}

    /** @return array{completed: int, cancelled: int, unknown: int} */
    public function deliverDue(int $limit = 10): array
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('email_delivery_invalid_context');
        }
        $mailer = $this->transport->mailer();
        $origin = $this->transport->origin();
        $ids = $database->table('outbox_events')->whereIn('event_type', self::EVENTS)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $queued) => $queued->where('state', 'queued')->whereRaw('available_at <= UTC_TIMESTAMP(6)'))
                ->orWhere(fn (Builder $expired) => $expired->where('state', 'processing')->whereRaw('locked_until <= UTC_TIMESTAMP(6)')))
            ->orderBy('id')->limit($limit)->pluck('id');
        $counts = ['completed' => 0, 'cancelled' => 0, 'unknown' => 0];
        foreach ($ids as $id) {
            $claim = $this->claim((int) $id);
            if ($claim === null) {
                continue;
            }
            if (isset($claim['terminal'])) {
                $counts[$claim['terminal']]++;

                continue;
            }
            if (! $this->confirmBeforeSend($claim)) {
                if ($this->finalize($claim, 'cancelled', 'ineligible_before_send')) {
                    $counts['cancelled']++;
                }

                continue;
            }
            $state = 'unknown';
            try {
                $link = $origin.self::PATH.'#token='.rawurlencode($claim['token']);
                $body = trans('password_recovery.message', ['link' => $link], $claim['locale']);
                $sent = $mailer->send(['html' => 'mail.identity', 'raw' => $body], [
                    'emailLocale' => $claim['locale'], 'emailKind' => 'reset', 'actionUrl' => $link,
                ], function (Message $message) use ($claim): void {
                    $message->to($claim['email'])->subject(trans('password_recovery.subject', [], $claim['locale']));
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

    /**
     * Mint, 15-minute expiry and lease commit together under user -> token -> event locks; never reconstructed after a crash.
     * The event type alone fixes the subject: a staff event never mints for the Owner, nor the reverse.
     */
    private function claim(int $id): ?array
    {
        $database = DB::connection('mariadb');
        $event = $database->table('outbox_events')->where('id', $id)->whereIn('event_type', self::EVENTS)->first();
        $request = $event === null ? null : $database->table('password_reset_tokens')->where('id', $event->aggregate_id)->first();
        if ($request === null) {
            return null;
        }
        $purpose = PasswordResetSubjects::purposeOfRequest($event->event_type);
        $eligible = $this->subjects->eligible($purpose);

        return $database->transaction(function () use ($database, $eligible, $id, $request, $purpose): ?array {
            // Lock the actual user even if ineligible, preserving the request/consume lock order.
            $database->table('users')->where('id', $request->user_id)->lockForUpdate()->first();
            $user = (clone $eligible)->where('users.id', $request->user_id)->lockForUpdate()->first();
            $current = $database->table('password_reset_tokens')->where('id', $request->id)->lockForUpdate()->first();
            $event = $database->table('outbox_events')->where('id', $id)->where('event_type', PasswordResetSubjects::requestEvent($purpose))
                ->select('*')->selectRaw('locked_until <= UTC_TIMESTAMP(6) AS lease_expired, available_at <= UTC_TIMESTAMP(6) AS is_due')
                ->lockForUpdate()->first();
            if ($event === null || $current === null || (int) $event->aggregate_id !== (int) $current->id || (int) $current->user_id !== (int) $request->user_id) {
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
            if ($user === null || ! $this->usable($current) || $current->token_hash !== null
                || $event->aggregate_kind !== 'password_reset_token' || $event->payload_ref !== 'password_reset_tokens:'.$current->id
                || $event->event_key !== $event->event_type.':'.$current->id) {
                $database->table('password_reset_tokens')->where('id', $current->id)->whereNull('used_at')->whereNull('revoked_at')
                    ->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                $database->table('outbox_events')->where('id', $id)->update([
                    'state' => 'cancelled', 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'last_safe_error_code' => 'ineligible',
                ]);

                return ['terminal' => 'cancelled'];
            }
            $minted = $this->tokens->mint($purpose, $this->subjects->fingerprint($purpose, $user));
            $database->table('password_reset_tokens')->where('id', $current->id)->update([
                'token_hash' => $minted['hash'], 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND'),
            ]);
            $database->table('outbox_events')->where('id', $id)->update([
                'state' => 'processing', 'attempt_count' => $event->attempt_count + 1,
                'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.IdentityEmailTransport::LEASE_SECONDS.' SECOND'),
            ]);

            // Recipient and locale come from the locked eligible user, never from the public request.
            return ['id' => $id, 'purpose' => $purpose, 'request_id' => (int) $current->id, 'user_id' => (int) $current->user_id,
                'attempt' => $event->attempt_count + 1, 'token' => $minted['token'], 'hash' => $minted['hash'],
                'email' => $user->recovery_email, 'locale' => $user->preferred_locale];
        }, 3);
    }

    /** Unused, unrevoked, latest request of a user without a pending email replacement. */
    private function usable(object $request): bool
    {
        $database = DB::connection('mariadb');

        return $request->used_at === null && $request->revoked_at === null
            && ! $database->table('password_reset_tokens')->where('user_id', $request->user_id)->where('id', '>', $request->id)->exists()
            && ! $database->table('recovery_email_changes')->where('user_id', $request->user_id)
                ->whereNull('verified_at')->whereNull('cancelled_at')->exists();
    }

    private function confirmBeforeSend(#[SensitiveParameter] array $claim): bool
    {
        $database = DB::connection('mariadb');
        $user = $this->subjects->eligible($claim['purpose'])->where('users.id', $claim['user_id'])->first();
        $request = $database->table('password_reset_tokens')->where('id', $claim['request_id'])
            ->where('token_hash', $claim['hash'])->whereRaw('expires_at > UTC_TIMESTAMP(6)')->first();

        // The token binding covers the recipient: a changed or unverified email no longer matches.
        return $user !== null && $request !== null && $this->usable($request)
            && $this->tokens->matches($claim['token'], $claim['purpose'], $this->subjects->fingerprint($claim['purpose'], $user))
            && $user->recovery_email === $claim['email']
            && $database->table('outbox_events')->where('id', $claim['id'])->where('state', 'processing')
                ->where('attempt_count', $claim['attempt'])->whereRaw('locked_until > UTC_TIMESTAMP(6)')->exists();
    }

    /**
     * Only the live lease holder may close its claim. A late worker leaves the event processing, so the next
     * bounded run records it as unknown (never resent), even if SMTP actually accepted the message.
     */
    private function finalize(#[SensitiveParameter] array $claim, string $state, ?string $code): bool
    {
        return DB::connection('mariadb')->table('outbox_events')->where('id', $claim['id'])
            ->where('state', 'processing')->where('attempt_count', $claim['attempt'])
            ->whereRaw('locked_until > UTC_TIMESTAMP(6)')->update([
                'state' => $state, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'locked_until' => null,
                'last_safe_error_code' => $code,
            ]) === 1;
    }
}

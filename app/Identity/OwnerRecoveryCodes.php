<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** D-129/D-247 backup codes for the current Owner only; never a login, session or recovery proof by itself. */
final class OwnerRecoveryCodes
{
    private const COUNT = 10;

    public function __construct(private readonly OwnerSessions $sessions, private readonly FirstOwnerCredentials $credentials) {}

    /**
     * Rotates the Owner's set after password reauthentication; raw codes exist only in this return value.
     *
     * @return array{set_version: int, codes: list<string>}
     */
    public function issue(Session $session, #[SensitiveParameter] string $password): array
    {
        $owner = $this->sessions->current($session);
        if ($this->credentials->verifyActive($owner->account_code, $password) !== (int) $owner->id) {
            throw ValidationException::withMessages(['credentials' => __('credentials.rejected')]);
        }

        // After the user-lock wait, the session stamp rejects any changed password, role, email, status or session.
        return $this->sessions->transactionAsCurrent($session, function (object $locked): array {
            $database = DB::connection('mariadb');
            $rows = $database->table('recovery_codes')->where('user_id', $locked->id);
            $previous = (int) (clone $rows)->lockForUpdate()->max('set_version');
            $revoked = (clone $rows)->whereNull('revoked_at')->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            $codes = [];
            for ($index = 0; $index < self::COUNT; $index++) {
                $codes[] = bin2hex(random_bytes(16));
            }
            $database->table('recovery_codes')->insert(array_map(fn (string $raw): array => [
                'user_id' => $locked->id, 'set_version' => $previous + 1, 'code_hash' => hash('sha256', $raw),
                'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ], $codes));
            $database->table('audit_events')->insert([
                'event_type' => 'user.recovery_codes_issued', 'actor_user_id' => $locked->id, 'actor_role_id' => $locked->current_role_id,
                'actor_department_id' => $locked->current_department_id, 'subject_type' => 'user', 'subject_id' => $locked->id,
                'before_json' => json_encode(['set_version' => $previous, 'revoked_codes' => $revoked], JSON_THROW_ON_ERROR),
                'after_json' => json_encode(['set_version' => $previous + 1, 'codes' => self::COUNT], JSON_THROW_ON_ERROR),
                'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);

            return ['set_version' => $previous + 1, 'codes' => $codes];
        });
    }

    /** Unused codes left in the current Owner's newest set; older sets are history only. */
    public function remaining(Session $session): int
    {
        return $this->sessions->transactionAsCurrent($session, function (object $owner): int {
            $rows = DB::connection('mariadb')->table('recovery_codes')->where('user_id', $owner->id);
            $version = (clone $rows)->max('set_version');

            return $version === null ? 0 : $rows->where('set_version', $version)->whereNull('used_at')->whereNull('revoked_at')->count();
        });
    }

    /**
     * D-129 confirmation that the newest set was stored: a version/count-only audit, recorded once per set.
     * A stale, unknown or fully spent set is rejected; the codes themselves are never involved.
     */
    public function acknowledge(Session $session, int $setVersion): void
    {
        $this->sessions->transactionAsCurrent($session, function (object $owner) use ($setVersion): void {
            $database = DB::connection('mariadb');
            $rows = $database->table('recovery_codes')->where('user_id', $owner->id);
            // Under the user lock, as issuance: a rotation either committed before this read or waits for it.
            $newest = (clone $rows)->lockForUpdate()->max('set_version');
            $available = $newest === null ? 0 : (clone $rows)->where('set_version', $newest)->whereNull('used_at')->whereNull('revoked_at')
                ->lockForUpdate()->pluck('id')->count();
            if ($newest === null || (int) $newest !== $setVersion || $available === 0) {
                throw ValidationException::withMessages(['codes' => __('password_recovery.codes_saved_rejected')]);
            }
            $audits = $database->table('audit_events')->where('event_type', 'user.recovery_codes_saved')
                ->where('subject_type', 'user')->where('subject_id', $owner->id);
            if ($audits->whereRaw("JSON_EXTRACT(after_json, '$.set_version') = ?", [$setVersion])->lockForUpdate()->first(['id']) !== null) {
                return;
            }
            $database->table('audit_events')->insert([
                'event_type' => 'user.recovery_codes_saved', 'actor_user_id' => $owner->id, 'actor_role_id' => $owner->current_role_id,
                'actor_department_id' => $owner->current_department_id, 'subject_type' => 'user', 'subject_id' => $owner->id,
                'after_json' => json_encode(['set_version' => $setVersion, 'codes' => $available], JSON_THROW_ON_ERROR),
                'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        });
    }
}

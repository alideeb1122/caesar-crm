<?php

namespace App\Visa;

use App\Identity\UserSessionRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The head's former first administrative approval of a new visa request (D-255), retired for new work by the S14 decision:
 * the creator now proposes the first update directly and finance is notified when the head approves it (VisaChangeRequests).
 * Historical approvals stay exactly as recorded: their version lock, request notice, recipients, files and delivery outcome.
 *
 * The command keeps its historical replay meaning only. Under HeadVisaAccess -> request row lock and scope -> command ledger,
 * the same key and payload of a completed approval still report its original result, and a different payload is refused;
 * any new approval is refused with nothing written.
 */
final class VisaInitialApproval
{
    private const TYPE = 'visa_request.initial_approval';

    private const RESULT = 'finance_notification';

    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly UserSessionRows $digests,
    ) {}

    /**
     * Head: {expected_version}. Returns the original public_id, approved version and request notice ID of a completed
     * approval with replayed=true; refuses everything else.
     *
     * @return array{public_id: string, version: int, finance_notification_id: int, replayed: bool}
     */
    public function approve(Session $session, string $publicId, string $key, array $payload): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('visa_initial_approval.idempotency_key')]]);
        }
        $expected = $this->payload($payload);

        return $this->heads->asHead($session, function (object $user) use ($publicId, $key, $expected): array {
            $database = DB::connection('mariadb');
            $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) === 1
                ? $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first()
                : null;
            if ($request === null || (int) $request->department_id !== (int) $user->current_department_id) {
                throw new AuthorizationException(__('visa_entry.not_found'));
            }
            $hash = $this->digests->digest('caesar:command:'.self::TYPE.':v1', json_encode(
                ['public_id' => $request->public_id, 'payload' => ['expected_version' => $expected]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', self::TYPE)
                ->where('scope_key', 'visa_request:'.$request->id)->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($attempt === null) {
                throw ValidationException::withMessages(['review' => [__('visa_initial_approval.retired')]]);
            }
            if (! hash_equals($attempt->payload_hash, $hash)) {
                throw ValidationException::withMessages(['idempotency_key' => [__('visa_initial_approval.idempotency_conflict')]]);
            }

            return $this->replay($request, $attempt);
        });
    }

    /** The original result: the request notice a completed approval produced; its request and version never change. */
    private function replay(object $request, object $attempt): array
    {
        $notification = $attempt->state === 'completed' && $attempt->result_kind === self::RESULT
            ? DB::connection('mariadb')->table('finance_notifications')->where('id', $attempt->result_id)->first(['id', 'visa_request_id', 'record_version', 'event_type'])
            : null;
        if ($notification === null || (int) $notification->visa_request_id !== (int) $request->id || $notification->event_type !== 'request') {
            throw new RuntimeException('Visa initial approval result is inconsistent.');
        }

        return ['public_id' => $request->public_id, 'version' => (int) $notification->record_version,
            'finance_notification_id' => (int) $notification->id, 'replayed' => true];
    }

    /** Exactly {expected_version}: a positive version number as an integer or canonical decimal string. */
    private function payload(array $payload): int
    {
        $unknown = array_diff(array_map('strval', array_keys($payload)), ['expected_version']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, [__('visa_initial_approval.unknown_field')]));
        }
        $value = $payload['expected_version'] ?? null;
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1) {
            return (int) $value;
        }

        throw ValidationException::withMessages(['expected_version' => [__('visa_initial_approval.invalid')]]);
    }
}

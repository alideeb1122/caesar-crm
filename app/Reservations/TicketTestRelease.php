<?php

namespace App\Reservations;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * S-07-S1-T, after VisaTestRelease: a current RESERVATIONS head of the ticket's own department explicitly releases listed
 * unscanned test files of one air ticket on Staging. Each file must be pending_scan, not removed, and its private bytes must
 * still have the recorded size and SHA-256; the release binds that hash, so silently changed bytes stop counting. Nothing is
 * marked scanned or available. Every post re-checks the bytes; an already released intact file changes nothing, so a repeated
 * post is safe without a command key. Only the staff head session releases: the Owner's exceptional context never does.
 * D-262: readiness no longer needs a release (TicketFileReadiness) and no screen offers this any more; the endpoint stays only
 * for compatibility, with the same head-only checks, and its rows remain historical records.
 */
final class TicketTestRelease
{
    public const EVENT = 'reservation_attachment.test_released';

    public function __construct(private readonly TicketCreatorAccess $access, private readonly TicketFileReadiness $readiness) {}

    /**
     * @return array{public_id: string, released: list<int>}
     */
    public function release(Session $session, string $publicId, mixed $ids): array
    {
        $this->access->asHead($session, static fn (): null => null);
        if (! $this->readiness->exceptionActive()) {
            throw ValidationException::withMessages(['release' => [__('reservation_ticket_ui.release_unavailable')]]);
        }
        $ids = $this->ids($ids);

        return $this->access->asHead($session, function (object $user) use ($publicId, $ids): array {
            // Fresh again inside the transaction: a flag or environment change between the two checks refuses the release.
            if (! $this->readiness->exceptionActive()) {
                throw ValidationException::withMessages(['release' => [__('reservation_ticket_ui.release_unavailable')]]);
            }
            $database = DB::connection('mariadb');
            $ticket = preg_match('/\ATKT-[0-9]{4}-[0-9]{6,19}\z/', $publicId) === 1
                ? $database->table('air_tickets')->where('public_id', $publicId)->lockForUpdate()->first(['id', 'public_id', 'department_id'])
                : null;
            if ($ticket === null || (int) $ticket->department_id !== (int) $user->current_department_id) {
                throw new AuthorizationException(__('reservation_ticket.forbidden'));
            }
            $rows = TicketFileReadiness::joinRelease($database->table('reservation_attachments as a'))->where('a.air_ticket_id', $ticket->id)->whereIn('a.id', $ids)
                ->lockForUpdate()->get(['a.id', 'a.scan_status', 'a.removed_at', 'a.storage_key', 'a.size_bytes', 'a.sha256', 'tr.id as release_id'])->keyBy('id');
            $disk = Storage::disk(TicketPendingUploads::DISK);
            $released = [];
            foreach ($ids as $id) {
                $file = $rows[$id] ?? null;
                if ($file === null || $file->scan_status !== 'pending_scan' || $file->removed_at !== null) {
                    throw ValidationException::withMessages(['release' => [__('reservation_ticket_ui.release_ineligible')]]);
                }
                // The private bytes are checked on every post, also for an already released file: changed bytes are refused.
                $path = $disk->path($file->storage_key);
                if (is_link($path) || ! is_file($path) || filesize($path) !== (int) $file->size_bytes || ! hash_equals($file->sha256, (string) hash_file('sha256', $path))) {
                    throw ValidationException::withMessages(['release' => [__('reservation_ticket_ui.release_bytes')]]);
                }
                if ($file->release_id === null) {
                    $released[] = $id;
                }
            }
            if ($released === []) {
                return ['public_id' => $ticket->public_id, 'released' => []];
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            foreach ($released as $id) {
                $database->table('ticket_attachment_test_releases')->insert([
                    'reservation_attachment_id' => $id, 'air_ticket_id' => $ticket->id, 'sha256_snapshot' => $rows[$id]->sha256,
                    'released_by_user_id' => $user->id, 'released_at' => $now,
                ]);
            }
            $database->table('audit_events')->insert([
                'event_type' => self::EVENT, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'air_ticket', 'subject_id' => $ticket->id,
                'department_id' => $ticket->department_id,
                'after_json' => json_encode(['public_id' => $ticket->public_id, 'attachment_ids' => $released, 'unscanned' => true,
                    'environment' => 'staging'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'result' => 'success', 'occurred_at' => $now,
            ]);

            return ['public_id' => $ticket->public_id, 'released' => $released];
        });
    }

    /**
     * 1-10 positive IDs as posted strings or integers; an out-of-range number is refused rather than clamped, and a repeated
     * ID counts once.
     *
     * @return list<int>
     */
    private function ids(mixed $ids): array
    {
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > TicketFileReadiness::MAX_FILES) {
            throw ValidationException::withMessages(['release' => [__('reservation_ticket_ui.release_invalid')]]);
        }
        $parsed = [];
        foreach ($ids as $id) {
            $valid = (is_int($id) && $id > 0) || (is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1
                && (strlen($id) < strlen((string) PHP_INT_MAX) || strcmp($id, (string) PHP_INT_MAX) <= 0));
            if (! $valid) {
                throw ValidationException::withMessages(['release' => [__('reservation_ticket_ui.release_invalid')]]);
            }
            $parsed[] = (int) $id;
        }

        return array_values(array_unique($parsed));
    }
}

<?php

namespace App\Reservations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RES-B2-30 background offload, every 15 minutes under one MariaDB named lock: uploads local files waiting for B2
 * (offload_pending_at) in ID order. For each file:
 * 1. The local bytes must still match the row.
 * 2. The B2 copy is proven: Content-MD5 checked by the service, then size and SHA-256 metadata.
 * 3. One conditional UPDATE switches the row to b2. It applies only while the row is still pending, local and not purged, so
 *    the monthly cleanup can never be undone.
 * 4. Only then is the local copy removed.
 * If the row changed meanwhile (purged), the new B2 copy is removed instead. A B2 failure opens the circuit and stops the
 * batch; nothing is switched. Files saved before B2, or while it was off, are never pending and never touched. Every step can
 * be repeated: an object written twice under the same key is simply proven again.
 */
final class ReservationAttachmentOffload
{
    private const LOCK = 'caesar_reservation_attachment_offload';

    public function __construct(private readonly ReservationAttachmentStore $store, private readonly ReservationStorageHealth $health) {}

    /** @return array{offloaded: int, skipped: int, failed: int, state: string, backlog: int} */
    public function run(int $limit): array
    {
        $database = DB::connection('mariadb');
        if ((int) $database->selectOne('SELECT GET_LOCK(?, 0) AS got', [self::LOCK])->got !== 1) {
            return ['offloaded' => 0, 'skipped' => 0, 'failed' => 0, 'state' => 'busy', 'backlog' => -1];
        }
        try {
            $counts = ['offloaded' => 0, 'skipped' => 0, 'failed' => 0];
            if (! $this->health->enabled()) {
                return $counts + ['state' => 'disabled', 'backlog' => $database->table('reservation_attachments')->whereNotNull('offload_pending_at')->count()];
            }
            $this->health->measure($this->store);
            if ($this->health->writable()) {
                $files = $database->table('reservation_attachments')->whereNotNull('offload_pending_at')->where('storage_backend', ReservationAttachmentStore::LOCAL)
                    ->whereNull('purged_at')->orderBy('id')->limit($limit)->get(['id', 'storage_key', 'storage_backend', 'mime_type', 'size_bytes', 'sha256']);
                foreach ($files as $file) {
                    $result = $this->offload($file);
                    $counts[$result]++;
                    if ($result === 'failed') {
                        break;
                    }
                }
            }

            return $counts + $this->health->evaluate();
        } finally {
            $database->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::LOCK]);
        }
    }

    /** @return 'offloaded'|'skipped'|'failed' */
    private function offload(object $file): string
    {
        if (! $this->store->verify($file)) {
            // Not a B2 problem: the local copy is missing or changed, so it is left for a person and never uploaded.
            Log::warning('reservation_attachment_offload_local_mismatch', ['attachment_id' => (int) $file->id]);

            return 'skipped';
        }
        try {
            $this->store->write(ReservationAttachmentStore::B2, $file->storage_key, $this->store->localPath($file->storage_key), $file->sha256, $file->mime_type);
        } catch (Throwable $error) {
            Log::warning('reservation_attachment_offload_failed', ['attachment_id' => (int) $file->id, 'exception' => $error::class]);
            $this->health->recordFailure();

            return 'failed';
        }
        $this->health->recordSuccess();
        $database = DB::connection('mariadb');
        $switched = $database->table('reservation_attachments')->where('id', $file->id)->where('storage_backend', ReservationAttachmentStore::LOCAL)
            ->whereNotNull('offload_pending_at')->whereNull('purged_at')
            ->update(['storage_backend' => ReservationAttachmentStore::B2, 'offload_pending_at' => null]) === 1;
        try {
            if ($switched) {
                $this->store->remove(ReservationAttachmentStore::LOCAL, $file->storage_key);
            } elseif ($database->table('reservation_attachments')->where('id', $file->id)->value('storage_backend') !== ReservationAttachmentStore::B2) {
                // Purged while uploading: the copy just written must not bring the file back.
                $this->store->remove(ReservationAttachmentStore::B2, $file->storage_key);
            }
        } catch (Throwable $error) {
            // A leftover copy is harmless and private; the monthly cleanup removes both copies of a purged file.
            Log::warning('reservation_attachment_offload_leftover', ['attachment_id' => (int) $file->id, 'exception' => $error::class]);
        }

        return $switched ? 'offloaded' : 'skipped';
    }
}

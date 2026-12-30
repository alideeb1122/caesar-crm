<?php

namespace App\Reservations;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scoped private download of one air ticket file (S-07-S1-T), after VisaAttachmentDownloads: the employee who created the
 * ticket, a current RESERVATIONS head of its department, or the Owner through the Owner's own routes (TicketRequests scopes
 * all three). Only a usable file under TicketFileReadiness is served (scanned available, or on Staging with the exception
 * active an unscanned test file, D-262). A local file's bytes are read from the private disk and must still match size and
 * SHA-256. RES-B2-30: a B2 file is answered, only after the same authorization, with a short-lived presigned link once its
 * object still has the recorded size and SHA-256 metadata.
 */
final class TicketAttachmentDownloads
{
    public function __construct(
        private readonly TicketRequests $tickets,
        private readonly ReservationAttachmentStore $store,
        private readonly ReservationStorageHealth $health,
    ) {}

    /** @return array{name: string, mime: string, bytes: string, url: ?string, unscanned: bool} */
    public function read(Session $session, string $publicId, int $id, bool $asOwner = false): array
    {
        $file = preg_match('/\ATKT-[0-9]{4}-[0-9]{6,19}\z/', $publicId) === 1 ? $this->tickets->attachment($session, $publicId, $id, $asOwner) : null;
        if ($file === null) {
            throw new AuthorizationException(__('reservation_ticket_ui.file_unavailable'));
        }
        $result = ['name' => $file->safe_name, 'mime' => $file->mime_type, 'bytes' => '', 'url' => null, 'unscanned' => $file->scan_status !== 'available'];
        if ($file->storage_backend !== ReservationAttachmentStore::LOCAL) {
            // Authorized above. With the circuit open B2 is not called at all; any B2 problem is temporary, never "removed".
            if (! $this->health->readable()) {
                throw new AttachmentTemporarilyUnavailable;
            }
            try {
                $result['url'] = $this->store->downloadUrl($file, $file->safe_name, $file->mime_type);
            } catch (Throwable $error) {
                Log::warning('reservation_attachment_storage_unavailable', ['exception' => $error::class]);
                $this->health->recordFailure();
            }
            if ($result['url'] === null) {
                Log::warning('reservation_attachment_remote_unreadable', ['attachment_id' => (int) $file->id]);

                throw new AttachmentTemporarilyUnavailable;
            }

            return $result;
        }
        $stream = $this->store->stream($file);
        $bytes = $stream === null ? false : stream_get_contents($stream);
        if ($stream !== null) {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) !== (int) $file->size_bytes || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
            throw new AuthorizationException(__('reservation_ticket_ui.file_unavailable'));
        }

        return ['bytes' => $bytes] + $result;
    }
}

<?php

namespace App\Reservations;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Storage;

/**
 * Scoped private download of one air ticket file (S-07-S1-T), after VisaAttachmentDownloads: the employee who created the
 * ticket, a current RESERVATIONS head of its department, or the Owner through the Owner's own routes (TicketRequests scopes
 * all three). Only a usable file under TicketFileReadiness is served (scanned available, or on Staging with the exception
 * active an unscanned test file, D-262); its bytes are read from the private disk and must still match size and SHA-256.
 */
final class TicketAttachmentDownloads
{
    public function __construct(private readonly TicketRequests $tickets) {}

    /** @return array{name: string, mime: string, bytes: string, unscanned: bool} */
    public function read(Session $session, string $publicId, int $id, bool $asOwner = false): array
    {
        $file = preg_match('/\ATKT-[0-9]{4}-[0-9]{6,19}\z/', $publicId) === 1 ? $this->tickets->attachment($session, $publicId, $id, $asOwner) : null;
        if ($file === null) {
            throw new AuthorizationException(__('reservation_ticket_ui.file_unavailable'));
        }
        $path = Storage::disk(TicketPendingUploads::DISK)->path($file->storage_key);
        $bytes = is_file($path) && ! is_link($path) ? file_get_contents($path) : false;
        if ($bytes === false || strlen($bytes) !== (int) $file->size_bytes || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
            throw new AuthorizationException(__('reservation_ticket_ui.file_unavailable'));
        }

        return ['name' => $file->safe_name, 'mime' => $file->mime_type, 'bytes' => $bytes, 'unscanned' => $file->scan_status !== 'available'];
    }
}

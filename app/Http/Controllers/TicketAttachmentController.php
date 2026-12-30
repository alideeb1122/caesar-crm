<?php

namespace App\Http\Controllers;

use App\Reservations\AttachmentTemporarilyUnavailable;
use App\Reservations\TicketAttachmentDownloads;
use App\Reservations\TicketTestRelease;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Air ticket file endpoints (S-07-S1-T), after VisaAttachmentController: the scoped private download (staff, or the Owner
 * through the Owner's own route) and the reservations head's Staging test release. The services authorize; this controller
 * only maps the native request and response. The release has a staff route alone, so the Owner context never releases.
 */
final class TicketAttachmentController extends Controller
{
    public function __construct(private readonly TicketAttachmentDownloads $downloads, private readonly TicketTestRelease $releases) {}

    public function download(Request $request, string $publicId, string $id): Response|RedirectResponse
    {
        return $this->serve($request, $publicId, $id, false);
    }

    public function ownerDownload(Request $request, string $publicId, string $id): Response|RedirectResponse
    {
        return $this->serve($request, $publicId, $id, true);
    }

    /** Head: release the ticked file IDs of one ticket for testing, then back to the ticket. */
    public function release(Request $request, string $publicId): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        $target = route('staff.reservation-tickets.show', ['publicId' => $publicId, 'lang' => $this->locale($request)]).'#ticket-detail-files';
        try {
            $result = $this->releases->release($request->session(), $publicId, $request->input('attachment_ids'));
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error->errors());
            }

            return redirect()->to($target, 303)->withErrors($error->errors());
        } catch (AuthorizationException) {
            abort(404);
        } catch (Throwable $error) {
            // The release may have committed; repeating it is harmless, so the screen only says the outcome is unknown.
            Log::warning('ticket_test_release_uncertain', ['exception' => $error::class]);

            return redirect()->to($target, 303)->withErrors(['release' => [__('reservation_ticket_ui.release_uncertain')]]);
        }
        $request->session()->flash('status', __('reservation_ticket_ui.released', ['count' => count($result['released'])]));

        return redirect()->to($target, 303);
    }

    /** Private bytes as an attachment, never cached or sniffed; refusals are a plain 404 that reveals nothing. */
    private function serve(Request $request, string $publicId, string $id, bool $asOwner): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $file = $this->downloads->read($request->session(), $publicId, (int) $id, $asOwner);
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        } catch (AuthorizationException) {
            abort(404);
        } catch (AttachmentTemporarilyUnavailable) {
            // RES-B2-30: back to the ticket with a plain "try again shortly"; the file stays listed and is never shown as removed.
            $request->session()->flash('file_notice', __('reservation_storage.download_retry'));

            return redirect()->to(route(($asOwner ? 'owner' : 'staff').'.reservation-tickets.show', ['publicId' => $publicId, 'lang' => $this->locale($request)]).'#ticket-detail-files', 303);
        }
        if ($file['url'] !== null) {
            // RES-B2-30: an authorized B2 file goes to its short-lived presigned link; the redirect itself is never cached.
            return redirect()->away($file['url'], 302, ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer',
                'X-Caesar-File-Scan' => $file['unscanned'] ? 'unscanned' : 'scanned']);
        }

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'], 'Content-Length' => (string) strlen($file['bytes']),
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $file['name']).'"; filename*=UTF-8\'\''.rawurlencode($file['name']),
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            // A test-released file is still unscanned; the screen and mail say so too.
            'X-Caesar-File-Scan' => $file['unscanned'] ? 'unscanned' : 'scanned',
        ]);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

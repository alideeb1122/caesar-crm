<?php

namespace App\Http\Controllers;

use App\Visa\VisaAttachmentDownloads;
use App\Visa\VisaTestRelease;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Visa file endpoints: the scoped private download (VisaAttachmentDownloads) and the head's D-254 test release
 * (VisaTestRelease). Both services authorize; this controller only maps the native request and response.
 */
final class VisaAttachmentController extends Controller
{
    /** Screens a release returns to, by posted name. */
    private const BACK = ['review' => 'staff.visa-reviews.show', 'change' => 'staff.visa-changes.show'];

    public function __construct(private readonly VisaAttachmentDownloads $downloads, private readonly VisaTestRelease $releases) {}

    /** Private bytes as an attachment, never cached or sniffed; refusals are a plain 404 that reveals nothing. */
    public function download(Request $request, string $publicId, string $id): Response|RedirectResponse
    {
        try {
            $file = $this->downloads->read($request->session(), $publicId, (int) $id);
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        } catch (AuthorizationException) {
            abort(404);
        }

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'], 'Content-Length' => (string) strlen($file['bytes']),
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $file['name']).'"; filename*=UTF-8\'\''.rawurlencode($file['name']),
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
            // D-254: a test-released file is still unscanned; the screens and mail say so too.
            'X-Caesar-File-Scan' => $file['unscanned'] ? 'unscanned' : 'scanned',
        ]);
    }

    /** Head: release the posted file IDs of one request for testing, then back to the screen the form came from. */
    public function release(Request $request, string $publicId): RedirectResponse
    {
        $back = self::BACK[$request->input('back')] ?? self::BACK['review'];
        $target = route($back, ['publicId' => $publicId, 'lang' => $this->locale($request)]);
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
            Log::warning('visa_test_release_uncertain', ['exception' => $error::class]);

            return redirect()->to($target, 303)->withErrors(['release' => [__('visa_files.release_uncertain')]]);
        }
        $request->session()->flash('status', __('visa_files.released', ['count' => count($result['released'])]));

        return redirect()->to($target, 303);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

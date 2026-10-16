<?php

namespace App\Http\Controllers;

use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerRecoveryCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Owner backup codes (D-129/D-247): raw codes appear only in the issuing response, never in flash, session or a later GET. */
final class OwnerRecoveryCodesController extends Controller
{
    public function __construct(private readonly OwnerRecoveryCodes $codes) {}

    public function show(Request $request): Response|RedirectResponse
    {
        try {
            return $this->page($request, ['remaining' => $this->codes->remaining($request->session())]);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }
    }

    public function issue(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        $password = $request->input('current_password');
        try {
            if (! is_string($password) || $password === '' || ! mb_check_encoding($password, 'UTF-8') || mb_strlen($password) > 1024) {
                throw ValidationException::withMessages(['credentials' => __('credentials.rejected')]);
            }
            $issued = $this->codes->issue($request->session(), $password);
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (ValidationException $error) {
            return $this->rejected($request, $error->errors());
        }

        // No post-commit reads: a committed rotation must reach this one response.
        return $this->page($request, [
            'remaining' => count($issued['codes']), 'issuedCodes' => $issued['codes'], 'issuedVersion' => $issued['set_version'],
        ]);
    }

    /** Takes only the set version and the explicit saved checkbox; codes are never posted back. */
    public function confirm(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $version = $request->input('set_version');
        try {
            if ($request->input('saved') !== '1' || ! is_string($version) || preg_match('/\A[1-9][0-9]{0,8}\z/D', $version) !== 1) {
                throw ValidationException::withMessages(['codes' => __('password_recovery.codes_saved_rejected')]);
            }
            $this->codes->acknowledge($request->session(), (int) $version);
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (ValidationException $error) {
            return $this->rejected($request, $error->errors());
        }

        return redirect()->route('owner.sessions', ['lang' => $locale])->with('status', __('password_recovery.codes_saved'));
    }

    /** Generic 422 with the count only; a stale session goes back to login. */
    private function rejected(Request $request, array $errors): Response|RedirectResponse
    {
        try {
            return $this->page($request, [
                'remaining' => $this->codes->remaining($request->session()),
                'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
            ], 422);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }
    }

    private function page(Request $request, #[SensitiveParameter] array $data, int $status = 200): Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return response()->view('owner.recovery-codes', $data + [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'issuedCodes' => [], 'issuedVersion' => 0,
        ], $status);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

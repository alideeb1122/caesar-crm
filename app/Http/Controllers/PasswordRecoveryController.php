<?php

namespace App\Http\Controllers;

use App\Identity\PasswordResetConsumption;
use App\Identity\PasswordResetRequests;
use App\Identity\PasswordResetToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

/**
 * Public staff and Owner password recovery. Secrets live only in the current request and response: never flashed,
 * stored in the session or cache, or logged. No route here grants a session; no GET changes state.
 */
final class PasswordRecoveryController extends Controller
{
    private const WINDOW_SECONDS = 900;

    public function __construct(private readonly PasswordResetRequests $requests, private readonly PasswordResetConsumption $resets, private readonly PasswordResetToken $tokens) {}

    public function forgot(Request $request): Response
    {
        return $this->page($request, 'forgot');
    }

    /** One generic answer for unknown, ineligible, throttled, capped and failed requests alike. */
    public function request(Request $request): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $code = $request->input('account_code');
        if (! $this->bounded($code, 64)) {
            return redirect()->route('password.forgot', ['lang' => $locale])->withErrors(['account_code' => __('login.invalid_input')]);
        }
        try {
            if ($this->allow('request-ip', (string) $request->ip(), 10) && $this->allow('request-account', $code, 5)) {
                // Both subjects are always asked, so the work does not depend on which role, if any, owns the code.
                $this->requests->requestOwner($code);
                $this->requests->request($code);
            }
        } catch (Throwable $error) {
            // Class only: a query exception carries bindings such as the account code.
            Log::warning('password_recovery_request_unavailable', ['exception' => $error::class]);
        }

        return redirect()->route('password.forgot', ['lang' => $locale])->with('status', __('password_recovery.request_queued'));
    }

    /** The link token arrives in the URL fragment, which never reaches the server; the page script moves it into the form. */
    public function reset(Request $request): Response
    {
        return $this->page($request, 'reset', ['resetToken' => '']);
    }

    public function update(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $token = $request->input('token');
        // Only a link-shaped token is echoed back, and only into this response, so a policy error can be retried.
        $resetToken = $this->bounded($token, 1024) && $this->tokens->hash($token) !== null ? $token : '';
        try {
            if (! $this->allow('reset-ip', (string) $request->ip(), 30)
                || ($resetToken !== '' && ! $this->allow('reset-link', $resetToken, 10))) {
                return $this->resetPage($request, $resetToken, ['password_recovery' => __('password_recovery.throttled')], 429);
            }
            if ($resetToken === '') {
                throw ValidationException::withMessages(['password_recovery' => __('password_recovery.rejected')]);
            }
            $password = $request->input('password');
            if (! $this->bounded($password, 1024)) {
                throw ValidationException::withMessages(['password' => __('login.invalid_input')]);
            }
            if (! is_string($request->input('password_confirmation')) || ! hash_equals($password, $request->input('password_confirmation'))) {
                throw ValidationException::withMessages(['password_confirmation' => __('password_recovery.mismatch')]);
            }
            $code = $request->input('recovery_code');
            if ($code !== null && $code !== '' && ! $this->bounded($code, 128)) {
                throw ValidationException::withMessages(['recovery_code' => __('password_recovery.code_rejected')]);
            }
            $this->resets->consume($resetToken, $password, $code === '' ? null : $code);
        } catch (ValidationException $error) {
            return $this->resetPage($request, $resetToken, $error->errors(), 422);
        } catch (Throwable $error) {
            Log::warning('password_recovery_reset_unavailable', ['exception' => $error::class]);

            return $this->resetPage($request, $resetToken, ['password_recovery' => __('password_recovery.unavailable')], 503);
        }

        return redirect()->route('password.done', ['lang' => $locale]);
    }

    public function done(Request $request): Response
    {
        return $this->page($request, 'done');
    }

    /** Fixed-window limit keyed by a digest, so unknown and known values cost the same and nothing raw reaches the cache. */
    private function allow(string $scope, #[SensitiveParameter] string $value, int $max): bool
    {
        $key = 'password-recovery:'.$scope.':'.hash('sha256', $value);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }
        RateLimiter::hit($key, self::WINDOW_SECONDS);

        return true;
    }

    private function bounded(#[SensitiveParameter] mixed $value, int $limit): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 4 * $limit && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $limit;
    }

    private function resetPage(Request $request, #[SensitiveParameter] string $resetToken, array $errors, int $status): Response
    {
        return $this->page($request, 'reset', [
            'resetToken' => $resetToken, 'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ], $status);
    }

    private function page(Request $request, string $view, #[SensitiveParameter] array $data = [], int $status = 200): Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return response()->view('identity.password-recovery.'.$view, $data + [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
        ], $status);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\OwnPasswordChange;
use App\Identity\StaffSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

/**
 * The account menu's own-password page for the Owner and every staff role. Passwords live only in the current request:
 * never flashed, echoed, cached or logged. The account is the session's; no input names another one.
 */
final class OwnPasswordController extends Controller
{
    private const WINDOW_SECONDS = 900;

    public function __construct(
        private readonly OwnPasswordChange $passwords,
        private readonly OwnerSessions $owners,
        private readonly StaffSessions $staff,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        return $this->page($request);
    }

    public function update(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $space = $this->space($request);
        try {
            if (! $this->allow('ip', (string) $request->ip(), 30) || ! $this->allow('account', (string) $request->attributes->get($space)->id, 10)) {
                return $this->page($request, ['form' => [__('account_password.throttled')]], 429);
            }
            $current = $request->input('current_password');
            if (! $this->bounded($current)) {
                throw ValidationException::withMessages(['current_password' => __('account_password.current_required')]);
            }
            $password = $request->input('password');
            if (! $this->bounded($password)) {
                throw ValidationException::withMessages(['password' => __('password_policy.invalid')]);
            }
            $confirmation = $request->input('password_confirmation');
            if (! is_string($confirmation) || ! hash_equals($password, $confirmation)) {
                throw ValidationException::withMessages(['password_confirmation' => __('password_recovery.mismatch')]);
            }
            $this->passwords->change($request->session(), $space, $current, $password);
        } catch (ValidationException $error) {
            $errors = $error->errors();
            if (isset($errors['login'])) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return $this->page($request, isset($errors['credentials']) ? ['current_password' => [__('account_password.current_rejected')]] : $errors, 422);
        } catch (Throwable $error) {
            // Class only: a query exception carries bindings such as the password hash.
            Log::warning('own_password_change_unavailable', ['exception' => $error::class]);

            return $this->page($request, ['form' => [__('account_password.unavailable')]], 503);
        }

        return redirect()->route('login', ['lang' => $locale])->with('status', __('account_password.changed'));
    }

    /** Fixed-window limit keyed by a digest, as password recovery does. */
    private function allow(string $scope, string $value, int $max): bool
    {
        $key = 'own-password:'.$scope.':'.hash('sha256', $value);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }
        RateLimiter::hit($key, self::WINDOW_SECONDS);

        return true;
    }

    private function bounded(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 4096 && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 1024;
    }

    /** @param array<string, list<string>> $errors */
    private function page(Request $request, array $errors = [], int $status = 200): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $space = $this->space($request);
        try {
            $data = $space === OwnPasswordChange::OWNER ? $this->ownerData($request, $locale) : $this->staffData($request, $locale);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        }

        return response()->view($space.'.password', $data + ['errors' => (new ViewErrorBag)->put('default', new MessageBag($errors))], $status);
    }

    private function ownerData(Request $request, string $locale): array
    {
        $this->owners->touch($request->session());

        return OwnerController::presentation($locale, $this->owners->current($request->session()), 'password') + ['pageTitle' => __('account_password.title')];
    }

    private function staffData(Request $request, string $locale): array
    {
        $this->staff->touch($request->session());

        return $this->staff->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]) + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogTitle' => __('account_password.title')];
    }

    private function space(Request $request): string
    {
        return $request->routeIs('owner.*') ? OwnPasswordChange::OWNER : OwnPasswordChange::STAFF;
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

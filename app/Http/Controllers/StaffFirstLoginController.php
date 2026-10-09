<?php

namespace App\Http\Controllers;

use App\Identity\StaffActivation;
use App\Identity\StaffEmailVerification;
use App\Identity\StaffFirstLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class StaffFirstLoginController extends Controller
{
    public function __construct(private readonly StaffFirstLogin $setup, private readonly StaffEmailVerification $email) {}

    public function login(Request $request): Response
    {
        return $this->page($request, 'login');
    }

    public function start(#[SensitiveParameter] Request $request): RedirectResponse
    {
        return $this->perform($request, function () use ($request): void {
            $this->setup->start($request->session(), $this->input($request, 'account_code', 64), $this->input($request, 'password', 1024));
        }, true);
    }

    public function step(Request $request): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $user = $this->setup->current($request->session());

            return $this->page($request, 'step', [
                'needsPassword' => (bool) $user->must_change_password,
                'emailVerified' => $user->recovery_email_verified_at !== null,
                'emailAddress' => $user->recovery_email,
            ]);
        } catch (ValidationException $error) {
            return redirect()->route('staff-first-login.login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    public function changePassword(#[SensitiveParameter] Request $request): RedirectResponse
    {
        return $this->perform($request, function () use ($request): void {
            $this->setup->changePassword($request->session(), $this->input($request, 'temporary_password', 1024), $this->input($request, 'password', 1024));
        });
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->setup->forget($request->session());

        return redirect()->route('staff-first-login.login', ['lang' => $this->locale($request)]);
    }

    public function activate(Request $request, StaffActivation $activation): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $activation->activate($request->session());
        } catch (ValidationException $error) {
            return redirect()->route(isset($error->errors()['staff_first_login']) ? 'staff-first-login.login' : 'staff-first-login.step', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }

        return redirect()->route('staff.login', ['lang' => $this->locale($request)])->with('status', __('staff_first_login.activated'));
    }

    public function requestEmail(Request $request): RedirectResponse
    {
        return $this->perform($request, function () use ($request): void {
            $this->email->request($request->session());
            $request->session()->flash('status', __('staff_first_login.email_queued'));
        });
    }

    public function emailForm(Request $request): Response
    {
        return $this->page($request, 'verify-email');
    }

    public function verifyEmail(#[SensitiveParameter] Request $request): RedirectResponse
    {
        return $this->perform($request, function () use ($request): void {
            $this->email->consume($request->session(), $this->input($request, 'token', 128));
        });
    }

    private function perform(#[SensitiveParameter] Request $request, callable $action, bool $login = false): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $action();

            return redirect()->route('staff-first-login.step', ['lang' => $this->locale($request)]);
        } catch (ValidationException $error) {
            $route = $login || isset($error->errors()['staff_first_login']) ? 'staff-first-login.login' : 'staff-first-login.step';

            // Credentials are never flashed, even when validation fails.
            return redirect()->route($route, ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    private function input(#[SensitiveParameter] Request $request, string $name, int $limit): string
    {
        $value = $request->input($name);
        if (! is_string($value) || $value === '' || mb_strlen($value) > $limit) {
            throw ValidationException::withMessages(['input' => __('onboarding.invalid_input')]);
        }

        return $value;
    }

    private function page(Request $request, string $view, array $data = []): Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return response()->view('identity.staff-first-login.'.$view, $data + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr']);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

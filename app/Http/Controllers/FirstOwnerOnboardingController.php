<?php

namespace App\Http\Controllers;

use App\Identity\FirstOwnerActivation;
use App\Identity\FirstOwnerActivationProgress;
use App\Identity\FirstOwnerEmailVerification;
use App\Identity\FirstOwnerOnboarding;
use App\Identity\FirstOwnerTotp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class FirstOwnerOnboardingController extends Controller
{
    public function __construct(
        private readonly FirstOwnerOnboarding $onboarding,
        private readonly FirstOwnerEmailVerification $email,
        private readonly FirstOwnerTotp $totp,
        private readonly FirstOwnerActivationProgress $progress,
        private readonly FirstOwnerActivation $activation,
    ) {}

    public function login(Request $request): Response
    {
        return $this->page($request, 'login');
    }

    public function start(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): RedirectResponse {
            $this->onboarding->start($request->session(), $this->input($request, 'account_code', 64), $this->input($request, 'password', 1024));

            return $this->stepRedirect($request);
        }, true);
    }

    public function step(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, fn (): Response => $this->page($request, 'step', ['phase' => $this->progress->phase($request->session())]));
    }

    public function changePassword(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): RedirectResponse {
            $this->onboarding->changePassword($request->session(), $this->input($request, 'temporary_password', 1024), $this->input($request, 'password', 1024));

            return $this->stepRedirect($request);
        });
    }

    public function requestEmail(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): RedirectResponse {
            $this->email->request($request->session());

            return $this->stepRedirect($request)->with('status', __('onboarding.email_queued'));
        });
    }

    public function emailForm(Request $request): Response
    {
        return $this->page($request, 'verify-email');
    }

    public function verifyEmail(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): RedirectResponse {
            $this->email->consume($request->session(), $this->input($request, 'token', 128));

            return $this->stepRedirect($request);
        });
    }

    public function beginTotp(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, fn (): Response => $this->page($request, 'totp-secret', $this->totp->begin($request->session())));
    }

    public function confirmTotp(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        return $this->perform($request, fn (): Response => $this->page($request, 'recovery-codes',
            $this->totp->confirm($request->session(), $this->input($request, 'code', 6))));
    }

    public function reissueCodes(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        return $this->perform($request, fn (): Response => $this->page($request, 'recovery-codes',
            $this->totp->reissueRecoveryCodes($request->session(), $this->input($request, 'password', 1024), $this->input($request, 'code', 6))));
    }

    public function acknowledgeCodes(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): RedirectResponse {
            $version = filter_var($this->input($request, 'set_version', 10), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
            if ($version === false) {
                throw ValidationException::withMessages(['input' => __('onboarding.invalid_input')]);
            }
            $this->totp->acknowledgeRecoveryCodes($request->session(), $version);

            return $this->stepRedirect($request);
        });
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->onboarding->forget($request->session());

        return redirect()->route('onboarding.login', ['lang' => $this->locale($request)]);
    }

    public function activate(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): RedirectResponse {
            $this->activation->activate($request->session());

            return redirect()->route('login', ['lang' => $this->locale($request)])->with('status', __('onboarding.activated'));
        });
    }

    private function perform(#[SensitiveParameter] Request $request, callable $action, bool $loginError = false): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            return $action();
        } catch (ValidationException $error) {
            $route = $loginError || array_key_exists('onboarding', $error->errors()) ? 'onboarding.login' : 'onboarding.step';

            // Deliberately never withInput(): secrets must not enter flash/session storage.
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

    private function page(Request $request, string $view, #[SensitiveParameter] array $data = []): Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return response()->view('identity.onboarding.'.$view, $data + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr']);
    }

    private function stepRedirect(Request $request): RedirectResponse
    {
        return redirect()->route('onboarding.step', ['lang' => $this->locale($request)]);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

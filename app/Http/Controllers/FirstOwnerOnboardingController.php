<?php

namespace App\Http\Controllers;

use App\Identity\FirstOwnerActivation;
use App\Identity\FirstOwnerActivationProgress;
use App\Identity\FirstOwnerEmailVerification;
use App\Identity\FirstOwnerOnboarding;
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
        private readonly FirstOwnerActivationProgress $progress,
        private readonly FirstOwnerActivation $activation,
    ) {}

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

    public function logout(Request $request): RedirectResponse
    {
        $this->onboarding->forget($request->session());

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    public function activate(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): RedirectResponse {
            $this->activation->activate($request->session());

            return redirect()->route('login', ['lang' => $this->locale($request)])->with('status', __('onboarding.activated'));
        });
    }

    private function perform(#[SensitiveParameter] Request $request, callable $action): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            return $action();
        } catch (ValidationException $error) {
            $route = array_key_exists('onboarding', $error->errors()) ? 'login' : 'onboarding.step';

            // Deliberately never withInput(): secrets must not enter flash/session storage.
            return redirect()->route($route, ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    private function input(#[SensitiveParameter] Request $request, string $name, int $limit): string
    {
        $value = $request->input($name);
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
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

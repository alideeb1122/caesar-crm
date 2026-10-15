<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesLoginDevice;
use App\Identity\AccountLogin;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class TeamLoginController extends Controller
{
    use ResolvesLoginDevice;

    private const DESTINATIONS = [
        'owner' => 'owner.home', 'staff' => 'staff.home',
        'owner_setup' => 'onboarding.step', 'staff_setup' => 'staff-first-login.step',
        'owner_choice' => 'login.sessions', 'staff_choice' => 'staff.login.sessions',
    ];

    public function __construct(private readonly AccountLogin $login, private readonly OwnerSessions $owners, private readonly StaffSessions $staff) {}

    public function form(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        if ($route = $this->authenticatedRoute($request)) {
            return redirect()->route($route, ['lang' => $locale]);
        }
        $this->deviceKey($request);
        $code = $request->cookie('caesar_account_code', $request->cookie('caesar_staff_code'));

        return response()->view('identity.owner-login.login', [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'accountCode' => is_string($code) && preg_match('/\A(?:OWN|CR|HR)-[0-9]+\z/D', $code) === 1 ? $code : '',
        ]);
    }

    public function start(#[SensitiveParameter] Request $request): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        if ($route = $this->authenticatedRoute($request)) {
            return redirect()->route($route, ['lang' => $locale]);
        }
        try {
            $result = $this->login->start($request->session(), $this->input($request, 'account_code', 64),
                $this->input($request, 'password', 1024), $this->device($request));
            if (in_array($result, ['owner', 'staff'], true)) {
                $this->remember($request, $result);
            }

            return redirect()->route(self::DESTINATIONS[$result], ['lang' => $locale]);
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $locale])->withErrors($error->errors());
        }
    }

    public function legacy(Request $request): RedirectResponse
    {
        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    private function authenticatedRoute(Request $request): ?string
    {
        try {
            if ($request->session()->has('owner_session')) {
                $this->owners->current($request->session());

                return 'owner.home';
            }
            if ($request->session()->has('staff_session')) {
                $this->staff->current($request->session());

                return 'staff.home';
            }
        } catch (ValidationException) {
            // Stale bindings are cleared by the session service, never accepted as a role hint.
        }

        return null;
    }

    private function remember(Request $request, string $role): void
    {
        Cookie::queue(Cookie::forget('caesar_staff_code'));
        if (! $request->boolean('remember')) {
            Cookie::queue(Cookie::forget('caesar_account_code'));

            return;
        }
        $user = $role === 'owner' ? $this->owners->current($request->session()) : $this->staff->current($request->session());
        Cookie::queue(Cookie::make('caesar_account_code', $user->account_code, 525600, '/', null, $request->isSecure(), true, false, 'lax'));
    }

    private function input(#[SensitiveParameter] Request $request, string $key, int $limit): string
    {
        $value = $request->input($key);
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
            throw ValidationException::withMessages(['input' => __('login.invalid_input')]);
        }

        return $value;
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesLoginDevice;
use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class StaffLoginController extends Controller
{
    use ResolvesLoginDevice;

    public function __construct(private readonly StaffLogin $login, private readonly StaffSessions $sessions) {}

    public function form(Request $request): Response|RedirectResponse
    {
        if ($this->alreadyAuthenticated($request)) {
            return redirect()->route('staff.home', ['lang' => $this->locale($request)]);
        }
        $this->deviceKey($request);
        $code = $request->cookie('caesar_staff_code');

        return $this->page($request, 'login', ['accountCode' => is_string($code) && preg_match('/\A(?:CR|HR)-[0-9]+\z/D', $code) === 1 ? $code : '']);
    }

    public function start(#[SensitiveParameter] Request $request): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        if ($this->alreadyAuthenticated($request)) {
            return redirect()->route('staff.home', ['lang' => $this->locale($request)]);
        }
        try {
            $code = $this->input($request, 'account_code', 64);
            $result = $this->login->start($request->session(), $code, $this->input($request, 'password', 1024), $this->device($request));
            if ($result === 'choice') {
                return redirect()->route('staff.login.sessions', ['lang' => $this->locale($request)]);
            }
            if ($request->boolean('remember')) {
                $canonicalCode = $this->sessions->current($request->session())->account_code;
                Cookie::queue(Cookie::make('caesar_staff_code', $canonicalCode, 525600, '/', null, $request->isSecure(), true, false, 'lax'));
            } else {
                Cookie::queue(Cookie::forget('caesar_staff_code'));
            }

            return redirect()->route('staff.home', ['lang' => $this->locale($request)]);
        } catch (ValidationException $error) {
            return redirect()->route('staff.login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    public function choice(Request $request): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            return $this->page($request, 'choice', ['sessions' => $this->login->choices($request->session())]);
        } catch (ValidationException $error) {
            return redirect()->route('staff.login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    public function revokeChoice(Request $request, string $id): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $this->login->revokeForChoice($request->session(), (int) $id);
        } catch (ValidationException $error) {
            return redirect()->route('staff.login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }

        return redirect()->route('staff.login', ['lang' => $this->locale($request)])->with('status', __('login.restart_after_choice'));
    }

    private function alreadyAuthenticated(Request $request): bool
    {
        if (! $request->session()->has('staff_session')) {
            return false;
        }
        try {
            $this->sessions->current($request->session());

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    private function input(#[SensitiveParameter] Request $request, string $key, int $limit): string
    {
        $value = $request->input($key);
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
            throw ValidationException::withMessages(['input' => __('login.invalid_input')]);
        }

        return $value;
    }

    private function page(Request $request, string $view, array $data): Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return response()->view('identity.staff-login.'.$view, $data + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr']);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

<?php

namespace App\Http\Controllers;

use App\Identity\LoginDevice;
use App\Identity\OwnerLogin;
use App\Identity\OwnerSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class OwnerLoginController extends Controller
{
    public function __construct(private readonly OwnerLogin $login, private readonly OwnerSessions $sessions) {}

    public function form(Request $request): Response|RedirectResponse
    {
        if ($this->alreadyAuthenticated($request)) {
            return redirect()->route('owner.home', ['lang' => $this->locale($request)]);
        }
        $this->deviceKey($request);
        $remembered = $request->cookie('caesar_account_code');

        return $this->page($request, 'login', ['accountCode' => is_string($remembered) && preg_match('/\AOWN-[0-9]+\z/D', $remembered) === 1 ? $remembered : '']);
    }

    public function start(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        if ($this->alreadyAuthenticated($request)) {
            return redirect()->route('owner.home', ['lang' => $this->locale($request)]);
        }

        return $this->perform($request, function () use ($request): RedirectResponse {
            $this->login->start($request->session(), $this->input($request, 'account_code', 64),
                $this->input($request, 'password', 1024), $request->boolean('remember'));

            return redirect()->route('login.verify', ['lang' => $this->locale($request)]);
        }, 'login');
    }

    public function secondFactor(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request): Response {
            $this->login->challenge($request->session());

            return $this->page($request, 'second-factor');
        });
    }

    public function complete(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        return $this->finish($request, false);
    }

    public function recover(#[SensitiveParameter] Request $request): Response|RedirectResponse
    {
        return $this->finish($request, true);
    }

    public function choice(Request $request): Response|RedirectResponse
    {
        return $this->perform($request, fn (): Response => $this->page($request, 'choice', [
            'sessions' => $this->login->choices($request->session()),
        ]));
    }

    public function revokeChoice(Request $request, string $id): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request, $id): RedirectResponse {
            $this->login->revokeForChoice($request->session(), (int) $id);

            return redirect()->route('login', ['lang' => $this->locale($request)])->with('status', __('login.restart_after_choice'));
        }, 'login.sessions');
    }

    private function finish(#[SensitiveParameter] Request $request, bool $recovery): Response|RedirectResponse
    {
        return $this->perform($request, function () use ($request, $recovery): RedirectResponse {
            $remember = $this->login->challenge($request->session());
            $device = $this->device($request);
            $result = $recovery
                ? $this->login->recover($request->session(), $this->input($request, 'recovery_code', 32), $device)
                : $this->login->complete($request->session(), $this->input($request, 'code', 6), $device);
            if ($result === 'choice') {
                return redirect()->route('login.sessions', ['lang' => $this->locale($request)]);
            }
            $owner = $this->sessions->current($request->session());
            if ($remember) {
                Cookie::queue(Cookie::make('caesar_account_code', $owner->account_code, 525600, '/', null, $request->isSecure(), true, false, 'lax'));
            } else {
                Cookie::queue(Cookie::forget('caesar_account_code'));
            }

            return redirect()->route('owner.home', ['lang' => $this->locale($request)]);
        });
    }

    private function alreadyAuthenticated(Request $request): bool
    {
        if (! $request->session()->has('owner_session')) {
            return false;
        }
        try {
            $this->sessions->current($request->session());

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    private function deviceKey(Request $request): string
    {
        $key = $request->cookie('caesar_device');
        if (! is_string($key) || preg_match('/\A[a-f0-9]{64}\z/D', $key) !== 1) {
            $key = bin2hex(random_bytes(32));
            Cookie::queue(Cookie::make('caesar_device', $key, 525600, '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $key;
    }

    private function device(Request $request): LoginDevice
    {
        $key = $this->deviceKey($request);
        $ua = mb_scrub((string) $request->userAgent());
        $ua = trim((string) preg_replace('/\s+/u', ' ', preg_replace('/\p{C}/u', '', $ua)));
        $ua = mb_substr($ua, 0, 255);
        $platform = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => __('login.unknown_device'),
        };
        $ip = $request->server('REMOTE_ADDR');
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw ValidationException::withMessages(['input' => __('login.invalid_input')]);
        }

        return new LoginDevice($key, mb_substr($platform, 0, 100), $ua === '' ? __('login.unknown_device') : $ua, $ip);
    }

    private function perform(#[SensitiveParameter] Request $request, callable $action, string $fallback = 'login.verify'): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        if ($this->alreadyAuthenticated($request)) {
            return redirect()->route('owner.home', ['lang' => $this->locale($request)]);
        }
        try {
            return $action();
        } catch (ValidationException $error) {
            $route = isset($error->errors()['login']) ? 'login' : $fallback;

            return redirect()->route($route, ['lang' => $this->locale($request)])->withErrors($error->errors());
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

    private function page(Request $request, string $view, array $data = []): Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return response()->view('identity.owner-login.'.$view, $data + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr']);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

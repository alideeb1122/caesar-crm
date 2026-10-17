<?php

namespace App\Http\Controllers;

use App\Identity\OwnerLogin;
use App\Identity\OwnerSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class OwnerLoginController extends Controller
{
    public function __construct(private readonly OwnerLogin $login, private readonly OwnerSessions $sessions) {}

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

    private function perform(Request $request, callable $action, string $fallback = 'login'): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        if ($request->session()->has('staff_session')) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }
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

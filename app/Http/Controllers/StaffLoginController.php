<?php

namespace App\Http\Controllers;

use App\Identity\StaffLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class StaffLoginController extends Controller
{
    public function __construct(private readonly StaffLogin $login) {}

    public function choice(Request $request): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        if ($request->session()->has('owner_session') || $request->session()->has('staff_session')) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }
        try {
            return $this->page($request, 'choice', ['sessions' => $this->login->choices($request->session())]);
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    public function revokeChoice(Request $request, string $id): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        if ($request->session()->has('owner_session') || $request->session()->has('staff_session')) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }
        try {
            $this->login->revokeForChoice($request->session(), (int) $id);
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }

        return redirect()->route('login', ['lang' => $this->locale($request)])->with('status', __('login.restart_after_choice'));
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

<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class StaffController extends Controller
{
    public function __construct(private readonly StaffSessions $sessions) {}

    public function home(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'home');
    }

    public function sessions(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'sessions');
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->sessions->logout($request->session());

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    public function revoke(Request $request, string $id): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $this->sessions->revokeOwn($request->session(), (int) $id);
        } catch (ValidationException $error) {
            return redirect()->route(isset($error->errors()['login']) ? 'login' : 'staff.sessions', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }

        return redirect()->route('staff.sessions', ['lang' => $this->locale($request)])->with('status', __('owner.revoked'));
    }

    public function revokeAll(Request $request): RedirectResponse
    {
        try {
            $this->sessions->revokeAll($request->session());
        } catch (ValidationException) {
            // Stale sessions cannot revoke anything; return safely to sign-in.
        }

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    public function status(Request $request): HttpResponse
    {
        try {
            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    public function activity(Request $request): HttpResponse
    {
        try {
            $this->sessions->touch($request->session());

            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    private function page(Request $request, string $view): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $data = $this->sessions->transactionAsCurrent($request->session(), function (object $user): array {
                return [
                    'user' => $user,
                    'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
                    'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
                ];
            });
            $data['sessions'] = $view === 'sessions' ? $this->sessions->listOwn($request->session()) : [];
            $this->sessions->touch($request->session());
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $locale])->withErrors($error->errors());
        }

        return response()->view('staff.'.$view, $data + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr']);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

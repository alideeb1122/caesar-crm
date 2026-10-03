<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class OwnerController extends Controller
{
    public function __construct(private readonly OwnerSessions $sessions) {}

    public function home(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'home', 'overview');
    }

    public function sessions(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'sessions', 'sessions');
    }

    public function workspace(Request $request, string $page): Response|RedirectResponse
    {
        return $this->page($request, 'workspace', $page);
    }

    public function status(Request $request): JsonResponse
    {
        try {
            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    public function activity(Request $request): JsonResponse
    {
        try {
            $this->sessions->touch($request->session());

            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    public function revoke(Request $request, string $id): RedirectResponse
    {
        try {
            $this->sessions->revokeOwn($request->session(), (int) $id);

            return redirect()->route('owner.sessions', ['lang' => $this->locale($request)])->with('status', __('owner.revoked'));
        } catch (ValidationException $error) {
            return redirect()->route('owner.sessions', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    public function revokeAll(Request $request): RedirectResponse
    {
        try {
            $this->sessions->revokeAll($request->session());
        } catch (ValidationException) {
            // Invalid sessions cannot revoke; their browser state has already been cleared.
        }

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->sessions->logout($request->session());

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    private function page(Request $request, string $view, string $current): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->sessions->touch($request->session());
            $owner = $this->sessions->current($request->session());
            $data = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'owner' => $owner, 'current' => $current];
            $data['overviewUrl'] = route('owner.home', ['lang' => $locale]);
            $data['sessionsUrl'] = route('owner.sessions', ['lang' => $locale]);
            $data['workspaceUrls'] = [];
            foreach (array_merge(...array_values(config('owner_workspace'))) as $pageKey) {
                $data['workspaceUrls'][$pageKey] = route('owner.page', ['page' => $pageKey, 'lang' => $locale]);
            }
            if ($view === 'sessions') {
                $data['sessions'] = $this->sessions->listOwn($request->session());
            }

            return response()->view('owner.'.$view, $data);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        }
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

<?php

namespace App\Http\Controllers\Concerns;

use App\ArgoWorkspace\Reach;
use App\ArgoWorkspace\WorkspaceAccess;
use App\Identity\AccountName;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * ARGO-SPACE-2: the shared shell of the Argo workspace screens for the Owner and staff areas. Reads build the reader's
 * Reach from the guarded session; writes run inside the reader's session transaction with a Reach read again there, so
 * a grant revoked or an account suspended mid-request writes nothing. The route's "area" default names the guard.
 */
trait ArgoSpacePages
{
    private function area(Request $request): string
    {
        return $request->route('area') === 'owner' ? 'owner' : 'staff';
    }

    private function locale(Request $request): string
    {
        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';
        app()->setLocale($locale);

        return $locale;
    }

    /** The reader's scope; staff without an active grant get 403. */
    private function reach(Request $request): Reach
    {
        $area = $this->area($request);
        $user = $request->attributes->get($area);
        $reach = $area === 'owner' ? Reach::owner((int) $user->id) : app(WorkspaceAccess::class)->reach((int) $user->id);
        abort_unless($reach->entered(), 403);

        return $reach;
    }

    private function screen(Request $request, Reach $reach, string $view, array $data): Response
    {
        $locale = $this->locale($request);
        $area = $this->area($request);

        return response()->view('argo-space.'.$view, $data + [
            'workspaceRole' => $area, 'workspaceUser' => $request->attributes->get($area), 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'reach' => $reach, 'languageUrl' => $request->fullUrlWithQuery(['lang' => $locale === 'ar' ? 'en' : 'ar']),
            'space' => fn (string $name, array $parameters = []): string => route($area.'.argo-space.'.$name, $parameters + ['lang' => $locale]),
            // The original figure format (en-US, up to two decimals); a missing figure is "—", never 0.
            'number' => fn (int|float|string|null $value): string => $value === null ? '—' : rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.'),
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * A write in the reader's session transaction: $action receives the fresh Reach, the actor id and display name. A
     * refused write goes back to $back with its messages and input; an ended session goes to sign-in.
     */
    private function write(Request $request, callable $action, string $back, callable|string $next, string $status): RedirectResponse
    {
        $locale = $this->locale($request);
        $area = $this->area($request);
        $run = function (object $user) use ($area, $action, $locale): mixed {
            $reach = $area === 'owner' ? Reach::owner((int) $user->id) : app(WorkspaceAccess::class)->reach((int) $user->id);
            abort_unless($reach->entered(), 403);

            return $action($reach, (int) $user->id, AccountName::display($user->display_name_ar ?? null, $user->display_name_en ?? null, $locale));
        };
        try {
            $result = $area === 'owner' ? app(OwnerSessions::class)->transactionAsCurrent($request->session(), $run)
                : app(StaffSessions::class)->transactionAsCurrent($request->session(), $run);
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($back)->withErrors($error->errors())->withInput($request->except(['_token', 'version']));
        }

        return redirect()->to(is_callable($next) ? $next($result) : $next)->with('status', __($status));
    }

    private function to(Request $request, string $name, array $parameters = []): string
    {
        return route($this->area($request).'.'.$name, $parameters + ['lang' => $this->locale($request)]);
    }
}

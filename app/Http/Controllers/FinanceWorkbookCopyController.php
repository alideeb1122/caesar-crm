<?php

namespace App\Http\Controllers;

use App\DepartmentReports\DepartmentDailyReports;
use App\Finance\FinanceWorkspaceAssets;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * FIN-V5-29: a Finance workbook copy sent with a department daily report, read-only, for the report's writers
 * (staff.daily-report.workbook*) and the Owner (owner.department-reports.workbook*). DepartmentDailyReports authorizes the
 * report exactly as for its other files; there is no save route for a copy, so nothing done in the viewer is stored.
 */
final class FinanceWorkbookCopyController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly StaffSessions $sessions, private readonly OwnerSessions $owners, private readonly DepartmentDailyReports $reports) {}

    public function writer(Request $request, string $id, string $copy): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return $this->guard($locale, function () use ($request, $id, $copy, $locale): Response {
            $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => ['user' => $user,
                'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
                'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key')]);
            $this->sessions->touch($request->session());
            $found = $this->reports->writerWorkbook($request->session(), (int) $id, (int) $copy);

            return $this->page('finance.workspace.copy', $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'catalogLanguageUrl' => route('staff.daily-report.workbook', ['id' => $id, 'copy' => $copy, 'lang' => $locale === 'ar' ? 'en' : 'ar'])],
                $found['copy'], route('staff.daily-report.workbook-data', ['id' => $id, 'copy' => $copy]), route('staff.daily-report.show', ['id' => $id, 'lang' => $locale]), $locale);
        });
    }

    public function writerData(Request $request, string $id, string $copy): Response|RedirectResponse
    {
        return $this->guard($this->locale($request), fn (): Response => $this->data($this->reports->writerWorkbook($request->session(), (int) $id, (int) $copy)));
    }

    public function owner(Request $request, string $id, string $copy): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);

        return $this->guard($locale, function () use ($request, $id, $copy, $locale): Response {
            $this->owners->touch($request->session());
            $shell = OwnerController::presentation($locale, $this->owners->current($request->session()), 'department-reports');
            $found = $this->reports->ownerWorkbook($request->session(), (int) $id, (int) $copy);

            return $this->page('finance.workspace.copy-owner', $shell + ['pageTitle' => $found['copy']['title'],
                'languageUrl' => route('owner.department-reports.workbook', ['id' => $id, 'copy' => $copy, 'lang' => $locale === 'ar' ? 'en' : 'ar'])],
                $found['copy'], route('owner.department-reports.workbook-data', ['id' => $id, 'copy' => $copy]), route('owner.department-reports.show', ['id' => $id, 'lang' => $locale]), $locale);
        });
    }

    public function ownerData(Request $request, string $id, string $copy): Response|RedirectResponse
    {
        return $this->guard($this->locale($request), function () use ($request, $id, $copy): Response {
            $this->owners->touch($request->session());

            return $this->data($this->reports->ownerWorkbook($request->session(), (int) $id, (int) $copy));
        });
    }

    private function page(string $view, array $shell, array $copy, string $data, string $back, string $locale): Response
    {
        return response()->view($view, $shell + ['copy' => $copy, 'backUrl' => $back, 'assets' => FinanceWorkspaceAssets::urls(),
            'clientConfig' => FinanceWorkspaceController::client($locale, 'view') + ['copy' => $copy, 'routes' => ['data' => $data]]], 200, self::NO_STORE);
    }

    private function data(array $found): Response
    {
        return response('{"copy":'.json_encode($found['copy'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).',"snapshot":'.$found['snapshot'].'}', 200,
            ['Content-Type' => 'application/json', 'X-Content-Type-Options' => 'nosniff'] + self::NO_STORE);
    }

    /** An ended session signs in again; a report or copy the caller may not read is a plain 404; a failure the static 503. */
    private function guard(string $locale, callable $action): Response|RedirectResponse
    {
        try {
            return $action();
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(404, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_workbook_copy_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('login', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

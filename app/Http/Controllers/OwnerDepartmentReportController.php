<?php

namespace App\Http\Controllers;

use App\DepartmentReports\DepartmentDailyReports;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * DEPARTMENT-DAILY-REPORTS: the Owner's read-only "departments' daily reports" (owner.department-reports.*): one date's
 * sent and missing departments with filters, one sent report as it was frozen, and its stored files. GET only; the service
 * authorizes the Owner session on every read, drafts never reach this area, and no Owner command exists.
 */
final class OwnerDepartmentReportController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const FILE_HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly OwnerSessions $owners, private readonly DepartmentDailyReports $reports) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->page($request, function (array $shell) use ($request): Response {
            $filters = array_filter(['date' => $request->query('date'), 'department' => $request->query('department')], fn (mixed $value): bool => is_string($value) && $value !== '');
            try {
                $day = $this->reports->ownerDay($request->session(), $filters['date'] ?? null, $filters['department'] ?? null);
                $invalid = null;
            } catch (ValidationException $error) {
                if (isset($error->errors()['login'])) {
                    throw $error;
                }
                $invalid = (string) collect($error->errors())->flatten()->first();
                $filters = [];
                $day = $this->reports->ownerDay($request->session(), null, null);
            }

            return response()->view('department-reports.owner-index', $shell + ['day' => $day, 'invalid' => $invalid, 'pageTitle' => __('department_reports.owner.title'),
                'languageUrl' => route('owner.department-reports.index', ['lang' => $this->other($shell['locale'])] + $filters)], 200, self::NO_STORE);
        });
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->page($request, function (array $shell) use ($request, $id): Response {
            $report = $this->reports->ownerReport($request->session(), (int) $id);

            return response()->view('department-reports.owner-show', $shell + ['report' => $report, 'pageTitle' => $report->payload['title'],
                'languageUrl' => route('owner.department-reports.show', ['id' => $id, 'lang' => $this->other($shell['locale'])])], 200, self::NO_STORE);
        });
    }

    public function file(Request $request, string $id, string $kind): BinaryFileResponse|RedirectResponse|Response
    {
        $file = null;
        $response = $this->page($request, function () use ($request, $id, $kind, &$file): Response {
            $file = $this->reports->ownerFile($request->session(), (int) $id, $kind);

            return response('');
        });

        return $file === null ? $response : response()->download($file['path'], $file['name'], self::FILE_HEADERS + ['Content-Type' => $file['mime']],
            ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /** The Owner shell, then the screen; an ended session goes to sign-in, an unknown report is 404, a failure the static 503. */
    private function page(Request $request, callable $screen): Response|RedirectResponse
    {
        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());

            return $screen(OwnerController::presentation($locale, $this->owners->current($request->session()), 'department-reports'));
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(404, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('owner_department_reports_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    private function other(string $locale): string
    {
        return $locale === 'ar' ? 'en' : 'ar';
    }
}

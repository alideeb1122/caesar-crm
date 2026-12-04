<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceDaySummaries;
use App\Attendance\AttendanceDaySummaryRenderer;
use App\Complaints\EmployeeComplaints;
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
 * HR-WORKSPACE: the Owner's read-only HR area (owner.hr.*): the archive of daily attendance summaries sent to them, and
 * every employee complaint as HR sees it, anonymous ones without any sender data (D-283). GET only; the services authorize
 * the Owner's own session on every read and download, and no Owner command exists for either. A failure logs only the
 * exception class, never complaint text.
 */
final class OwnerHrController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const FILE_HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly OwnerSessions $owners,
        private readonly AttendanceDaySummaries $summaries,
        private readonly EmployeeComplaints $complaints,
    ) {}

    public function summaries(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'summaries', function (array $shell) use ($request): Response {
            $page = $this->number($request->query('page'));
            $items = $this->summaries->forOwner($request->session(), $page);
            $items->withPath(route('owner.hr.summaries.index'))->appends(['lang' => $shell['locale']]);

            return response()->view('owner.hr-summaries', $shell + ['items' => $items, 'pageTitle' => __('hr_workspace.owner.summaries_title'),
                'languageUrl' => route('owner.hr.summaries.index', ['lang' => $this->other($shell['locale'])] + ($page > 1 ? ['page' => $page] : []))], 200, self::NO_STORE);
        });
    }

    public function summaryDownload(Request $request, string $id): BinaryFileResponse|RedirectResponse|Response
    {
        $file = null;
        $response = $this->page($request, 'summaries', function (array $shell) use ($request, $id, &$file): Response {
            $file = $this->summaries->ownerDownload($request->session(), (int) $id, $shell['locale']);

            return response('');
        });

        return $file === null ? $response : response()->download($file['path'], $file['name'], self::FILE_HEADERS + ['Content-Type' => AttendanceDaySummaryRenderer::MIME],
            ResponseHeaderBag::DISPOSITION_ATTACHMENT)->deleteFileAfterSend();
    }

    public function complaints(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'complaints', function (array $shell) use ($request): Response {
            $status = in_array($request->query('status'), EmployeeComplaints::STATUSES, true) ? $request->query('status') : null;
            $page = $this->number($request->query('page'));
            $items = $this->complaints->ownerInbox($request->session(), $status, $page);
            $context = $status === null ? [] : ['status' => $status];
            $items->withPath(route('owner.hr.complaints.index'))->appends(['lang' => $shell['locale']] + $context);

            return response()->view('owner.hr-complaints', $shell + ['items' => $items, 'status' => $status, 'pageTitle' => __('hr_workspace.owner.complaints_title'),
                'languageUrl' => route('owner.hr.complaints.index', ['lang' => $this->other($shell['locale'])] + $context + ($page > 1 ? ['page' => $page] : []))], 200, self::NO_STORE);
        });
    }

    public function complaint(Request $request, string $reference): Response|RedirectResponse
    {
        return $this->page($request, 'complaints', function (array $shell) use ($request, $reference): Response {
            $complaint = $this->complaints->ownerOne($request->session(), $reference);
            abort_if($complaint === null, 404, '', self::NO_STORE);

            return response()->view('owner.hr-complaint', $shell + ['complaint' => $complaint, 'pageTitle' => $complaint->reference,
                'languageUrl' => route('owner.hr.complaints.show', ['reference' => $reference, 'lang' => $this->other($shell['locale'])])], 200, self::NO_STORE);
        });
    }

    public function complaintAttachment(Request $request, string $reference): BinaryFileResponse|RedirectResponse|Response
    {
        $file = null;
        $response = $this->page($request, 'complaints', function () use ($request, $reference, &$file): Response {
            $file = $this->complaints->attachment($request->session(), $reference, 'owner');
            abort_if($file === null, 404, '', self::NO_STORE);

            return response('');
        });

        return $file === null ? $response : response()->download($file['path'], $file['name'], self::FILE_HEADERS + ['Content-Type' => $file['mime'],
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Caesar-File-Scan' => 'unscanned'], ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /** The Owner shell, then the screen; an ended session goes to sign-in, an unknown record is 404, a failure the static 503. */
    private function page(Request $request, string $tab, callable $screen): Response|RedirectResponse
    {
        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());
            $shell = OwnerController::presentation($locale, $this->owners->current($request->session()), 'hr') + ['hrTab' => $tab];

            return $screen($shell);
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(404, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('owner_hr_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    private function number(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,8}\z/', $value) === 1 ? (int) $value : 1;
    }

    private function other(string $locale): string
    {
        return $locale === 'ar' ? 'en' : 'ar';
    }
}

<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceDaySummaries;
use App\Attendance\AttendanceDaySummaryRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * HR-WORKSPACE "send today's summary" for the HR role (staff.attendance-summaries.*). AttendanceDaySummaries authorizes,
 * freezes, mails and serves; this controller maps the form and outcomes. The click returns to the HR home with the real
 * delivery outcome and the download of exactly that snapshot, which the page starts at once; a refused or failed attempt
 * returns with its message. A failure logs only the exception class and a reference.
 */
final class AttendanceDaySummaryController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private readonly AttendanceDaySummaries $summaries) {}

    public function store(Request $request): RedirectResponse
    {
        return $this->command($request, fn (): array => $this->summaries->send($request->session(), $request->input('idempotency_key')));
    }

    public function retry(Request $request, string $id): RedirectResponse
    {
        return $this->command($request, fn (): array => $this->summaries->retry($request->session(), (int) $id) + ['retried' => true]);
    }

    private function command(Request $request, callable $action): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $home = route('staff.home', ['lang' => $locale]).'#hr-today';
        try {
            $result = $action();
        } catch (ValidationException $error) {
            if (array_intersect(array_keys($error->errors()), ['login', 'session']) !== []) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return redirect()->to($home, 303)->with('summary_error', collect($error->errors())->flatten()->first());
        } catch (AuthorizationException) {
            abort(403, '', self::HEADERS);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = (string) Str::uuid();
            Log::warning('attendance_day_summary_failed', ['exception' => $error::class, 'reference' => $reference]);

            return redirect()->to($home, 303)->with('summary_error', __('hr_workspace.summary.failed', ['reference' => $reference]));
        }

        return redirect()->to($home, 303)->with('summary_result', $result);
    }

    public function download(Request $request, string $id): BinaryFileResponse|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $file = $this->summaries->download($request->session(), (int) $id, $locale);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            abort(404, '', self::HEADERS);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = (string) Str::uuid();
            Log::warning('attendance_day_summary_download_failed', ['exception' => $error::class, 'reference' => $reference]);

            return redirect()->to(route('staff.home', ['lang' => $locale]).'#hr-today', 303)
                ->with('summary_error', __('hr_workspace.summary.download_failed', ['reference' => $reference]));
        }

        return response()->download($file['path'], $file['name'], self::HEADERS + ['Content-Type' => AttendanceDaySummaryRenderer::MIME],
            ResponseHeaderBag::DISPOSITION_ATTACHMENT)->deleteFileAfterSend();
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
    }
}

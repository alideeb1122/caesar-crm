<?php

namespace App\Http\Controllers;

use App\Argo\ArgoReports;
use App\Argo\ArgoTickets;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * CRM-V5-22 screens of the internal Argo reports: the RESERVATIONS employee's form, list and detail (index, store, show,
 * file), and the heads' "Employee reports" tab with its responses and the reviewed escalation. ArgoReports authorizes every
 * read, command and download; this controller parses, maps outcomes and renders. A failure logs only the exception class.
 */
final class ArgoReportController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const FILE_HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; sandbox", 'Referrer-Policy' => 'no-referrer', 'X-Caesar-File-Scan' => 'unscanned'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly ArgoReports $reports,
        private readonly ArgoTickets $tickets,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, 'staff.argo-reports.index', 'argo.reports.index', fn (int $page) => $this->reports->mine($request->session(), $page));
    }

    public function inbox(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, 'staff.argo.reports.index', 'argo.reports.inbox', fn (int $page) => $this->reports->inbox($request->session(), $page));
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);

        return $this->command($request, route('staff.argo-reports.index', ['lang' => $locale]), ['title', 'description'], function () use ($request, $locale): array {
            $result = $this->reports->submit($request->session(), $request->input('idempotency_key'), $request->only(['title', 'description']), $request->file('attachments'));

            return [route('staff.argo-reports.show', ['reference' => $result['reference'], 'lang' => $locale]), __($result['replayed'] ? 'argo_reports.replayed' : 'argo_reports.submitted')];
        });
    }

    public function show(Request $request, string $reference): Response|RedirectResponse
    {
        return $this->detail($request, $reference, 'staff.argo-reports.show', 'argo.reports.show', fn (): ?object => $this->reports->mineOne($request->session(), $reference));
    }

    public function handle(Request $request, string $reference): Response|RedirectResponse
    {
        return $this->detail($request, $reference, 'staff.argo.reports.show', 'argo.reports.handle', fn (): ?object => $this->reports->handle($request->session(), $reference));
    }

    /** The escalation's review page: the original beside the English copy to be sent. Showing it sends nothing. */
    public function review(Request $request, string $reference): Response|RedirectResponse
    {
        return $this->detail($request, $reference, 'staff.argo.reports.review', 'argo.reports.escalate', fn (): ?object => $this->reports->handle($request->session(), $reference),
            fn (): array => ['readiness' => $this->tickets->readiness($request->session())]);
    }

    public function respond(Request $request, string $reference): Response|RedirectResponse
    {
        $target = route('staff.argo.reports.show', ['reference' => $reference, 'lang' => $this->locale($request)]);

        return $this->command($request, $target, ['kind', 'body'], function () use ($request, $reference, $target): array {
            $kind = $request->input('kind');
            $result = $this->reports->respond($request->session(), $reference, $kind, $request->input('idempotency_key'), $request->input('body'));

            return [$target, __($result === 'done' ? 'argo_reports.responded.'.$kind : 'argo_reports.replayed')];
        });
    }

    public function escalate(Request $request, string $reference): Response|RedirectResponse
    {
        $locale = $this->locale($request);

        return $this->command($request, route('staff.argo.reports.review', ['reference' => $reference, 'lang' => $locale]), ['title', 'description', 'attachments'], function () use ($request, $reference, $locale): array {
            $result = $this->reports->escalate($request->session(), $reference, $request->only(['title', 'description']), $request->input('attachments'), $request->input('reviewed'));

            return [route('staff.argo.show', ['reference' => $result['reference'], 'lang' => $locale]), __($result['replayed'] ? 'argo_reports.already_escalated' : 'argo_reports.escalated')];
        });
    }

    public function file(Request $request, string $reference, string $id): Response|RedirectResponse|BinaryFileResponse
    {
        return $this->download($request, fn (): ?array => $this->reports->mineFile($request->session(), $reference, (int) $id));
    }

    public function handlerFile(Request $request, string $reference, string $id): Response|RedirectResponse|BinaryFileResponse
    {
        return $this->download($request, fn (): ?array => $this->reports->handlerFile($request->session(), $reference, (int) $id));
    }

    private function listing(Request $request, string $route, string $view, callable $list): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $route, $view, $list): Response {
            $page = $this->page($request->query('page'));
            $items = $list($page);
            $items->withPath(route($route))->appends(['lang' => $shell['locale']]);

            return response()->view($view, $shell + ['items' => $items, 'idempotencyKey' => $this->key($request),
                'catalogLanguageUrl' => route($route, ['lang' => $this->other($shell['locale'])] + ($page > 1 ? ['page' => $page] : []))], 200, self::NO_STORE);
        });
    }

    private function detail(Request $request, string $reference, string $route, string $view, callable $find, ?callable $more = null): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $reference, $route, $view, $find, $more): Response {
            $report = $find();
            abort_if($report === null, 404, '', self::NO_STORE);

            return response()->view($view, $shell + ['report' => $report, 'idempotencyKey' => $this->key($request),
                'catalogLanguageUrl' => route($route, ['reference' => $reference, 'lang' => $this->other($shell['locale'])])] + ($more === null ? [] : $more()), 200, self::NO_STORE);
        });
    }

    private function download(Request $request, callable $find): Response|RedirectResponse|BinaryFileResponse
    {
        $file = null;
        $response = $this->read($request, function () use ($find, &$file): Response {
            $file = $find();
            abort_if($file === null, 404, '', self::NO_STORE);

            return response('');
        });

        return $file === null ? $response : response()->download($file['path'], $file['name'], self::FILE_HEADERS + ['Content-Type' => $file['mime']],
            ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /** A POST command: success redirects with its message, a refused input goes back with errors, a session loss to sign-in. */
    private function command(Request $request, string $back, array $keep, callable $action): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            [$target, $message] = $action();

            return redirect()->to($target, 303)->with('status', $message);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors())->withInput($request->only([...$keep, 'idempotency_key']));
        } catch (AuthorizationException $error) {
            abort_if($error->getCode() === 404, 404, '', self::NO_STORE);

            return $this->read($request, fn (array $shell): Response => throw $error);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            // The change may have been saved: never report success, keep the form key so a resubmission finds it.
            Log::warning('argo_report_command_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['form' => __('argo_reports.save_failed')])->withInput($request->only([...$keep, 'idempotency_key']));
        }
    }

    /** Session rejection goes to sign-in, an ineligible account gets the branded 403, a failure the static 503. */
    private function read(Request $request, callable $page): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale);

            return $page($shell);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException $error) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('argo.forbidden', $shell + ['message' => $error->getMessage(), 'catalogLanguageUrl' => route('staff.home', ['lang' => $this->other($locale)])], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('argo_reports_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    private function shell(Request $request, string $locale): array
    {
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'];
    }

    /** The form's idempotency key survives a refused submission, so a corrected resubmission is still one change. */
    private function key(Request $request): string
    {
        $old = $request->old('idempotency_key');

        return is_string($old) && preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $old) === 1 ? $old : bin2hex(random_bytes(16));
    }

    private function page(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,8}\z/', $value) === 1 ? (int) $value : 1;
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
    }

    private function other(string $locale): string
    {
        return $locale === 'ar' ? 'en' : 'ar';
    }
}

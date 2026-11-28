<?php

namespace App\Http\Controllers;

use App\Attendance\LeaveRequests;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * EMP-LEAVE screens for staff and the Owner, behind EnsureEmployeeLeaveEnabled. LeaveRequests authorizes every read and
 * command through LeaveAccess; this controller parses the bounded page/view values, maps outcomes and renders. One page per
 * area: an Employee's own history with the submission form, or the requests a head, HR or the Owner may see, each with the
 * decision form of the viewer's own stage only.
 */
final class AttendanceLeaveController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    private const INPUT = ['start_work_date', 'end_work_date', 'reason'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly LeaveRequests $leave,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, 'staff');
    }

    public function ownerIndex(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, 'owner');
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $back = route('staff.attendance.leave.index', ['lang' => $this->locale($request)]);

        return $this->command($request, 'staff', $back, self::INPUT, function () use ($request, $back): array {
            $this->leave->submit($request->session(), $request->input('idempotency_key'), $request->only(self::INPUT));

            return [$back, __('attendance_leave.submitted')];
        });
    }

    public function decide(Request $request, string $id): Response|RedirectResponse
    {
        return $this->decideIn($request, 'staff', $id);
    }

    public function ownerDecide(Request $request, string $id): Response|RedirectResponse
    {
        return $this->decideIn($request, 'owner', $id);
    }

    private function listing(Request $request, string $area): Response|RedirectResponse
    {
        return $this->read($request, $area, function (array $shell) use ($request, $area): Response {
            $page = $this->page($request->query('page'));
            $index = $this->leave->index($area, $request->session(), $request->query('view') === 'waiting' ? 'waiting' : 'all', $page);
            $context = $index['view'] === 'waiting' ? ['view' => 'waiting'] : [];
            $index['items']->withPath(route($area.'.attendance.leave.index'))->appends(['lang' => $shell['locale']] + $context);
            $language = route($area.'.attendance.leave.index', ['lang' => $this->other($shell['locale'])] + $context + ($page > 1 ? ['page' => $page] : []));

            return response()->view('attendance.leave.index', $shell + $index + [
                'area' => $area, 'idempotencyKey' => $this->key($request), 'catalogLanguageUrl' => $language, 'languageUrl' => $language,
            ], 200, self::NO_STORE);
        });
    }

    private function decideIn(Request $request, string $area, string $id): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        $back = route($area.'.attendance.leave.index', ['lang' => $locale] + ($request->input('view') === 'waiting' ? ['view' => 'waiting'] : [])).'#leave-'.(int) $id;

        return $this->command($request, $area, $back, [], function () use ($request, $area, $id, $back): array {
            $result = $this->leave->decide($area, $request->session(), (int) $id, $request->only(['decision', 'reason']));

            return [$back, __('attendance_leave.result.'.$result)];
        }, (int) $id);
    }

    /**
     * A POST command: success redirects with its message, a refused input goes back with errors (a decision's errors are kept
     * under its request), a session loss to sign-in.
     */
    private function command(Request $request, string $area, string $back, array $keep, callable $action, ?int $decision = null): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            [$target, $message] = $action();

            return redirect()->to($target, 303)->with('status', $message);
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (ValidationException $error) {
            if (array_intersect(array_keys($error->errors()), ['login', 'session']) !== []) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors(), $decision === null ? 'default' : 'leave_'.$decision)
                ->withInput($decision === null ? $request->only([...$keep, 'idempotency_key']) : ['decision_id' => (string) $decision, 'reason' => $request->input('reason')]);
        } catch (AuthorizationException) {
            return $this->read($request, $area, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('attendance_leave_command_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['form' => __('attendance_leave.save_failed')], $decision === null ? 'default' : 'leave_'.$decision)
                ->withInput($decision === null ? $request->only([...$keep, 'idempotency_key']) : []);
        }
    }

    /** Session rejection goes to sign-in, an ineligible account gets the attendance 403, a failure the static 503. */
    private function read(Request $request, string $area, callable $page): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = [];
        try {
            $shell = $area === 'owner' ? $this->ownerShell($request, $locale) : $this->shell($request, $locale);

            return $page($shell);
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            if ($shell === [] || $area === 'owner') {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('attendance.message', $shell + ['messageKey' => 'attendance_ui.denied', 'reference' => null, 'errors' => new ViewErrorBag],
                403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('attendance_leave_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route($area.'.home', ['lang' => $locale])], 503, self::NO_STORE);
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

        return $shell + $this->common($locale, 'staff') + ['shellLayout' => 'staff.layout'];
    }

    private function ownerShell(Request $request, string $locale): array
    {
        $this->owners->touch($request->session());

        return OwnerController::presentation($locale, $this->owners->current($request->session()), 'attendance') + $this->common($locale, 'owner')
            + ['shellLayout' => 'owner.layout'];
    }

    private function common(string $locale, string $area): array
    {
        return ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'routes' => $area.'.attendance.',
            'pageTitle' => __('attendance_leave.title'), 'catalogTitle' => __('attendance_leave.title')];
    }

    /** The form's idempotency key survives a refused submission, so a corrected resubmission is still one command. */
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

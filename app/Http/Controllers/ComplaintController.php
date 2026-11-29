<?php

namespace App\Http\Controllers;

use App\Complaints\EmployeeComplaints;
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
 * EMP-COMPLAINTS screens, staff area only (there is no Owner route). EmployeeComplaints authorizes every read and command
 * through ComplaintAccess; this controller parses the bounded page and status values, maps outcomes and renders. A failure
 * logs only the exception class, never the complaint text.
 */
final class ComplaintController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const INPUT = ['subject', 'body', 'identity'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly EmployeeComplaints $complaints,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request): Response {
            $page = $this->page($request->query('page'));
            $items = $this->complaints->mine($request->session(), $page);
            $items->withPath(route('staff.complaints.index'))->appends(['lang' => $shell['locale']]);

            return response()->view('complaints.index', $shell + ['items' => $items, 'idempotencyKey' => $this->key($request),
                'catalogLanguageUrl' => route('staff.complaints.index', ['lang' => $this->other($shell['locale'])] + ($page > 1 ? ['page' => $page] : []))], 200, self::NO_STORE);
        });
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        $back = route('staff.complaints.index', ['lang' => $locale]);

        return $this->command($request, $back, self::INPUT, function () use ($request, $locale): array {
            $reference = $this->complaints->submit($request->session(), $request->input('idempotency_key'), $request->only(self::INPUT));

            return [route('staff.complaints.show', ['reference' => $reference, 'lang' => $locale]), __('complaints.submitted')];
        });
    }

    public function show(Request $request, string $reference): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $reference): Response {
            $complaint = $this->complaints->mineOne($request->session(), $reference);
            abort_if($complaint === null, 404, '', self::NO_STORE);

            return response()->view('complaints.show', $shell + ['complaint' => $complaint,
                'catalogLanguageUrl' => route('staff.complaints.show', ['reference' => $reference, 'lang' => $this->other($shell['locale'])])], 200, self::NO_STORE);
        });
    }

    public function inbox(Request $request): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request): Response {
            $status = in_array($request->query('status'), EmployeeComplaints::STATUSES, true) ? $request->query('status') : null;
            $page = $this->page($request->query('page'));
            $items = $this->complaints->inbox($request->session(), $status, $page);
            $context = $status === null ? [] : ['status' => $status];
            $items->withPath(route('staff.complaints.hr.index'))->appends(['lang' => $shell['locale']] + $context);

            return response()->view('complaints.hr-index', $shell + ['items' => $items, 'status' => $status,
                'catalogLanguageUrl' => route('staff.complaints.hr.index', ['lang' => $this->other($shell['locale'])] + $context + ($page > 1 ? ['page' => $page] : []))], 200, self::NO_STORE);
        });
    }

    public function handle(Request $request, string $reference): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $reference): Response {
            $complaint = $this->complaints->handle($request->session(), $reference);
            abort_if($complaint === null, 404, '', self::NO_STORE);

            return response()->view('complaints.hr-show', $shell + ['complaint' => $complaint,
                'catalogLanguageUrl' => route('staff.complaints.hr.show', ['reference' => $reference, 'lang' => $this->other($shell['locale'])])], 200, self::NO_STORE);
        });
    }

    public function step(Request $request, string $reference, string $command): Response|RedirectResponse
    {
        $target = route('staff.complaints.hr.show', ['reference' => $reference, 'lang' => $this->locale($request)]);

        return $this->command($request, $target, ['reply'], function () use ($request, $reference, $command, $target): array {
            $result = $this->complaints->command($request->session(), $reference, $command, $request->only('reply'));

            return [$target, __($result === 'done' ? 'complaints.step_saved.'.$command : 'complaints.step_already')];
        });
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
        } catch (AuthorizationException) {
            return $this->read($request, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('complaint_command_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['form' => __('complaints.save_failed')])->withInput($request->only([...$keep, 'idempotency_key']));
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
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('complaints.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $this->other($locale)]),
            ], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('complaints_unavailable', ['exception' => $error::class]);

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

    /** The form's idempotency key survives a refused submission, so a corrected resubmission is still one complaint. */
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

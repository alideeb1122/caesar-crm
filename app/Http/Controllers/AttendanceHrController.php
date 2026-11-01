<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceCorrections;
use App\Attendance\AttendanceHrInput;
use App\Attendance\AttendanceHrScreens;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use UnexpectedValueException;

/**
 * ATT2-HR screens (D-271, D-273 to D-277): the HR role reviews pending sessions, opens one session and corrects it, or adds a
 * missing period. Staff routes only; the Owner, heads and employees have no route here and AttendanceHrScreens and
 * AttendanceCorrections recheck the real session on every read and command. Native forms post Damascus wall times, mapped
 * strictly to UTC instants; each shown intent keeps one attempt key. Before a command runs, its exact normalized request is
 * saved in the HR account's own session store (outside the domain transaction) and only removed by a returned adjustment or
 * a definite refusal: a lost answer or an interrupted request leaves it for HR to check or retry; nothing is retried by itself.
 */
final class AttendanceHrController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    private const PENDING = 'attendance_hr.pending';

    private const KEY = '/\A[A-Za-z0-9-]{16,64}\z/';

    private const ID = '/\A[1-9][0-9]{0,17}\z/';

    private const OLD_FIELDS = ['command', 'idempotency_key', 'session_id', 'version', 'user_id', 'department_id', 'type',
        'start_at', 'end_at', 'start_shown', 'end_shown', 'reason', 'attest', 'confirm'];

    /** One opaque reference per request for unexpected failures, shown to the reader and logged with the class. */
    private ?string $reference = null;

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly AttendanceHrScreens $screens,
        private readonly AttendanceCorrections $corrections,
    ) {}

    /** The pending-review queue. */
    public function index(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $page = $request->query('page', '1');
            if (! is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/', $page) !== 1) {
                return $this->message($shell, 'attendance_hr_ui.request_invalid', 422);
            }
            $list = $this->guarded(fn (): array => $this->screens->pending($request->session(), (int) $page));

            return $this->view('attendance-hr.index', $shell + ['list' => $list === false ? null : $list,
                'catalogLanguageUrl' => route('staff.attendance-hr.index', ['lang' => $shell['otherLocale'], 'page' => $page])], $list === false ? 503 : 200);
        });
    }

    /** One session: original and effective facts, its sourced history and only the actions its status allows. */
    public function show(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $id = $request->query('id');
            if (! is_string($id) || preg_match(self::ID, $id) !== 1) {
                return $this->message($shell, 'attendance_hr_ui.request_invalid', 422);
            }
            try {
                $detail = $this->screens->detail($request->session(), (int) $id);
            } catch (AuthorizationException) {
                // The viewer was just confirmed as HR, which sees every session: the identifier names none.
                return $this->message($shell, 'attendance_hr_ui.not_found', 404);
            }

            return $this->view('attendance-hr.show', $shell + $detail + ['forms' => $this->sessionForms($request, $detail['row']),
                'catalogLanguageUrl' => route('staff.attendance-hr.session', ['lang' => $shell['otherLocale'], 'id' => $id])]);
        });
    }

    /** The missing-period form: choose the person first (GET), then the department, period, type, reason and attestation. */
    public function add(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $user = $request->query('user', '');
            $search = $request->query('q', '');
            $errors = [];
            if (! is_string($user) || ($user !== '' && preg_match(self::ID, $user) !== 1)) {
                $errors['user'] = [__('attendance_ui.user_invalid')];
                $user = '';
            }
            $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
            $session = $request->session();
            $people = $this->guarded(fn (): array => $this->screens->people($session, $search, $user === '' ? null : (int) $user));
            if (is_array($people) && $user !== '' && $people['chosen'] === null) {
                $errors['user'] = [__('attendance_ui.user_invalid')];
            }
            $chosen = is_array($people) ? $people['chosen'] : null;
            $departments = $chosen === null ? [] : $this->guarded(fn (): array => $this->screens->departments($session));
            $unavailable = $people === false || $departments === false;

            return $this->view('attendance-hr.add', $shell + [
                'values' => ['user' => $chosen === null ? '' : (string) $chosen->id, 'q' => $search],
                'chosen' => $chosen, 'choices' => is_array($people) ? $people['choices'] : [], 'auxUnavailable' => $unavailable,
                'departments' => is_array($departments) ? $departments : [], 'filterErrors' => $this->bag($errors),
                'form' => $chosen === null ? null : $this->form($request, ['command' => 'add_session', 'user_id' => (string) $chosen->id]),
                'catalogLanguageUrl' => route('staff.attendance-hr.add', array_filter(['lang' => $shell['otherLocale'], 'user' => $user, 'q' => $search])),
            ], $unavailable ? 503 : ($errors === [] ? 200 : 422));
        });
    }

    /** Bounded person choices for the missing-period combobox: staff accounts with or without attendance, never the Owner. */
    public function options(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $search = $request->query('q');
        $search = is_string($search) ? trim($search) : '';
        if (mb_strlen($search) < 2 || mb_strlen($search) > 100) {
            return response()->json(['message' => __('attendance_ui.search_short')], 422, self::HEADERS);
        }
        try {
            $rows = $this->screens->people($request->session(), $search)['choices'];
        } catch (ValidationException $error) {
            return response()->json(['message' => __($this->sessionEnded($error) ? 'login.reauthenticate' : 'attendance_ui.search_short')],
                $this->sessionEnded($error) ? 401 : 422, self::HEADERS);
        } catch (AuthorizationException) {
            return response()->json(['message' => __('attendance_ui.denied')], 403, self::HEADERS);
        } catch (Throwable $error) {
            $reference = $this->failed($error, 'attendance_hr_options_unavailable');

            return response()->json(['message' => __('attendance_ui.check_failed').' '.__('attendance_ui.reference', ['reference' => $reference]),
                'reference' => $reference], 503, self::HEADERS);
        }

        return response()->json(['items' => array_map(fn (object $row): array => ['id' => (int) $row->id, 'label' => AttendanceController::label($row, $locale)], $rows)],
            200, self::HEADERS);
    }

    /** D-273/D-274: a new start and/or end; a field left as shown is not sent, so its exact effective time is kept. */
    public function correctTime(Request $request): RedirectResponse
    {
        return $this->submit($request, 'correct_time', function () use ($request): array {
            // Only a time changed from the one shown is sent, so an untouched one keeps its exact effective instant.
            $changed = array_filter(['start_at_utc' => 'start_at', 'end_at_utc' => 'end_at'],
                fn (string $field): bool => $this->text($request, $field) !== $this->text($request, substr($field, 0, -2).'shown'));
            [$input, $errors] = $this->timed($request, $this->target($request) + ['reason' => $this->text($request, 'reason')], $changed);

            return [$input, $errors === [] && $changed === [] ? ['start_at' => [__('attendance_hr_ui.unchanged')]] : $errors];
        });
    }

    public function addExit(Request $request): RedirectResponse
    {
        return $this->submit($request, 'add_exit', fn (): array => $this->timed($request,
            $this->target($request) + ['reason' => $this->text($request, 'reason')], ['end_at_utc' => 'end_at']));
    }

    /** D-275: the actual exit is always explicit; the automatic closure stays recorded. */
    public function approveAutoClose(Request $request): RedirectResponse
    {
        return $this->submit($request, 'approve_auto_close', fn (): array => $this->timed($request,
            $this->target($request) + ['reason' => $this->text($request, 'reason')], ['actual_end_at_utc' => 'end_at']));
    }

    /** D-276: voiding is confirmed inline in the same form; the confirmation itself is not part of the command. */
    public function voidSession(Request $request): RedirectResponse
    {
        return $this->submit($request, 'void_session', fn (): array => [$this->target($request) + ['reason' => $this->text($request, 'reason')],
            $request->input('confirm') === '1' ? [] : ['confirm' => [__('attendance_hr_ui.confirm_required')]]]);
    }

    /** D-277: an explicit person, historical department, period, type, reason and the attestation for this period only. */
    public function addSession(Request $request): RedirectResponse
    {
        return $this->submit($request, 'add_session', function () use ($request): array {
            [$input, $errors] = $this->timed($request, ['user_id' => $this->text($request, 'user_id'), 'department_id' => $this->text($request, 'department_id'),
                'type' => $this->text($request, 'type'), 'eligible_attestation' => $request->input('attest') === '1', 'reason' => $this->text($request, 'reason')],
                // Laravel normalizes a blank native field to null; arrays/numbers are not a blank optional end.
                ['start_at_utc' => 'start_at'] + (in_array($request->input('end_at'), [null, ''], true) ? [] : ['end_at_utc' => 'end_at']));
            if (preg_match(self::ID, $input['department_id']) !== 1) {
                $errors['department_id'] = [__('attendance_hr_ui.department_required')];
            }
            if (! in_array($input['type'], ['regular', 'overtime'], true)) {
                $errors['type'] = [__('attendance_hr_ui.type_required')];
            }
            if (! $input['eligible_attestation']) {
                $errors['attest'] = [__('attendance.attestation_required')];
            }

            return [$input, $errors];
        });
    }

    /** The stored unknown request only: check its outcome, or send exactly the same request again under the same key. */
    public function pending(Request $request): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $index = route('staff.attendance-hr.index', ['lang' => $locale]);
        try {
            $pending = $this->pendingFor($request, $this->account($request));
        } catch (Throwable $error) {
            return $this->failure($request, $error, ['back' => $index], 'attendance_ui.check_failed');
        }
        $action = $request->input('action');
        if ($pending === null || $request->input('idempotency_key') !== $pending['key'] || ! in_array($action, ['check', 'retry'], true)) {
            return redirect()->to($index, 303)->withErrors(['command' => [__('attendance_hr_ui.pending_gone')]]);
        }
        if ($action === 'retry') {
            return $this->run($request, $pending);
        }
        try {
            $outcome = $this->corrections->attempt($request->session(), $pending['command'], $pending['key']);
        } catch (Throwable $error) {
            return $this->failure($request, $error, $pending, 'attendance_ui.check_failed');
        }
        if ($outcome === null) {
            return redirect()->to($pending['back'], 303)->withErrors(['command' => [__('attendance_ui.not_found_yet')]]);
        }

        return $this->succeeded($request, $outcome, 'attendance_hr_ui.recorded');
    }

    /** Maps one form; a mapping error returns with the input (same key), never reaching the command. */
    private function submit(Request $request, string $command, callable $map): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $back = $command === 'add_session'
            ? route('staff.attendance-hr.add', ['lang' => $locale, 'user' => $this->text($request, 'user_id')]).'#attendance-hr-actions'
            : route('staff.attendance-hr.session', ['lang' => $locale, 'id' => $this->text($request, 'session_id')]).'#attendance-hr-actions';
        $old = ['command' => $command] + array_map(fn (mixed $value): string => mb_substr($value, 0, 1000),
            array_filter($request->only(self::OLD_FIELDS), 'is_string'));
        [$input, $errors] = $map();
        if ($errors !== []) {
            return redirect()->to($back, 303)->withErrors($errors)->withInput($old);
        }
        $key = $request->input('idempotency_key');

        return $this->run($request, ['command' => $command, 'key' => is_string($key) ? $key : '', 'input' => $input, 'back' => $back, 'old' => $old]);
    }

    /**
     * Runs one intent (command, key, normalized input, back URL; old form input when it came from a form). A different stored
     * intent of this account must be resolved first; the same one (its retry or a resubmitted old tab) runs under its key.
     */
    private function run(Request $request, array $intent): RedirectResponse
    {
        try {
            $account = $this->account($request);
            if (in_array(config('session.driver'), ['cookie', 'array'], true)) {
                throw new LogicException('HR corrections require server-side persistent sessions.');
            }
        } catch (Throwable $error) {
            return $this->failure($request, $error, $intent, 'attendance_ui.unavailable');
        }
        $same = array_intersect_key($intent, array_flip(['command', 'key', 'input']));
        $stored = $this->pendingFor($request, $account);
        if ($stored !== null && array_intersect_key($stored, $same) != $same) {
            return redirect()->to($intent['back'], 303)->withErrors(['command' => [__('attendance_hr_ui.pending_first')]])->withInput($intent['old'] ?? []);
        }
        // Saved now, outside the domain transaction: a committed command whose answer is lost still leaves this exact intent.
        $request->session()->put(self::PENDING, ['account' => $account] + $same + ['back' => $intent['back']]);
        $request->session()->save();
        $method = ['correct_time' => 'correctTime', 'add_session' => 'addSession', 'add_exit' => 'addExit',
            'approve_auto_close' => 'approveAutoClose', 'void_session' => 'voidSession'][$intent['command']];
        try {
            $result = $this->corrections->{$method}($request->session(), $intent['key'], $intent['input']);
            // Success is only a returned adjustment with its current session; anything else is an unknown outcome.
            if (! is_array($result['adjustment'] ?? null) || ! is_int($result['adjustment']['id'] ?? null) || ! is_int($result['session']['id'] ?? null)) {
                throw new UnexpectedValueException('Attendance correction returned no adjustment.');
            }
        } catch (Throwable $error) {
            if ($error instanceof ValidationException && ! $this->sessionEnded($error)) {
                // A definite refusal: nothing was applied, so the stored intent is resolved.
                $request->session()->forget(self::PENDING);
            }

            return $this->failure($request, $error, $intent, 'attendance_hr_ui.outcome_unknown');
        }

        return $this->succeeded($request, $result, $result['replayed'] ? 'attendance_ui.replayed' : 'attendance_hr_ui.done.'.$intent['command']);
    }

    /** The stored intent of this account only; one left by another account in the same browser session is discarded. */
    private function pendingFor(Request $request, int $account): ?array
    {
        $pending = $request->session()->get(self::PENDING);
        if (is_array($pending) && ($pending['account'] ?? null) === $account) {
            return $pending;
        }
        $request->session()->forget(self::PENDING);

        return null;
    }

    /** The current staff account, rechecked; an ended session is refused before anything is stored or read. */
    private function account(Request $request): int
    {
        return $this->sessions->transactionAsCurrent($request->session(), fn (object $user): int => (int) $user->id);
    }

    private function succeeded(Request $request, array $result, string $message): RedirectResponse
    {
        $request->session()->forget(self::PENDING);
        $request->session()->flash('status', __($message));

        return redirect()->to(route('staff.attendance-hr.session', ['lang' => $this->locale($request), 'id' => $result['session']['id']]), 303);
    }

    private function failure(Request $request, Throwable $error, array $intent, string $unknown): RedirectResponse
    {
        $back = $intent['back'];
        if ($error instanceof ValidationException) {
            if ($this->sessionEnded($error)) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors())->withInput($intent['old'] ?? []);
        }
        if ($error instanceof AuthorizationException) {
            abort(403, '', self::HEADERS);
        }
        if ($error instanceof HttpExceptionInterface) {
            throw $error;
        }
        $reference = $this->failed($error, 'attendance_hr_command_unavailable');

        return redirect()->to($back, 303)->withErrors(['command' => [__($unknown).' '.__('attendance_ui.reference', ['reference' => $reference])]]);
    }

    /** The fixed intent of the shown session for each action its status allows (the same statuses the commands accept). */
    private function sessionForms(Request $request, object $row): array
    {
        $actions = match ($row->status) {
            'open' => ['correct_time', 'add_exit', 'void_session'],
            'pending_review' => ['approve_auto_close', 'correct_time', 'void_session'],
            'completed' => ['correct_time', 'void_session'],
            default => [],
        };
        $forms = [];
        foreach ($actions as $command) {
            $forms[$command] = $this->form($request, ['command' => $command, 'session_id' => (string) $row->id, 'version' => (string) $row->version]);
        }

        return $forms;
    }

    /** A rejected submission of the same intent keeps its key; any other intent gets a new one. */
    private function form(Request $request, array $intent): array
    {
        $old = $request->session()->getOldInput();
        $same = array_intersect_key($old, $intent) == $intent && is_string($old['idempotency_key'] ?? null) && preg_match(self::KEY, $old['idempotency_key']) === 1;

        return $intent + ['idempotency_key' => $same ? $old['idempotency_key'] : bin2hex(random_bytes(16)), 'old' => $same ? $old : []];
    }

    private function target(Request $request): array
    {
        return ['session_id' => $this->text($request, 'session_id'), 'version' => $this->text($request, 'version')];
    }

    /** Adds each Damascus time field to $input as its UTC instant (input key => field); returns [input, field errors]. */
    private function timed(Request $request, array $input, array $times): array
    {
        $errors = [];
        foreach ($times as $key => $field) {
            $utc = AttendanceHrInput::utc($request->input($field));
            if ($utc === null) {
                $errors[$field] = [__('attendance_hr_ui.time_invalid')];
            } else {
                $input[$key] = $utc;
            }
        }

        return [$input, $errors];
    }

    /** A submitted string field; anything else becomes empty, so the command refuses it rather than guessing. */
    private function text(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }

    /** HR shell and HR viewer, then the screen; an ended session goes to login, any other account sees 403. */
    private function screen(Request $request, callable $action): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = null;
        try {
            $shell = $this->shell($request, $locale);
            $this->screens->viewer($request->session());

            return $action($shell + ['pending' => $this->pendingFor($request, (int) $shell['user']->id), 'commandErrors' => $this->commandErrors($request)]);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error) || $shell === null) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return $this->message($shell, 'attendance_hr_ui.request_invalid', 422);
        } catch (AuthorizationException) {
            return $shell === null ? redirect()->route('login', ['lang' => $locale]) : $this->message($shell, 'attendance_ui.denied', 403);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            if ($shell === null) {
                throw $error;
            }
            $this->failed($error, 'attendance_hr_read_unavailable');

            return $this->message($shell, 'attendance_ui.unavailable', 503);
        }
    }

    /** The same staff shell as the attendance screens, after the same current-session checks. */
    private function shell(Request $request, string $locale): array
    {
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'otherLocale' => $locale === 'ar' ? 'en' : 'ar',
            'routes' => 'staff.attendance-hr.', 'pageTitle' => __('attendance_hr_ui.title'), 'catalogTitle' => __('attendance_hr_ui.title'),
            'asOwner' => false, 'shellLayout' => 'staff.layout'];
    }

    /** Runs a read; an unexpected failure is logged by class only and reported as unavailable (false), never as empty. */
    private function guarded(callable $read): mixed
    {
        try {
            return $read();
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->failed($error, 'attendance_hr_read_unavailable');

            return false;
        }
    }

    /** Logs an unexpected failure by class and one opaque reference only (no SQL, payload or message), shown to the reader. */
    private function failed(Throwable $error, string $log): string
    {
        $this->reference ??= (string) Str::uuid();
        Log::warning($log, ['exception' => $error::class, 'reference' => $this->reference]);

        return $this->reference;
    }

    private function message(array $shell, string $key, int $status): Response
    {
        return $this->view('attendance-hr.message', $shell + ['messageKey' => $key, 'reference' => $this->reference, 'errors' => new ViewErrorBag], $status);
    }

    private function view(string $view, array $data, int $status = 200): Response
    {
        return response()->view($view, $data + ['reference' => $this->reference], $status, self::HEADERS);
    }

    private function commandErrors(Request $request): MessageBag
    {
        $bag = $request->session()->get('errors');

        return $bag instanceof ViewErrorBag ? $bag->getBag('default') : new MessageBag;
    }

    private function bag(array $errors): ViewErrorBag
    {
        return (new ViewErrorBag)->put('default', new MessageBag($errors));
    }

    private function sessionEnded(ValidationException $error): bool
    {
        return array_intersect(array_keys($error->errors()), ['login', 'session']) !== [];
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

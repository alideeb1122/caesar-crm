<?php

namespace App\Http\Controllers;

use App\Calendar\CalendarChanges;
use App\Calendar\CalendarEvents;
use App\Calendar\CalendarFeed;
use App\Calendar\CalendarInput;
use App\Calendar\CalendarScreens;
use App\Calendar\GoogleMeet\GoogleMeetLinks;
use App\Calendar\GoogleMeet\GoogleMeetSync;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * S-12-CAL3 calendar screens for staff and the Owner. The Owner's routes (owner.calendar.*) use the Owner session and shell;
 * the same actions serve both because every read and command goes through CalendarFeed, CalendarEvents, CalendarChanges and
 * CalendarScreens, which recheck the real session, role, department and management right themselves. This controller only
 * maps native form fields to the documented command payloads and renders. Missing and hidden events share one 404.
 */
final class CalendarController extends Controller
{
    public const ID = '[1-9][0-9]{0,17}';

    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    /** The purchased view colours per label (Vuexy bg-label-*); presentation only. */
    public const COLORS = ['business' => 'primary', 'administrative' => 'info', 'occasion' => 'success', 'other' => 'secondary', 'meeting' => 'warning'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly CalendarFeed $feed,
        private readonly CalendarScreens $screens,
    ) {}

    /** The purchased month/week/day/list calendar, over a native month list that works without JavaScript. */
    public function index(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            $errors = [];
            $date = $this->date($request->query('date'));
            if ($request->query('date') !== null && $date === null) {
                $errors['date'] = [__('calendar_ui.date_invalid')];
            }
            $label = $request->query('label');
            if ($label !== null && $label !== '' && ! in_array($label, CalendarInput::LABELS, true)) {
                $errors['label'] = [__('calendar_ui.label_invalid')];
            }
            $label = in_array($label, CalendarInput::LABELS, true) ? $label : null;
            $month = ($date ?? $this->today())->modify('first day of this month');
            $context = ['date' => $month->format('Y-m-d')] + ($label === null ? [] : ['label' => $label]);
            $status = 200;
            $range = $this->range($month, $label, $request->query('page'));
            try {
                $items = $shell['asOwner'] ? $this->feed->forOwner($request->session(), $range) : $this->feed->forStaff($request->session(), $range);
                $items->withPath(route($shell['routes'].'index'))->appends(['lang' => $shell['locale']] + $context);
            } catch (ValidationException|AuthorizationException $error) {
                throw $error;
            } catch (Throwable $error) {
                // A failed read is shown as unavailable, never as an empty calendar.
                Log::warning('calendar_read_unavailable', ['exception' => $error::class]);
                $items = null;
                $status = 503;
            }

            return $this->view('calendar.index', $shell + [
                'items' => $items, 'month' => $month, 'label' => $label, 'today' => $this->today()->format('Y-m-d'),
                'errors' => $this->bag($errors),
                'catalogLanguageUrl' => route($shell['routes'].'index', ['lang' => $shell['otherLocale']] + $context),
            ], $status);
        });
    }

    /** JSON pages of CalendarFeed for the purchased calendar; times are Damascus wall times, never browser conversions. */
    public function feed(Request $request): JsonResponse
    {
        app()->setLocale($this->locale($request));
        $owner = $this->asOwner($request);
        $filters = ['from' => $request->query('from'), 'until' => $request->query('until')];
        if (is_string($request->query('label')) && $request->query('label') !== '') {
            $filters['label'] = $request->query('label');
        }
        if ($request->query('page') !== null) {
            $filters['page'] = $this->number($request->query('page')) ?? 0;
        }
        try {
            $this->touch($request, $owner);
            $page = $owner ? $this->feed->forOwner($request->session(), $filters) : $this->feed->forStaff($request->session(), $filters);
        } catch (Throwable $error) {
            return $this->jsonError($error, 'calendar_feed_unavailable');
        }
        $routes = $owner ? 'owner.calendar.' : 'staff.calendar.';

        return response()->json([
            'data' => $page->getCollection()->map(fn (object $event): array => [
                'id' => (int) $event->id, 'title' => $event->title, 'label' => $event->label, 'all_day' => (int) $event->all_day === 1,
                'start_date' => $event->start_date, 'end_date' => $event->end_date,
                'starts_at' => $event->starts_at_utc === null ? null : $this->local($event->starts_at_utc)->format('Y-m-d\TH:i:s'),
                'ends_at' => $event->ends_at_utc === null ? null : $this->local($event->ends_at_utc)->format('Y-m-d\TH:i:s'),
                'url' => route($routes.'show', ['id' => $event->id, 'lang' => $this->locale($request)]),
            ])->all(),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ], 200, self::HEADERS);
    }

    /** Bounded, searchable recipient choices for the publishing form; publishers only. */
    public function options(Request $request): JsonResponse
    {
        app()->setLocale($this->locale($request));
        $owner = $this->asOwner($request);
        $kind = $request->query('kind');
        if (! in_array($kind, CalendarScreens::KINDS, true)) {
            return response()->json(['message' => __('calendar_ui.options_invalid')], 422, self::HEADERS);
        }
        try {
            $this->touch($request, $owner);
            $page = $this->screens->options($request->session(), $owner, $kind, $this->search($request->query('q')), $this->number($request->query('page')) ?? 1);
        } catch (Throwable $error) {
            return $this->jsonError($error, 'calendar_options_unavailable');
        }
        $locale = $this->locale($request);

        return response()->json([
            'data' => $page->getCollection()->map(fn (object $row): array => ['id' => (int) $row->id, 'label' => self::choiceLabel($row, $locale)])->all(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ], 200, self::HEADERS);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request): Response {
            abort_unless($shell['canPublish'], 403);
            $date = ($this->date($request->query('date')) ?? $this->today())->format('Y-m-d');

            return $this->form($request, $shell, null, [
                'title' => '', 'location' => '', 'description' => '', 'url' => '', 'label' => 'business',
                'audience' => $shell['viewer']->role === 'department_head' ? 'departments' : 'company',
                'department_ids' => $shell['viewer']->role === 'department_head' ? [$shell['viewer']->department_id] : [], 'user_ids' => [],
                'all_day' => '0', 'start_date' => $date, 'end_date' => $date, 'starts_at' => $date.'T09:00', 'ends_at' => $date.'T10:00',
                'start_now' => '0',
            ]);
        });
    }

    public function store(Request $request): RedirectResponse
    {
        $owner = $this->asOwner($request);
        $back = route($this->routes($request).'create', ['lang' => $this->locale($request)]);

        return $this->command($request, $back, function () use ($request, $owner): array {
            $key = $request->input('idempotency_key');
            $key = is_string($key) ? $key : '';
            $events = app(CalendarEvents::class);
            $draft = $this->startNow($request, $key, $this->draft($request));

            return $owner ? $events->createForOwner($request->session(), $key, $draft)
                : $events->createForStaff($request->session(), $key, $draft);
        }, 'calendar_ui.created');
    }

    /**
     * CAL-GOOGLE-MEET "start now" for a timed appointment: the start is the current Damascus minute and the chosen duration is
     * kept (one hour when none is valid). The minute is remembered per attempt key, so a retried submission replays the same
     * appointment instead of conflicting with a later minute.
     */
    private function startNow(Request $request, string $key, array $draft): array
    {
        if ($request->input('start_now') !== '1' || ($draft['all_day'] ?? null) !== '0') {
            return $draft;
        }
        $remembered = $request->session()->get('calendar_start_now');
        $start = is_array($remembered) && ($remembered['key'] ?? null) === $key && is_string($remembered['at'] ?? null)
            ? $remembered['at'] : (new DateTimeImmutable('now', new DateTimeZone(CalendarInput::TIMEZONE)))->format('Y-m-d\TH:i');
        $request->session()->put('calendar_start_now', ['key' => $key, 'at' => $start]);
        $zone = new DateTimeZone(CalendarInput::TIMEZONE);
        $from = is_string($draft['starts_at'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $draft['starts_at'], $zone) : false;
        $until = is_string($draft['ends_at'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $draft['ends_at'], $zone) : false;
        $minutes = $from !== false && $until !== false ? intdiv($until->getTimestamp() - $from->getTimestamp(), 60) : 0;
        $minutes = $minutes > 0 && $minutes <= 1440 ? $minutes : 60;
        $draft['starts_at'] = $start;
        $draft['ends_at'] = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $start, $zone)->modify('+'.$minutes.' minutes')->format('Y-m-d\TH:i');

        return $draft;
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $id): Response {
            $event = $this->detail($request, $shell, (int) $id);
            $manageable = property_exists($event, 'department_ids');

            return $this->view('calendar.show', $shell + [
                // The link state is read only after detail() authorized this viewer; the feed and lists never carry it.
                'event' => $event, 'meet' => app(GoogleMeetLinks::class)->forEvent((int) $event->id),
                'hasExternalGuests' => property_exists($event, 'department_ids') && $event->label === 'meeting' && app(GoogleMeetLinks::class)->guestEmails((int) $event->id) !== [],
                'manageable' => $manageable && $event->status === 'active',
                'chosen' => $manageable ? $this->screens->chosen($request->session(), $shell['asOwner'], $event->department_ids, $event->user_ids) : null,
                'cancelKey' => is_string($request->old('idempotency_key')) ? $request->old('idempotency_key') : $this->key(),
                'cancelVersion' => is_string($request->old('expected_version')) ? $request->old('expected_version') : (string) $event->version,
                'cancelReason' => is_string($request->old('reason')) ? $request->old('reason') : '',
                'errors' => $request->session()->get('errors', new ViewErrorBag),
            ]);
        });
    }

    public function edit(Request $request, string $id): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $id): Response|RedirectResponse {
            $event = $this->detail($request, $shell, (int) $id);
            // CalendarFeed returns the audience lists only to a viewer who may currently manage the event (shared canManage).
            abort_unless(property_exists($event, 'department_ids'), 403);
            if ($event->status !== 'active') {
                return redirect()->route($shell['routes'].'show', ['id' => $event->id, 'lang' => $shell['locale']], 303);
            }
            $allDay = (int) $event->all_day === 1;

            return $this->form($request, $shell, $event, [
                'title' => $event->title, 'location' => (string) $event->location, 'description' => (string) $event->description,
                'url' => (string) $event->url, 'label' => $event->label, 'audience' => $event->audience,
                'department_ids' => $event->department_ids, 'user_ids' => $event->user_ids, 'all_day' => $allDay ? '1' : '0',
                'start_date' => $allDay ? $event->start_date : $this->local($event->starts_at_utc)->format('Y-m-d'),
                'end_date' => $allDay ? $event->end_date : $this->local($event->ends_at_utc)->format('Y-m-d'),
                'starts_at' => $allDay ? $event->start_date.'T09:00' : $this->local($event->starts_at_utc)->format('Y-m-d\TH:i'),
                'ends_at' => $allDay ? $event->end_date.'T10:00' : $this->local($event->ends_at_utc)->format('Y-m-d\TH:i'),
            ]);
        });
    }

    /** Full update with the version the form was opened at; a stale version is a conflict until the event is reloaded. */
    public function update(Request $request, string $id): RedirectResponse
    {
        $owner = $this->asOwner($request);
        $back = route($this->routes($request).'edit', ['id' => $id, 'lang' => $this->locale($request)]);

        return $this->command($request, $back, function () use ($request, $owner, $id): array {
            $command = $this->change($request) + ['event' => $this->draft($request)];
            $changes = app(CalendarChanges::class);

            return $owner ? $changes->updateForOwner($request->session(), (int) $id, $command)
                : $changes->updateForStaff($request->session(), (int) $id, $command);
        }, 'calendar_ui.updated');
    }

    /** Historical cancellation; the event stays readable with its marker and reason. */
    public function cancel(Request $request, string $id): RedirectResponse
    {
        $owner = $this->asOwner($request);
        $back = route($this->routes($request).'show', ['id' => $id, 'lang' => $this->locale($request)]).'#calendar-cancel';

        return $this->command($request, $back, function () use ($request, $owner, $id): array {
            $changes = app(CalendarChanges::class);

            return $owner ? $changes->cancelForOwner($request->session(), (int) $id, $this->change($request))
                : $changes->cancelForStaff($request->session(), (int) $id, $this->change($request));
        }, 'calendar_ui.cancelled');
    }

    /** "name · code" in the reader's language, falling back to the other language; shared with the form view. */
    public static function choiceLabel(object $row, string $locale): string
    {
        $isUser = property_exists($row, 'account_code');
        [$ar, $en] = $isUser ? [$row->display_name_ar, $row->display_name_en] : [$row->name_ar, $row->name_en];
        $name = ($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en);
        $department = $isUser ? (($locale === 'ar' ? $row->department_ar : $row->department_en) ?: ($row->department_ar ?: $row->department_en)) : null;

        return $name.' · '.($isUser ? $row->account_code : $row->code).($department ? ' · '.$department : '');
    }

    private function form(Request $request, array $shell, ?object $event, array $values): Response
    {
        $guests = $event && $event->label === 'meeting' ? app(GoogleMeetLinks::class)->guestEmails((int) $event->id) : [];
        $values['invite_external'] = $guests ? '1' : '0';
        $values['external_emails'] = implode("\n", $guests);
        $old = $request->session()->getOldInput();
        if ($old !== []) {
            foreach (array_keys($values) as $field) {
                $values[$field] = in_array($field, ['department_ids', 'user_ids'], true)
                    ? array_values(array_filter((array) ($old[$field] ?? []), 'is_scalar')) : ($old[$field] ?? '');
            }
        }
        foreach ($values as $field => $value) {
            if (! in_array($field, ['department_ids', 'user_ids'], true)) {
                $values[$field] = is_scalar($value) ? (string) $value : '';
            }
        }
        $search = ['departments' => $this->search($request->query('departments_q')), 'users' => $this->search($request->query('users_q'))];
        $pages = [];
        foreach (CalendarScreens::KINDS as $kind) {
            $pages[$kind] = $this->screens->options($request->session(), $shell['asOwner'], $kind, $search[$kind],
                $this->number($request->query($kind.'_page')) ?? 1);
        }

        return $this->view('calendar.form', $shell + [
            'event' => $event, 'values' => $values, 'search' => $search, 'pages' => $pages,
            'chosen' => $this->screens->chosen($request->session(), $shell['asOwner'], $values['department_ids'], $values['user_ids']),
            // The same attempt key survives a rejected submission (old input), so a retry never creates a second event.
            'idempotencyKey' => is_string($old['idempotency_key'] ?? null) ? $old['idempotency_key'] : $this->key(),
            'expectedVersion' => is_string($old['expected_version'] ?? null) ? $old['expected_version'] : (string) ($event->version ?? ''),
            'reason' => is_string($old['reason'] ?? null) ? $old['reason'] : '',
            'errors' => $request->session()->get('errors', new ViewErrorBag),
        ]);
    }

    /**
     * The documented CalendarInput payload from the native form. Fields of the period mode or audience list the reader did
     * not choose are dropped, as the script disables them, so a no-JS form is not refused for a hidden field it kept.
     */
    private function draft(Request $request): array
    {
        $input = [];
        foreach (CalendarInput::FIELDS as $field) {
            if ($request->exists($field)) {
                $input[$field] = $request->input($field);
            }
        }
        $mode = $input['all_day'] ?? null;
        $unused = match ($mode) {
            '1' => ['starts_at', 'ends_at'], '0' => ['start_date', 'end_date'], default => []
        };
        $audience = $input['audience'] ?? null;
        if (is_string($audience) && array_key_exists($audience, CalendarInput::AUDIENCE_LISTS)) {
            $unused = [...$unused, ...array_diff(['department_ids', 'user_ids'], [CalendarInput::AUDIENCE_LISTS[$audience]])];
        }

        return array_diff_key($input, array_flip($unused));
    }

    private function change(Request $request): array
    {
        return ['idempotency_key' => $request->input('idempotency_key'), 'expected_version' => $request->input('expected_version'),
            'reason' => $request->input('reason')];
    }

    /** Runs one command and returns to the event, or back to the form with its input, the same key and the field errors. */
    private function command(Request $request, string $back, callable $action, string $done): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $input = $request->except(['_token']);
        try {
            $result = $action();
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error)) {
                return redirect()->route('login', ['lang' => $locale]);
            }
            $errors = $error->errors();
            abort_if(($errors['event'][0] ?? null) === __('calendar.not_found'), 404, '', self::HEADERS);
            if (isset($errors['event']) && $request->route('id') !== null) {
                // A cancelled event can no longer change: return to its history, not to a form that redirects again.
                $back = route($this->routes($request).'show', ['id' => $request->route('id'), 'lang' => $locale]);
            }

            return redirect()->to($back, 303)->withErrors($errors)->withInput($input);
        } catch (AuthorizationException $error) {
            abort_if($error->getMessage() === __('calendar.manage_forbidden'), 403, '', self::HEADERS);

            return redirect()->to($back, 303)->withErrors(['audience' => [$error->getMessage()]])->withInput($input);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('calendar_command_unavailable', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['command' => [__('calendar_ui.command_failed')]])->withInput($input);
        }

        $this->syncMeet((int) $result['id']);

        return redirect()->route($this->routes($request).'show', ['id' => $result['id'], 'lang' => $locale], 303)
            ->with('status', __($result['replayed'] ? 'calendar_ui.replayed' : $done));
    }

    /**
     * One Google attempt after the calendar transaction committed, so a meeting link is usually ready on the next page. A
     * Google failure never undoes or hides the saved appointment; the scheduled calendar:google-meet-sync retries it.
     */
    private function syncMeet(int $id): void
    {
        try {
            app(GoogleMeetSync::class)->process($id);
        } catch (Throwable $error) {
            Log::warning('google_meet_sync_unavailable', ['exception' => $error::class]);
        }
    }

    private function detail(Request $request, array $shell, int $id): object
    {
        $event = $shell['asOwner'] ? $this->feed->detailForOwner($request->session(), $id) : $this->feed->detailForStaff($request->session(), $id);
        // Same 404 for a missing event and one outside the viewer's scope.
        abort_if($event === null, 404, '', self::HEADERS);

        return $event;
    }

    /** Shell, current calendar viewer, then the screen; an ended session goes to login, an ineligible account sees 403. */
    private function screen(Request $request, callable $action): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = null;
        try {
            $shell = $this->shell($request, $locale);
            $shell['viewer'] = $this->screens->viewer($request->session(), $shell['asOwner']);
            $shell['canPublish'] = in_array($shell['viewer']->role, ['owner', 'hr', 'department_head'], true);

            return $action($shell);
        } catch (ValidationException $error) {
            if ($this->sessionEnded($error) || $shell === null) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return $this->message($shell, 'calendar_ui.range_invalid', 422);
        } catch (AuthorizationException) {
            return $shell === null ? redirect()->route('login', ['lang' => $locale]) : $this->message($shell, 'calendar_ui.denied', 403);
        } catch (HttpExceptionInterface $error) {
            if ($shell !== null && in_array($error->getStatusCode(), [403, 404], true)) {
                return $this->message($shell, $error->getStatusCode() === 404 ? 'calendar_ui.not_found' : 'calendar_ui.denied', $error->getStatusCode());
            }
            throw $error;
        } catch (Throwable $error) {
            if ($shell === null) {
                throw $error;
            }
            // A failed read is shown as unavailable, never as an empty or missing event.
            Log::warning('calendar_read_unavailable', ['exception' => $error::class]);

            return $this->message($shell, 'calendar_ui.unavailable', 503);
        }
    }

    /**
     * Staff pages use the staff shell after the current-session check; the Owner's routes render the Owner shell after the
     * same touch-then-current Owner session check as the Owner's own pages.
     */
    private function shell(Request $request, string $locale): array
    {
        $common = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'otherLocale' => $locale === 'ar' ? 'en' : 'ar',
            'routes' => $this->routes($request), 'pageTitle' => __('calendar_ui.title')];
        if ($this->asOwner($request)) {
            $this->owners->touch($request->session());

            return OwnerController::presentation($locale, $this->owners->current($request->session()), 'calendar') + $common + [
                'role' => 'owner', 'asOwner' => true, 'shellLayout' => 'owner.layout',
            ];
        }
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + $common + ['asOwner' => false, 'shellLayout' => 'staff.layout'];
    }

    private function touch(Request $request, bool $owner): void
    {
        $owner ? $this->owners->touch($request->session()) : $this->sessions->touch($request->session());
    }

    private function message(array $shell, string $key, int $status): Response
    {
        return $this->view('calendar.message', $shell + ['messageKey' => $key, 'errors' => new ViewErrorBag], $status);
    }

    private function jsonError(Throwable $error, string $log): JsonResponse
    {
        if ($error instanceof ValidationException && $this->sessionEnded($error)) {
            return response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS);
        }
        if ($error instanceof ValidationException) {
            return response()->json(['message' => collect($error->errors())->flatten()->first()], 422, self::HEADERS);
        }
        if ($error instanceof AuthorizationException) {
            return response()->json(['message' => __('calendar_ui.denied')], 403, self::HEADERS);
        }
        Log::warning($log, ['exception' => $error::class]);

        return response()->json(['message' => __('calendar_ui.feed_failed')], 503, self::HEADERS);
    }

    private function sessionEnded(ValidationException $error): bool
    {
        return array_intersect(array_keys($error->errors()), ['login', 'session']) !== [];
    }

    private function range(DateTimeImmutable $month, ?string $label, mixed $page): array
    {
        return ['from' => $month->format('Y-m-d'), 'until' => $month->modify('first day of next month')->format('Y-m-d'),
            'page' => min($this->number($page) ?? 1, 10000)] + ($label === null ? [] : ['label' => $label]);
    }

    private function view(string $view, array $data, int $status = 200): Response
    {
        return response()->view($view, $data, $status, self::HEADERS);
    }

    private function bag(array $errors): ViewErrorBag
    {
        return (new ViewErrorBag)->put('default', new MessageBag($errors));
    }

    private function local(string $utc): DateTimeImmutable
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(CalendarInput::TIMEZONE));
    }

    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone(CalendarInput::TIMEZONE));
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        $date = is_string($value) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(CalendarInput::TIMEZONE)) : false;

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private function number(mixed $value): ?int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/', $value) === 1 ? (int) $value : null;
    }

    private function search(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }

    private function key(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function asOwner(Request $request): bool
    {
        return $request->routeIs('owner.calendar.*');
    }

    private function routes(Request $request): string
    {
        return $this->asOwner($request) ? 'owner.calendar.' : 'staff.calendar.';
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

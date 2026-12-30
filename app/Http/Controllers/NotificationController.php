<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Notifications\CalendarInbox;
use App\Notifications\NotificationCenter;
use App\Notifications\PendingWork;
use App\Reservations\GroundReminders;
use App\Visa\VisaRequestSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The staff notification center screen (S-07-R1). NotificationCenter authorizes every read and the follow command through
 * the current staff session; this controller only parses the bounded type/status/page values and renders. The page is a
 * plain GET that never changes any row; following is a native CSRF POST that returns to the same filtered page.
 * D-268 adds an Owner calendar-only inbox; finance and ground recipients are unchanged.
 */
final class NotificationController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly NotificationCenter $center,
        private readonly OwnerSessions $owners,
        private readonly CalendarInbox $calendar,
        private readonly VisaRequestSearch $visa,
        private readonly PendingWork $pending,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, 'staff');
    }

    public function ownerIndex(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, 'owner');
    }

    private function listing(Request $request, string $scope): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        [$filters, $context, $errors] = $this->filters($request->query(), $scope);
        $page = $this->page($request->query('page'));
        try {
            $shell = $scope === 'owner' ? $this->ownerShell($request, $locale) : $this->shell($request, $locale);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (Throwable $error) {
            Log::warning('notification_center_unavailable', ['exception' => $error::class]);

            return response(__('notifications.unavailable_plain'), 503, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $status = 200;
        try {
            $items = $scope === 'owner' ? $this->calendar->pageForOwner($request->session(), $filters + ['page' => $page])
                : $this->center->page($request->session(), $filters + ['page' => $page]);
            $items->withPath(route($scope.'.notifications.index'))->appends(['lang' => $locale] + $context);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (Throwable $error) {
            // A failed read is shown as unavailable, never as an empty inbox.
            Log::warning('notification_center_unavailable', ['exception' => $error::class]);
            $items = null;
            $status = 503;
        }

        return response()->view('notifications.index', $shell + [
            'items' => $items, 'filters' => $context, 'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
            'notificationScope' => $scope,
            'catalogLanguageUrl' => route($scope.'.notifications.index', ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + ($page > 1 ? ['page' => $page] : [])),
        ], $status, self::HEADERS);
    }

    public function staffSummary(Request $request): JsonResponse
    {
        return $this->summary($request, 'staff');
    }

    public function ownerSummary(Request $request): JsonResponse
    {
        return $this->summary($request, 'owner');
    }

    public function staffMenu(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $notices = $this->center->menu($request->session())->map(function (object $notice) use ($locale): array {
                $state = match ($notice->type) {
                    'finance_failure' => $notice->state === 'open' ? 'attention' : 'done',
                    'ground_trip' => $notice->followable ? 'reminder' : 'done',
                    default => $notice->state,
                };

                return [
                    'title' => __($notice->title_key),
                    'text' => in_array($notice->type, ['calendar', 'announcement', 'argo_report'], true) && $notice->details !== null ? $notice->details['title'] : $notice->summary,
                    'time' => GroundReminders::local($notice->created_at), 'type' => $notice->type, 'state' => $state,
                    'unread' => $state === 'unread',
                    'url' => $notice->open === null ? null : route($notice->open[0], $notice->open[1] + ['lang' => $locale]),
                    'inbox_url' => route('staff.notifications.index', ['lang' => $locale]).'#notification-'.$notice->id,
                ];
            })->values();

            return response()->json(['items' => $notices], 200, self::HEADERS);
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS);
        } catch (Throwable $error) {
            Log::warning('staff_notification_menu_unavailable', ['exception' => $error::class]);

            return response()->json(['message' => __('notifications.unavailable_plain')], 503, self::HEADERS);
        }
    }

    public function staffReadAll(Request $request): JsonResponse
    {
        app()->setLocale($this->locale($request));
        try {
            return response()->json(['marked' => $this->center->readAll($request->session())], 200, self::HEADERS);
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS);
        } catch (Throwable $error) {
            Log::warning('staff_notification_read_all_unavailable', ['exception' => $error::class]);

            return response()->json(['message' => __('calendar_inbox.read_failed')], 503, self::HEADERS);
        }
    }

    public function ownerMenu(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            // Every Owner inbox kind, calendar and the RES-B2-30 storage alerts alike.
            $page = $this->calendar->pageForOwner($request->session(), ['type' => null, 'status' => null, 'page' => 1]);
            $notices = $page->take(5)->map(fn (object $notice): array => [
                'title' => __($notice->title_key),
                'text' => $notice->details === null ? $notice->summary : $notice->details['title'],
                'time' => GroundReminders::local($notice->created_at),
                'unread' => $notice->read_at === null,
                'url' => $notice->open === null ? null : route($notice->open[0], $notice->open[1] + ['lang' => $locale]),
                'inbox_url' => route('owner.notifications.index', ['lang' => $locale]).'#notification-'.$notice->id,
            ])->values();

            return response()->json(['items' => $notices], 200, self::HEADERS);
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS);
        } catch (Throwable $error) {
            Log::warning('owner_notification_menu_unavailable', ['exception' => $error::class]);

            return response()->json(['message' => __('notifications.unavailable_plain')], 503, self::HEADERS);
        }
    }

    public function ownerReadAll(Request $request): JsonResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $changed = $this->calendar->readAllForOwner($request->session());

            return response()->json(['marked' => $changed], 200, self::HEADERS);
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS);
        } catch (Throwable $error) {
            Log::warning('owner_notification_read_all_unavailable', ['exception' => $error::class]);

            return response()->json(['message' => __('calendar_inbox.read_failed')], 503, self::HEADERS);
        }
    }

    private function summary(Request $request, string $scope): JsonResponse
    {
        try {
            $counts = $scope === 'owner' ? ['unread_calendar' => $this->calendar->unreadForOwner($request->session())] + $this->pending->owner($request->session())
                : $this->center->summary($request->session()) + ['finance_attention' => $this->center->financeAttentionForHead($request->session()),
                    'visa_returned' => $this->visa->returnedCount($request->session())] + $this->pending->staff($request->session());

            return response()->json($counts, 200, self::HEADERS);
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401, self::HEADERS);
        } catch (Throwable $error) {
            Log::warning('calendar_unread_unavailable', ['exception' => $error::class]);

            return response()->json(['message' => __('notifications.unavailable_plain')], 503, self::HEADERS);
        }
    }

    public function staffRead(Request $request, string $id): RedirectResponse
    {
        return $this->read($request, $id, 'staff');
    }

    public function ownerRead(Request $request, string $id): RedirectResponse
    {
        return $this->read($request, $id, 'owner');
    }

    private function read(Request $request, string $id, string $scope): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        [, $context] = $this->filters($request->request->all(), $scope);
        $page = $this->page($request->request->get('page'));
        $back = route($scope.'.notifications.index', ['lang' => $locale] + $context + ($page > 1 ? ['page' => $page] : []));
        try {
            $status = $scope === 'owner' ? $this->calendar->readForOwner($request->session(), (int) $id) : $this->center->read($request->session(), (int) $id);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (Throwable $error) {
            Log::warning('calendar_read_unavailable', ['exception' => $error::class]);

            return redirect()->to($back, 303)->with('notification_error', __('calendar_inbox.read_failed'));
        }
        abort_if($status === 'not_found', 404, '', self::HEADERS);

        return redirect()->to($back.'#notification-'.(int) $id, 303)->with('status', __(in_array($status, ['read', 'already'], true) ? 'calendar_inbox.read_saved' : 'notifications.read_saved'));
    }

    /** Marks the user's own reminder followed; replays and double submissions return the same page without a second change. */
    public function follow(Request $request, string $id): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        // The return context comes from the form's own hidden fields; invalid values are dropped, never echoed.
        [, $context] = $this->filters($request->request->all());
        $page = $this->page($request->request->get('page'));
        $back = route('staff.notifications.index', ['lang' => $locale] + $context + ($page > 1 ? ['page' => $page] : []));
        try {
            $result = $this->center->follow($request->session(), (int) $id);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (Throwable $error) {
            Log::warning('notification_follow_unavailable', ['exception' => $error::class]);

            return redirect()->to($back, 303)->with('notification_error', __('notifications.follow_failed'));
        }
        abort_if($result === 'not_found', 404);
        if ($result === 'not_current') {
            return redirect()->to($back, 303)->with('notification_error', __('notifications.not_current'));
        }

        return redirect()->to($back.'#notification-'.(int) $id, 303)->with('status', __($result === 'followed' ? 'notifications.followed' : 'notifications.already_followed'));
    }

    /**
     * @return array{0: array{type: ?string, status: ?string}, 1: array<string, string>, 2: array<string, list<string>>}
     */
    private function filters(array $input, string $scope = 'staff'): array
    {
        $filters = [];
        $context = [];
        $errors = [];
        foreach (['type' => $scope === 'owner' ? ['calendar'] : array_keys(NotificationCenter::TYPES), 'status' => NotificationCenter::STATUSES] as $name => $allowed) {
            $value = $input[$name] ?? null;
            $filters[$name] = is_string($value) && in_array($value, $allowed, true) ? $value : null;
            if ($filters[$name] !== null) {
                $context[$name] = $filters[$name];
            } elseif ($value !== null && $value !== '') {
                $errors[$name] = [__('notifications.filter_invalid')];
            }
        }

        return [$filters, $context, $errors];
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

    private function ownerShell(Request $request, string $locale): array
    {
        $owner = $this->owners->current($request->session());
        $this->owners->touch($request->session());

        return OwnerController::presentation($locale, $owner, 'notifications') + ['shellLayout' => 'owner.layout'];
    }

    private function page(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/', $value) === 1 ? (int) $value : 1;
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

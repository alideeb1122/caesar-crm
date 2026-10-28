<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Notifications\NotificationCenter;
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
 * There is no Owner route: the Owner has no personal inbox (D-185, D-258).
 */
final class NotificationController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly StaffSessions $sessions, private readonly NotificationCenter $center) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        [$filters, $context, $errors] = $this->filters($request->query());
        $page = $this->page($request->query('page'));
        try {
            $shell = $this->shell($request, $locale);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (Throwable $error) {
            Log::warning('notification_center_unavailable', ['exception' => $error::class]);

            return response(__('notifications.unavailable_plain'), 503, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $status = 200;
        try {
            $items = $this->center->page($request->session(), $filters + ['page' => $page]);
            $items->withPath(route('staff.notifications.index'))->appends(['lang' => $locale] + $context);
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
            'catalogLanguageUrl' => route('staff.notifications.index', ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + ($page > 1 ? ['page' => $page] : [])),
        ], $status, self::HEADERS);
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
    private function filters(array $input): array
    {
        $filters = [];
        $context = [];
        $errors = [];
        foreach (['type' => array_keys(NotificationCenter::TYPES), 'status' => NotificationCenter::STATUSES] as $name => $allowed) {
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

    private function page(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/', $value) === 1 ? (int) $value : 1;
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

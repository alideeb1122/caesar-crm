<?php

namespace App\Http\Controllers;

use App\Announcements\Announcements;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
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
 * ADMIN-ANNOUNCEMENTS screens for staff and the Owner. Announcements authorizes every read and command through
 * AnnouncementAccess; this controller parses the bounded page/view values, maps outcomes and renders. The recipient's
 * detail page is the one GET that writes: it records the first actual opening, by design (opened_at).
 */
final class AnnouncementController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const INPUT = ['title', 'body', 'audience', 'department_id'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly Announcements $announcements,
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
        return $this->publish($request, 'staff');
    }

    public function ownerStore(Request $request): Response|RedirectResponse
    {
        return $this->publish($request, 'owner');
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->read($request, 'staff', function (array $shell) use ($request, $id): Response {
            $announcement = $this->announcements->open($request->session(), (int) $id);
            abort_if($announcement === null, 404, '', self::NO_STORE);

            return response()->view('announcements.show', $shell + ['announcement' => $announcement,
                'catalogLanguageUrl' => route('staff.announcements.show', ['id' => (int) $id, 'lang' => $this->other($shell['locale'])])], 200, self::NO_STORE);
        });
    }

    public function manage(Request $request, string $id): Response|RedirectResponse
    {
        return $this->detail($request, 'staff', $id);
    }

    public function ownerManage(Request $request, string $id): Response|RedirectResponse
    {
        return $this->detail($request, 'owner', $id);
    }

    public function withdraw(Request $request, string $id): Response|RedirectResponse
    {
        return $this->withdrawIn($request, 'staff', $id);
    }

    public function ownerWithdraw(Request $request, string $id): Response|RedirectResponse
    {
        return $this->withdrawIn($request, 'owner', $id);
    }

    private function listing(Request $request, string $area): Response|RedirectResponse
    {
        return $this->read($request, $area, function (array $shell) use ($request, $area): Response {
            $view = $request->query('view') === 'published' ? 'published' : 'received';
            $page = $this->page($request->query('page'));
            $index = $this->announcements->index($area, $request->session(), $view, $page);
            $context = $area === 'staff' && $index['view'] === 'published' ? ['view' => 'published'] : [];
            $index['items']->withPath(route($area.'.announcements.index'))->appends(['lang' => $shell['locale']] + $context);
            $language = route($area.'.announcements.index', ['lang' => $this->other($shell['locale'])] + $context + ($page > 1 ? ['page' => $page] : []));

            return response()->view('announcements.index', $shell + $index + [
                'area' => $area, 'idempotencyKey' => $this->key($request), 'catalogLanguageUrl' => $language, 'languageUrl' => $language,
            ], 200, self::NO_STORE);
        });
    }

    private function detail(Request $request, string $area, string $id): Response|RedirectResponse
    {
        return $this->read($request, $area, function (array $shell) use ($request, $area, $id): Response {
            $page = $this->page($request->query('page'));
            $detail = $this->announcements->manage($area, $request->session(), (int) $id, $page);
            abort_if($detail === null, 404, '', self::NO_STORE);
            $detail['recipients']->withPath(route($area.'.announcements.manage', ['id' => (int) $id]))->appends(['lang' => $shell['locale']]);
            $language = route($area.'.announcements.manage', ['id' => (int) $id, 'lang' => $this->other($shell['locale'])] + ($page > 1 ? ['page' => $page] : []));

            return response()->view('announcements.manage', $shell + $detail + ['area' => $area, 'catalogLanguageUrl' => $language, 'languageUrl' => $language,
                'pageTitle' => $detail['announcement']->title], 200, self::NO_STORE);
        });
    }

    private function publish(Request $request, string $area): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        $back = route($area.'.announcements.index', ['lang' => $locale] + ($area === 'staff' ? ['view' => 'published'] : []));

        return $this->command($request, $area, $back, self::INPUT, function () use ($request, $area, $locale): array {
            $id = $this->announcements->publish($area, $request->session(), $request->input('idempotency_key'), $request->only(self::INPUT));

            return [route($area.'.announcements.manage', ['id' => $id, 'lang' => $locale]), __('announcements.published')];
        });
    }

    private function withdrawIn(Request $request, string $area, string $id): Response|RedirectResponse
    {
        $target = route($area.'.announcements.manage', ['id' => (int) $id, 'lang' => $this->locale($request)]);

        return $this->command($request, $area, $target, ['reason'], function () use ($request, $area, $id, $target): array {
            $result = $this->announcements->withdraw($area, $request->session(), (int) $id, $request->only('reason'));

            return [$target, __($result === 'withdrawn' ? 'announcements.withdrawn' : 'announcements.already_withdrawn')];
        });
    }

    /** A POST command: success redirects with its message, a refused input goes back with errors, a session loss to sign-in. */
    private function command(Request $request, string $area, string $back, array $keep, callable $action): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            [$target, $message] = $action();

            return redirect()->to($target, 303)->with('status', $message);
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors())->withInput($request->only([...$keep, 'idempotency_key']));
        } catch (AuthorizationException) {
            return $this->read($request, $area, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('announcement_command_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['form' => __('announcements.save_failed')])->withInput($request->only([...$keep, 'idempotency_key']));
        }
    }

    /** Session rejection goes to sign-in, an ineligible account gets the branded 403, a failure the static 503. */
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

            return response()->view('announcements.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $this->other($locale)]),
            ], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('announcements_unavailable', ['exception' => $error::class]);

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

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'shellLayout' => 'staff.layout'];
    }

    private function ownerShell(Request $request, string $locale): array
    {
        $this->owners->touch($request->session());

        return OwnerController::presentation($locale, $this->owners->current($request->session()), 'announcements') + ['shellLayout' => 'owner.layout'];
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

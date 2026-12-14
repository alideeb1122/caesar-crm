<?php

namespace App\Http\Controllers;

use App\Argo\ArgoReminders;
use App\Argo\ArgoTickets;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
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
 * ARGO-INCIDENT-TICKETS screens of the RESERVATIONS heads: the shared list, the compose form, a ticket's detail with its
 * status and mail outcomes, its files, and the daily follow-up popup. ArgoTickets and ArgoReminders authorize every read,
 * command and download through ArgoAccess; this controller parses bounded values, maps outcomes and renders. A failure logs
 * only the exception class, never ticket text, addresses or mailbox data.
 */
final class ArgoController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const FILE_HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; sandbox", 'Referrer-Policy' => 'no-referrer', 'X-Caesar-File-Scan' => 'unscanned'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly ArgoTickets $tickets,
        private readonly ArgoReminders $reminders,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request): Response {
            $page = $this->page($request->query('page'));
            $items = $this->tickets->list($request->session(), $page);
            $items->withPath(route('staff.argo.index'))->appends(['lang' => $shell['locale']]);

            return response()->view('argo.index', $shell + ['items' => $items,
                'catalogLanguageUrl' => route('staff.argo.index', ['lang' => $this->other($shell['locale'])] + ($page > 1 ? ['page' => $page] : []))], 200, self::NO_STORE);
        });
    }

    public function create(Request $request): Response|RedirectResponse
    {
        return $this->read($request, fn (array $shell): Response => response()->view('argo.create', $shell + [
            'readiness' => $this->tickets->readiness($request->session()), 'idempotencyKey' => $this->key($request),
            'catalogLanguageUrl' => route('staff.argo.create', ['lang' => $this->other($shell['locale'])]),
        ], 200, self::NO_STORE));
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);

        return $this->command($request, route('staff.argo.create', ['lang' => $locale]), ['title', 'description'], function () use ($request, $locale): array {
            $result = $this->tickets->create($request->session(), $request->input('idempotency_key'), $request->only(['title', 'description']), $request->file('attachments'));

            return [route('staff.argo.show', ['reference' => $result['reference'], 'lang' => $locale]), __($result['replayed'] ? 'argo.replayed' : 'argo.reported')];
        });
    }

    public function show(Request $request, string $reference): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $reference): Response {
            $ticket = $this->tickets->show($request->session(), $reference);
            abort_if($ticket === null, 404, '', self::NO_STORE);

            return response()->view('argo.show', $shell + ['ticket' => $ticket,
                'catalogLanguageUrl' => route('staff.argo.show', ['reference' => $reference, 'lang' => $this->other($shell['locale'])])], 200, self::NO_STORE);
        });
    }

    public function status(Request $request, string $reference): Response|RedirectResponse
    {
        $target = route('staff.argo.show', ['reference' => $reference, 'lang' => $this->locale($request)]);

        return $this->command($request, $target, [], function () use ($request, $reference, $target): array {
            $result = $this->tickets->status($request->session(), $reference, $request->input('status'));

            return [$target, __($result === 'done' ? 'argo.status_saved' : 'argo.status_already')];
        });
    }

    /** The sender's deliberate new SMTP attempt after a certain failure. */
    public function resend(Request $request, string $reference): Response|RedirectResponse
    {
        $target = route('staff.argo.show', ['reference' => $reference, 'lang' => $this->locale($request)]);

        return $this->command($request, $target, [], function () use ($request, $reference, $target): array {
            $this->tickets->resend($request->session(), $reference);

            return [$target, __('argo.mail_attempted')];
        });
    }

    /** The sender's new attempt at the Sent copy only; never an SMTP send. */
    public function sentCopy(Request $request, string $reference): Response|RedirectResponse
    {
        $target = route('staff.argo.show', ['reference' => $reference, 'lang' => $this->locale($request)]);

        return $this->command($request, $target, [], function () use ($request, $reference, $target): array {
            $this->tickets->saveCopy($request->session(), $reference);

            return [$target, __('argo.copy_attempted')];
        });
    }

    public function file(Request $request, string $reference, string $id): Response|RedirectResponse|BinaryFileResponse
    {
        $file = null;
        $response = $this->read($request, function () use ($request, $reference, $id, &$file): Response {
            $file = $this->tickets->attachment($request->session(), $reference, (int) $id);
            abort_if($file === null, 404, '', self::NO_STORE);

            return response('');
        });

        return $file === null ? $response : response()->download($file['path'], $file['name'], self::FILE_HEADERS + ['Content-Type' => $file['mime']],
            ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /** The day's grouped follow-up popup (POST, CSRF): its markup once per Damascus day, otherwise 204. */
    public function reminder(Request $request): JsonResponse|Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $reminder = $this->reminders->claim($request->session());
        } catch (ValidationException) {
            return response()->json(['error' => 'session'], 401, self::NO_STORE);
        } catch (AuthorizationException) {
            return response()->json(['error' => 'forbidden'], 403, self::NO_STORE);
        } catch (Throwable $error) {
            Log::warning('argo_reminder_unavailable', ['exception' => $error::class]);

            return response()->json(['error' => 'unavailable'], 503, self::NO_STORE);
        }
        if ($reminder === null) {
            return response()->noContent(204, self::NO_STORE);
        }

        return response()->json(['html' => view('argo._reminder', ['reminder' => $reminder, 'locale' => $locale])->render()], 200, self::NO_STORE);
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

            return $this->read($request, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            // The ticket may have been saved: never report success, keep the form key so a resubmission finds it.
            Log::warning('argo_command_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['form' => __('argo.save_failed')])->withInput($request->only([...$keep, 'idempotency_key']));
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

            return response()->view('argo.forbidden', $shell + ['catalogLanguageUrl' => route('staff.home', ['lang' => $this->other($locale)])], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('argo_unavailable', ['exception' => $error::class]);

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

    /** The form's idempotency key survives a refused submission, so a corrected resubmission is still one ticket. */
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

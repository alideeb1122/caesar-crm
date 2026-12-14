<?php

namespace App\Http\Controllers;

use App\Argo\ArgoMailboxes;
use App\Argo\ArgoRecipients;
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
 * Argo settings of the RESERVATIONS heads: the department's Argo recipients (add, end) and the head's own mailbox link
 * (connect, disconnect). ArgoRecipients and ArgoMailboxes authorize every read and command. Saving a recipient sends
 * nothing. The mailbox password is read once from the request and is never flashed, logged or rendered back; a refused form
 * keeps only its key, never a typed address or password.
 */
final class ArgoSettingsController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly ArgoRecipients $recipients,
        private readonly ArgoMailboxes $mailboxes,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale);
            $perPage = (int) $request->query('per_page', '25');
            $perPage = in_array($perPage, ArgoRecipients::PER_PAGE, true) ? $perPage : 25;
            $history = $this->recipients->history($request->session(), $perPage)->withPath(route('staff.argo.settings'))->appends(['lang' => $locale, 'per_page' => $perPage]);

            return response()->view('argo.settings', $shell + [
                'open' => $this->recipients->current($request->session()), 'history' => $history, 'perPage' => $perPage,
                'mailbox' => $this->mailboxes->status($request->session()),
                'keys' => ['add' => $this->key($request, 'add'), 'end' => bin2hex(random_bytes(16))],
                'catalogLanguageUrl' => route('staff.argo.settings', ['lang' => $locale === 'ar' ? 'en' : 'ar', 'per_page' => $perPage]),
            ], 200, self::NO_STORE);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('argo.forbidden', $shell + ['catalogLanguageUrl' => route('staff.home', ['lang' => $locale === 'ar' ? 'en' : 'ar'])], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('argo_settings_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    public function addRecipient(Request $request): RedirectResponse|Response
    {
        return $this->command($request, 'add', function () use ($request): string {
            $result = $this->recipients->add($request->session(), (string) $request->input('idempotency_key', ''), ['email' => $request->input('email')]);

            return __($result['replayed'] ? 'argo.recipients.done.replayed' : 'argo.recipients.done.add');
        });
    }

    public function endRecipient(Request $request, string $id): RedirectResponse|Response
    {
        return $this->command($request, 'end', function () use ($request, $id): string {
            $result = $this->recipients->end($request->session(), (string) $request->input('idempotency_key', ''), (int) $id);

            return __($result['replayed'] ? 'argo.recipients.done.replayed' : 'argo.recipients.done.end');
        });
    }

    public function connect(Request $request): RedirectResponse|Response
    {
        return $this->command($request, 'connect', function () use ($request): string {
            $this->mailboxes->connect($request->session(), $request->input('mailbox_password'));

            return __('argo.mailbox.connected');
        });
    }

    public function disconnect(Request $request): RedirectResponse|Response
    {
        return $this->command($request, 'disconnect', fn (): string => __($this->mailboxes->disconnect($request->session()) ? 'argo.mailbox.disconnected' : 'argo.mailbox.not_connected'));
    }

    private function command(Request $request, string $form, callable $action): RedirectResponse|Response
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $back = route('staff.argo.settings', ['lang' => $locale]);
        try {
            return redirect()->to($back, 303)->with('status', $action());
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $locale]);
            }
            // Only the add form's key is kept, so its corrected resubmission is still the same command.
            $redirect = redirect()->to($back, 303)->withErrors($error->errors())->with('argo_form', $form);

            return $form === 'add' ? $redirect->withInput(['idempotency_key' => (string) $request->input('idempotency_key', '')]) : $redirect;
        } catch (AuthorizationException $error) {
            abort_if($error->getCode() === 404, 404, '', self::NO_STORE);
            try {
                $shell = $this->shell($request, $locale);
            } catch (Throwable) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('argo.forbidden', $shell + ['catalogLanguageUrl' => route('staff.home', ['lang' => $locale === 'ar' ? 'en' : 'ar'])], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            // The change may have committed: never report success. Only the exception class is logged.
            Log::warning('argo_settings_uncertain', ['exception' => $error::class, 'form' => $form]);

            return redirect()->to($back, 303)->withErrors(['form' => __('argo.recipients.uncertain')])->with('argo_form', $form);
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

    private function key(Request $request, string $form): string
    {
        $old = $request->old('idempotency_key');

        return session('argo_form') === $form && is_string($old) && preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $old) === 1 ? $old : bin2hex(random_bytes(16));
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
    }
}

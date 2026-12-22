<?php

namespace App\Http\Controllers;

use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use App\ReportRecipients\ReportRecipients;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * CRM-V5-22: the Owner's settings page for the additional recipients of report mails (owner.report-recipients.*). The service
 * authorizes the Owner session on every read and command; staff have no route here. A failure logs only the exception class.
 */
final class OwnerReportRecipientController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly OwnerSessions $owners, private readonly ReportRecipients $recipients) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        try {
            $this->owners->touch($request->session());
            $shell = OwnerController::presentation($locale, $this->owners->current($request->session()), 'settings');

            return response()->view('owner.report-recipients', $shell + ['page' => $this->recipients->page($request->session()), 'pageTitle' => __('report_recipients.title'),
                'languageUrl' => route('owner.report-recipients.index', ['lang' => $locale === 'ar' ? 'en' : 'ar'])], 200, self::NO_STORE);
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (Throwable $error) {
            Log::warning('owner_report_recipients_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->command($request, fn (): string => $this->recipients->add($request->session(), $request->input('email'))['changed'] ? 'added' : 'unchanged');
    }

    public function change(Request $request, string $id, string $command): RedirectResponse
    {
        return $this->command($request, fn (): string => $this->recipients->change($request->session(), (int) $id, $command) ? $command : 'unchanged');
    }

    /** $action returns the status key of its result; a refused command returns with its message and the typed address. */
    private function command(Request $request, callable $action): RedirectResponse
    {
        $locale = $this->locale($request);
        $back = redirect()->route('owner.report-recipients.index', ['lang' => $locale], 303);
        try {
            return $back->with('status', __('report_recipients.done.'.$action()));
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (ValidationException $error) {
            return isset($error->errors()['login']) ? redirect()->route('login', ['lang' => $locale]) : $back->withErrors($error->errors())->withInput($request->only('email'));
        } catch (AuthorizationException) {
            abort(404, '', self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('owner_report_recipient_command_failed', ['exception' => $error::class]);

            return $back->withErrors(['email' => __('report_recipients.failed')])->withInput($request->only('email'));
        }
    }

    private function locale(Request $request): string
    {
        $locale = $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
        app()->setLocale($locale);

        return $locale;
    }
}

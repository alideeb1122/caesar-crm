<?php

namespace App\Http\Controllers;

use App\Dashboards\DashboardHome;
use App\Dashboards\OwnerOverviewPanels;
use App\Finance\FinanceDeliveryReads;
use App\Finance\FinanceRoutes;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerRecoveryCodes;
use App\Identity\OwnerSessions;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Organization\StaffAccountPolicy;
use App\Visa\VisaRequestSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class OwnerController extends Controller
{
    public function __construct(private readonly OwnerSessions $sessions) {}

    public function home(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'home', 'overview');
    }

    public function sessions(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'sessions', 'sessions');
    }

    public function departments(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'departments', 'departments');
    }

    public function accounts(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'accounts', 'employees');
    }

    /** Read-only finance recipient settings of every department (D-087); the Owner never changes them here. */
    public function financeRecipients(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'finance-recipients', 'finance-recipients');
    }

    /** Read-only finance delivery tracking of every department; nothing is sent or changed here. */
    public function financeDelivery(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'finance-delivery', 'finance-delivery');
    }

    public function financeDeliveryShow(Request $request): Response|RedirectResponse
    {
        return $this->page($request, 'finance-delivery-show', 'finance-delivery');
    }

    public function createAccount(Request $request, StaffAccountCreation $accounts): Response|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $presentation = $this->ownerPageData($request, 'employees', $this->sessions->current($request->session()));
            $credentials = $accounts->createForOwner($request->session(), $request->all());
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (ValidationException $error) {
            return redirect()->route('owner.accounts', ['lang' => $this->locale($request)])
                ->withErrors($error->errors())->withInput($request->only([
                    'display_name_ar', 'display_name_en', 'recovery_email', 'department_id', 'role', 'preferred_locale',
                ]));
        }

        // No post-commit database reads: a saved one-time credential must reach the handoff response.
        return response()->view('owner.account-handoff', $presentation + [
            'temporaryCredentials' => $credentials, 'pageTitle' => __('owner_accounts.title'),
            'languageUrl' => route('owner.accounts', ['lang' => $this->locale($request) === 'ar' ? 'en' : 'ar']),
        ])->header('Cache-Control', 'no-store');
    }

    public function createDepartment(Request $request, Departments $departments): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $input = $request->only(['code', 'name_ar', 'name_en', 'display_order']);
        try {
            $departments->createForOwner($request->session(), $input);
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (ValidationException $error) {
            return redirect()->route('owner.departments', ['lang' => $locale])->withErrors($error->errors())->withInput($input);
        }

        return redirect()->route('owner.departments', ['lang' => $locale])->with('status', __('owner_departments.created'));
    }

    public function workspace(Request $request, string $page): Response|RedirectResponse
    {
        if ($page === 'employees') {
            return redirect()->route('owner.accounts', ['lang' => $this->locale($request)]);
        }
        if ($page === 'files') {
            return redirect()->route('owner.department-files.index', ['lang' => $this->locale($request)]);
        }
        if ($page === 'announcements') {
            return redirect()->route('owner.announcements.index', ['lang' => $this->locale($request)]);
        }

        return $this->page($request, $page === 'visa' ? 'visa' : 'workspace', $page);
    }

    public function activateDepartment(Request $request, string $id, Departments $departments): RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $departments->activateForOwner($request->session(), (int) $id, $request->only('reason'));
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (ValidationException $error) {
            $reason = $request->input('reason');

            return redirect()->route('owner.departments', ['lang' => $locale])->withErrors($error->errors())
                ->withInput(['activation_department_id' => (int) $id, 'activation_reason' => is_string($reason) ? mb_substr($reason, 0, 1000) : '']);
        }

        return redirect()->route('owner.departments', ['lang' => $locale])->with('status', __('owner_departments.activated'));
    }

    public function status(Request $request): JsonResponse
    {
        try {
            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    public function activity(Request $request): JsonResponse
    {
        try {
            $this->sessions->touch($request->session());

            return response()->json($this->sessions->status($request->session()));
        } catch (ValidationException) {
            return response()->json(['message' => __('login.reauthenticate')], 401);
        }
    }

    public function revoke(Request $request, string $id): RedirectResponse
    {
        try {
            $this->sessions->revokeOwn($request->session(), (int) $id);

            return redirect()->route('owner.sessions', ['lang' => $this->locale($request)])->with('status', __('owner.revoked'));
        } catch (ValidationException $error) {
            return redirect()->route('owner.sessions', ['lang' => $this->locale($request)])->withErrors($error->errors());
        }
    }

    public function revokeAll(Request $request): RedirectResponse
    {
        try {
            $this->sessions->revokeAll($request->session());
        } catch (ValidationException) {
            // Invalid sessions cannot revoke; their browser state has already been cleared.
        }

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->sessions->logout($request->session());

        return redirect()->route('login', ['lang' => $this->locale($request)]);
    }

    private function page(Request $request, string $view, string $current): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->sessions->touch($request->session());
            $owner = $this->sessions->current($request->session());
            $data = $this->ownerPageData($request, $current, $owner);
            if ($view === 'home') {
                // D-129/D-247 guidance only: zero means no set was issued yet or the newest one is spent.
                $data['recoveryCodesRemaining'] = app(OwnerRecoveryCodes::class)->remaining($request->session());
                $data['dashboard'] = app(DashboardHome::class)->read('owner', $request->session(), $request->query());
                $data['panels'] = app(OwnerOverviewPanels::class)->read($request->session());
            }
            if ($view === 'sessions') {
                $data['sessions'] = $this->sessions->listOwn($request->session());
            }
            if ($view === 'departments') {
                $data['departments'] = app(Departments::class)->listForOwner($request->session());
            }
            if ($view === 'accounts') {
                $data['pageTitle'] = __('owner_accounts.title');
                $data['languageUrl'] = route('owner.accounts', ['lang' => $locale === 'ar' ? 'en' : 'ar']);
            }
            if ($view === 'accounts') {
                $accounts = app(StaffAccountCreation::class);
                $data['accounts'] = $accounts->listForOwner($request->session());
                $data['departments'] = $accounts->departmentsForOwner($request->session());
                $data['staffRoles'] = StaffAccountPolicy::ROLES;
            }
            if ($view === 'finance-recipients') {
                $perPage = (int) $request->query('per_page', '25');
                $perPage = in_array($perPage, FinanceRoutes::PER_PAGE, true) ? $perPage : 25;
                $data['pageTitle'] = __('finance_recipients.owner_title');
                $data['languageUrl'] = route('owner.finance-recipients', ['lang' => $locale === 'ar' ? 'en' : 'ar', 'per_page' => $perPage]);
                $data['routes'] = app(FinanceRoutes::class)->forOwner($request->session(), $perPage)
                    ->withPath(route('owner.finance-recipients'))->appends(['lang' => $locale, 'per_page' => $perPage]);
                $data['perPage'] = $perPage;
            }
            if (str_starts_with($view, 'finance-delivery')) {
                $data = $this->financeDeliveryData($request, $view, $data);
            }
            if ($view === 'visa') {
                // Read-only list of every department through the same validated filters; no review or write action exists here.
                $search = app(VisaRequestSearch::class);
                ['filters' => $data['filters'], 'invalid' => $data['invalid']] = $search->filters($request->query(), 'owner');
                $context = VisaRequestSearch::context($data['filters']);
                ['items' => $data['items'], 'options' => $data['options']] = $search->forOwner($request->session(), $data['filters']);
                $data['items']->withPath(route('owner.page', ['page' => 'visa']))->appends(['lang' => $locale] + $context);
                $page = $data['items']->currentPage() > 1 ? ['page' => $data['items']->currentPage()] : [];
                $data['languageUrl'] = route('owner.page', ['page' => 'visa', 'lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + $page);
                $data['perPage'] = $data['filters']['per_page'];
            }

            return response()->view('owner.'.$view, $data)->header('Cache-Control', str_starts_with($view, 'finance-delivery') || $view === 'visa' ? 'no-store, private' : 'no-store');
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            if (! str_starts_with($view, 'finance-delivery')) {
                throw $error;
            }
            Log::warning('finance_delivery_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.home', ['lang' => $locale])], 503, ['Cache-Control' => 'no-store, private']);
        }
    }

    private function financeDeliveryData(Request $request, string $view, array $data): array
    {
        $locale = $data['locale'];
        $other = $locale === 'ar' ? 'en' : 'ar';
        $reads = app(FinanceDeliveryReads::class);
        $filters = FinanceDeliveryReads::filters($request->query());
        $context = FinanceDeliveryReads::context($filters);
        $data += ['filters' => $filters, 'context' => $context, 'listRoute' => 'owner.finance-delivery', 'showRoute' => 'owner.finance-delivery.show', 'withDepartment' => true];
        if ($view === 'finance-delivery') {
            $data['pageTitle'] = __('finance_delivery.owner_title');
            $data['languageUrl'] = route('owner.finance-delivery', ['lang' => $other] + $context);
            $data['list'] = $reads->forOwner($request->session(), $filters)->withPath(route('owner.finance-delivery'))->appends(['lang' => $locale] + $context);

            return $data;
        }
        $id = (int) $request->route('id');
        $detail = $reads->ownerDetail($request->session(), $id);
        // Same 404 as an unknown address.
        abort_if($detail === null, 404, '', ['Cache-Control' => 'no-store, private']);
        $pages = ['recipient_page' => $detail['recipients']->currentPage(), 'attempt_page' => $detail['attempts']->currentPage()];
        foreach (['recipients', 'attempts'] as $key) {
            $detail[$key]->withPath(route('owner.finance-delivery.show', ['id' => $id]))->appends(['lang' => $locale] + $context + $pages);
        }
        $data['pageTitle'] = __('finance_delivery.owner_title');
        $data['languageUrl'] = route('owner.finance-delivery.show', ['id' => $id, 'lang' => $other] + $context + $pages);

        return $data + $detail;
    }

    private function ownerPageData(Request $request, string $current, object $owner): array
    {
        return self::presentation($this->locale($request), $owner, $current);
    }

    /**
     * The Owner shell's presentation data for an already verified Owner. Shared with the Owner's ticket screens
     * (TicketController), which render through the same Owner layout; it reads nothing and authorizes nothing.
     */
    public static function presentation(string $locale, object $owner, string $current): array
    {
        $presentation = [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'owner' => $owner, 'current' => $current,
            'overviewUrl' => route('owner.home', ['lang' => $locale]), 'sessionsUrl' => route('owner.sessions', ['lang' => $locale]),
            'departmentsUrl' => route('owner.departments', ['lang' => $locale]), 'workspaceUrls' => [],
        ];
        foreach (array_merge(...array_values(config('owner_workspace'))) as $pageKey) {
            $presentation['workspaceUrls'][$pageKey] = route('owner.page', ['page' => $pageKey, 'lang' => $locale]);
        }
        $presentation['workspaceUrls']['employees'] = route('owner.accounts', ['lang' => $locale]);
        // FIN-WORKSPACE: the files entry opens the real read-only department files, not the status page.
        $presentation['workspaceUrls']['files'] = route('owner.department-files.index', ['lang' => $locale]);
        // ADMIN-ANNOUNCEMENTS: the announcements entry opens the real announcements page.
        $presentation['workspaceUrls']['announcements'] = route('owner.announcements.index', ['lang' => $locale]);
        // HR-WORKSPACE: the HR entry opens the read-only daily summaries and complaints, not the status page.
        $presentation['workspaceUrls']['hr'] = route('owner.hr.summaries.index', ['lang' => $locale]);
        // CRM-V5-22: the settings entry opens the real report recipients settings, not the status page.
        $presentation['workspaceUrls']['settings'] = route('owner.report-recipients.index', ['lang' => $locale]);
        $presentation['financeRecipientsUrl'] = route('owner.finance-recipients', ['lang' => $locale]);
        $presentation['financeDeliveryUrl'] = route('owner.finance-delivery', ['lang' => $locale]);

        return $presentation;
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

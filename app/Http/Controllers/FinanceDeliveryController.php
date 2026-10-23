<?php

namespace App\Http\Controllers;

use App\Finance\FinanceDeliveryReads;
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
 * Head finance delivery tracking, read only. FinanceDeliveryReads authorizes every read with a fresh head/department check
 * and scopes it to the notification's own department snapshot; this controller only validates the query and renders.
 */
final class FinanceDeliveryController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly StaffSessions $sessions, private readonly FinanceDeliveryReads $reads) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request): Response {
            $filters = FinanceDeliveryReads::filters($request->query());
            $locale = $shell['locale'];
            $context = FinanceDeliveryReads::context($filters);
            $list = $this->reads->forHead($request->session(), $filters)
                ->withPath(route('staff.finance-delivery.index'))->appends(['lang' => $locale] + $context);

            return response()->view('staff.finance-delivery', $shell + [
                'list' => $list, 'filters' => $filters, 'context' => $context,
                'listRoute' => 'staff.finance-delivery.index', 'showRoute' => 'staff.finance-delivery.show', 'withDepartment' => false,
                'catalogLanguageUrl' => route('staff.finance-delivery.index', ['lang' => $locale === 'ar' ? 'en' : 'ar'] + $context),
            ], 200, self::NO_STORE);
        });
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $id): Response {
            $filters = FinanceDeliveryReads::filters($request->query());
            $locale = $shell['locale'];
            $detail = $this->reads->headDetail($request->session(), (int) $id);
            // A notification of another department is reported exactly like an unknown one.
            abort_if($detail === null, 404, '', self::NO_STORE);
            $context = FinanceDeliveryReads::context($filters);
            $pages = ['recipient_page' => $detail['recipients']->currentPage(), 'attempt_page' => $detail['attempts']->currentPage()];
            foreach (['recipients', 'attempts'] as $key) {
                $detail[$key]->withPath(route('staff.finance-delivery.show', ['id' => (int) $id]))->appends(['lang' => $locale] + $context + $pages);
            }

            return response()->view('staff.finance-delivery-show', $shell + $detail + [
                'filters' => $filters, 'context' => $context, 'listRoute' => 'staff.finance-delivery.index', 'withDepartment' => false,
                'catalogLanguageUrl' => route('staff.finance-delivery.show', ['id' => (int) $id, 'lang' => $locale === 'ar' ? 'en' : 'ar'] + $context + $pages),
            ], 200, self::NO_STORE);
        });
    }

    /** Session rejection goes to sign-in, a role outside the head gets the branded 403, a failure the static 503. */
    private function read(Request $request, callable $page): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);

            return $page($shell);
        } catch (ValidationException $error) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return response()->view('finance.delivery.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_delivery_unavailable', ['exception' => $error::class]);
            $locale = $this->locale($request);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    /** Same shell data as the other staff pages, read under the current-session check. */
    private function shell(Request $request): array
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'];
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}

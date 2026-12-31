<?php

namespace App\Http\Controllers;

use App\Finance\FinanceWorkbookConflict;
use App\Finance\FinanceWorkbooks;
use App\Finance\FinanceWorkbookSnapshot;
use App\Finance\FinanceWorkspaceAssets;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * FIN-V5-29 Finance workspace (staff.finance-workspace.*, behind EnsureFinanceWorkspaceEnabled). The page is the V5 shell
 * with the editor bundle; the browser then lists, creates, opens, saves and renames through the JSON routes below.
 * FinanceWorkbooks authorizes the current Finance member on every request and scopes every workbook to its creator; this
 * controller maps outcomes: 401 signed out, 404 not found or not yours, 409 stale save, 422 refused, 500 with a reference.
 */
final class FinanceWorkspaceController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly StaffSessions $sessions, private readonly FinanceWorkbooks $workbooks) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale);
            $data = $this->workbooks->index($request->session());

            return response()->view('finance.workspace.index', $shell + [
                'assets' => FinanceWorkspaceAssets::urls(),
                'clientConfig' => self::client($locale, 'edit') + [
                    'files' => $data['workbooks'],
                    'routes' => ['files' => route('staff.finance-workspace.files.index')],
                ],
                'catalogLanguageUrl' => route('staff.finance-workspace.index', ['lang' => $locale === 'ar' ? 'en' : 'ar']),
            ], 200, self::NO_STORE);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $locale]);
            }

            return response()->view('finance.reports.forbidden', $shell + ['catalogLanguageUrl' => route('staff.home', ['lang' => $locale === 'ar' ? 'en' : 'ar'])], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('finance_workspace_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    public function files(Request $request): JsonResponse|Response
    {
        return $this->json($request, fn (): JsonResponse => $this->ok(['files' => $this->workbooks->index($request->session())['workbooks']]));
    }

    public function store(Request $request): JsonResponse|Response
    {
        return $this->json($request, fn (): JsonResponse => $this->ok(['workbook' => $this->workbooks->create($request->session(),
            $request->only(['title', 'source', 'snapshot', 'notes', 'sheet', 'macro']))], 201));
    }

    /** The stored snapshot text is sent as it was stored, never decoded and re-encoded. */
    public function show(Request $request, string $id): JsonResponse|Response
    {
        return $this->json($request, function () use ($request, $id): Response {
            $opened = $this->workbooks->open($request->session(), (int) $id);

            return response('{"workbook":'.json_encode($opened['workbook'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).',"snapshot":'.$opened['snapshot'].'}', 200,
                ['Content-Type' => 'application/json', 'X-Content-Type-Options' => 'nosniff'] + self::NO_STORE);
        });
    }

    public function update(Request $request, string $id): JsonResponse|Response
    {
        return $this->json($request, fn (): JsonResponse => $this->ok(['workbook' => $this->workbooks->save($request->session(), (int) $id,
            $request->only(['revision', 'snapshot', 'sheet']))]));
    }

    public function rename(Request $request, string $id): JsonResponse|Response
    {
        return $this->json($request, fn (): JsonResponse => $this->ok(['workbook' => $this->workbooks->rename($request->session(), (int) $id, $request->input('title'))]));
    }

    /** The browser bundle's settings: language, CSRF, limits and its own strings. Shared with the read-only copy viewer. */
    public static function client(string $locale, string $mode): array
    {
        return ['mode' => $mode, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'csrf' => csrf_token(),
            'maxBytes' => FinanceWorkbookSnapshot::limit(), 'strings' => trans('finance_workspace.client', [], $locale)];
    }

    private function json(Request $request, callable $action): JsonResponse|Response
    {
        app()->setLocale($this->locale($request));
        try {
            $this->sessions->touch($request->session());

            return $action();
        } catch (ValidationException $error) {
            if (array_intersect(array_keys($error->errors()), ['login', 'session']) !== []) {
                return $this->ok(['error' => 'signed_out', 'message' => __('finance_workspace.errors.signed_out')], 401);
            }

            return $this->ok(['error' => 'refused', 'message' => (string) collect($error->errors())->flatten()->first(), 'errors' => $error->errors()], 422);
        } catch (FinanceWorkbookConflict $conflict) {
            return $this->ok(['error' => 'conflict', 'message' => __('finance_workspace.errors.conflict'), 'revision' => $conflict->revision, 'updated_at' => $conflict->updatedAt], 409);
        } catch (AuthorizationException) {
            return $this->ok(['error' => 'not_found', 'message' => __('finance_workspace.errors.not_found')], 404);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = (string) Str::uuid();
            Log::warning('finance_workspace_command_failed', ['exception' => $error::class, 'reference' => $reference]);

            return $this->ok(['error' => 'failed', 'message' => __('finance_workspace.errors.failed', ['reference' => $reference])], 500);
        }
    }

    private function ok(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, self::NO_STORE + ['X-Content-Type-Options' => 'nosniff'], JSON_UNESCAPED_UNICODE);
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

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
    }
}

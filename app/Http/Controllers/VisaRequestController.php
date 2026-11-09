<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Visa\EmployeeVisaRequests;
use App\Visa\VisaRequestCreation;
use App\Visa\VisaRequestInput;
use App\Visa\VisaRequestSearch;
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
use Throwable;

/**
 * Employee visa request screens. EmployeeVisaRequests and VisaRequestCreation authorize every read and the save;
 * this controller only parses the non-personal selection, maps the passport lines and renders the result.
 * The create page is always the complete one-page form. With JavaScript the catalog choices are searched in place
 * through options(); without it the warned GET picker on the same page is the fallback. The form itself only POSTs.
 */
final class VisaRequestController extends Controller
{
    /** Selection kind => request field. */
    public const IDS = ['country' => 'country_id', 'type' => 'visa_type_id', 'service' => 'service_id', 'supplier' => 'supplier_id'];

    /** Kinds that cannot apply to a mode are never carried for it (the backend refuses them). */
    private const NOT_FOR_MODE = ['visa' => ['service'], 'service' => ['type'], 'other' => ['type', 'service']];

    private const ID = '/\A[1-9][0-9]{0,18}\z/';

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly EmployeeVisaRequests $requests,
        private readonly VisaRequestCreation $creation,
    ) {}

    /** The employee's own requests with validated search and filters; personal search terms stay in this no-store page. */
    public function index(Request $request, VisaRequestSearch $search): Response|RedirectResponse|JsonResponse
    {
        ['filters' => $filters, 'invalid' => $invalid] = $search->filters($request->query(), 'employee');
        $context = VisaRequestSearch::context($filters);

        return $this->screen($request, function (array $shell) use ($request, $search, $filters, $invalid, $context): Response {
            ['items' => $items, 'options' => $options] = $search->forEmployee($request->session(), $filters);
            $items->withPath(route('staff.visa-requests.index'))->appends(['lang' => $shell['locale']] + $context);
            $page = $items->currentPage() > 1 ? ['page' => $items->currentPage()] : [];

            return response()->view('visa.requests.index', $shell + [
                'items' => $items, 'perPage' => $filters['per_page'], 'filters' => $filters, 'invalid' => $invalid, 'options' => $options,
                'catalogLanguageUrl' => route('staff.visa-requests.index', ['lang' => $this->otherLocale($request)] + $context + $page),
            ], 200, ['Cache-Control' => 'no-store, private']);
        });
    }

    /**
     * The complete one-page form. The GET query carries only the non-personal fallback selection (mode, catalog IDs,
     * picker kind, search and page); an old stage=form link is accepted and simply shows the same page.
     */
    public function create(Request $request): Response|RedirectResponse|JsonResponse
    {
        $state = $this->state($request->query());

        return $this->screen($request, function (array $shell) use ($request, $state): Response {
            [$state, $chosen, $notices] = $this->reconcile($state, $this->requests->selection($request->session(), $state['ids']));
            $hidden = ['request_mode' => $state['mode']];
            foreach (self::IDS as $kind => $field) {
                $hidden[$field] = $state['ids'][$kind] === null ? null : (string) $state['ids'][$kind];
            }
            $options = null;
            $searchError = null;
            if ($state['picker'] !== null) {
                try {
                    $options = $this->requests->options($request->session(), $state['picker'], $state['ids']['country'], $state['q']);
                } catch (ValidationException $error) {
                    if (isset($error->errors()['login'])) {
                        throw $error;
                    }
                    $searchError = $error->errors()['q'][0] ?? null;
                    $options = $this->requests->options($request->session(), $state['picker'], $state['ids']['country'], null);
                }
                $options->withPath(route('staff.visa-requests.create'))->appends($this->query($state, ['page' => null]));
            }

            // A fresh key on every page load: each deliberate visit is a new intended request. A failed save keeps its key.
            return $this->form($request, $shell + [
                'state' => $state, 'chosen' => $chosen, 'notices' => $notices, 'options' => $options, 'searchError' => $searchError,
                'key' => bin2hex(random_bytes(16)), 'hidden' => array_filter($hidden),
            ]);
        });
    }

    /**
     * JSON lookup for the in-place choice controls: active entries of one kind, 25 per page, through the same
     * EmployeeVisaRequests::options() as the fallback picker. Read-only; every outcome is an explicit JSON status.
     */
    public function options(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale);
            // The employee check runs before any parameter is judged, so other roles always get the refusal.
            $this->requests->selection($request->session(), []);
            $lookup = $this->lookup($request->query());
            if ($lookup['kind'] === 'supplier' && mb_strlen(trim($lookup['q'] ?? ''), 'UTF-8') < 2) {
                // Suppliers are only suggested after two typed characters; this is not a search result.
                return $this->lookupResponse(['items' => [], 'page' => 1, 'last_page' => 1, 'total' => 0, 'short' => true]);
            }
            $page = $this->requests->options($request->session(), $lookup['kind'], $lookup['country'], $lookup['q']);
        } catch (AuthorizationException $error) {
            return $this->lookupResponse(['message' => __($shell === [] ? 'visa_request_ui.session_expired' : 'visa_request.forbidden')], $shell === [] ? 401 : 403);
        } catch (ValidationException $error) {
            if ($shell === [] || isset($error->errors()['login'])) {
                return $this->lookupResponse(['message' => __('visa_request_ui.session_expired')], 401);
            }

            return $this->lookupResponse(['message' => __('visa_request_ui.lookup_invalid'), 'errors' => $error->errors()], 422);
        } catch (Throwable $error) {
            Log::warning('visa_request_lookup_unavailable', ['exception' => $error::class]);

            return $this->lookupResponse(['message' => __('visa_request_ui.lookup_failed')], 503);
        }
        $items = [];
        foreach ($page->items() as $row) {
            $items[] = ['id' => (int) $row->id, 'name_ar' => $row->name_ar, 'name_en' => $row->name_en]
                + ($lookup['kind'] === 'service' ? ['route' => (int) $row->requires_transport_route === 1] : []);
        }

        return $this->lookupResponse(['items' => $items, 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    /** Lookup query: a known kind, an optional country ID, an optional search and a bounded page; anything else is refused. */
    private function lookup(array $query): array
    {
        $errors = [];
        $kind = is_string($query['kind'] ?? null) && isset(self::IDS[$query['kind']]) ? $query['kind'] : null;
        if ($kind === null) {
            $errors['kind'] = [__('visa_request.invalid')];
        }
        $country = $query['country_id'] ?? null;
        if ($country !== null && (! is_string($country) || preg_match('/\A[1-9][0-9]{0,9}\z/', $country) !== 1)) {
            $errors['country_id'] = [__('visa_request.invalid')];
        }
        if (in_array($kind, ['type', 'service'], true) && $country === null) {
            $errors['country_id'] = [__('visa_request.required')];
        }
        $q = $query['q'] ?? null;
        if ($q !== null && ! is_string($q)) {
            $errors['q'] = [__('visa_request_ui.search_invalid')];
        }
        $page = $query['page'] ?? '1';
        if (! is_string($page) || preg_match('/\A[1-9][0-9]{0,4}\z/', $page) !== 1) {
            $errors['page'] = [__('visa_request.invalid')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['kind' => $kind, 'country' => $country === null ? null : (int) $country, 'q' => $q];
    }

    private function lookupResponse(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private');
    }

    /**
     * Native multipart and XHR share this action. Shell and chosen labels are read BEFORE saving, so a failed save is
     * re-rendered from memory without querying a database that may be failing. Nothing here stores input in the session.
     */
    public function store(Request $request): Response|RedirectResponse|JsonResponse
    {
        $submission = $this->submission($request);
        try {
            $shell = $this->shell($request, $this->locale($request));
            $chosen = $this->requests->selection($request->session(), $submission['state']['ids']);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            // Nothing was attempted. Known limitation: the native page cannot redraw the draft without the shell, so it only says so.
            Log::warning('visa_request_create_unavailable', ['exception' => $error::class]);

            return $request->expectsJson()
                ? response()->json(['message' => __('visa_request_ui.unavailable'), 'outcome' => 'not_attempted'], 503)
                : response()->view('visa.requests.unavailable', ['locale' => $this->locale($request), 'direction' => $this->locale($request) === 'ar' ? 'rtl' : 'ltr'], 503);
        }
        // Everything a re-render needs is read now, so a failed save never queries the database again.
        $page = $shell + ['state' => $submission['state'], 'chosen' => $chosen, 'key' => $submission['key'], 'hidden' => $submission['hidden'], 'old' => $submission['old']];

        try {
            if ($submission['extraFiles'] !== []) {
                throw ValidationException::withMessages(array_fill_keys($submission['extraFiles'], [__('visa_request.unknown_field')]));
            }
            $result = $this->creation->create($request->session(), $submission['key'], $submission['input'], $submission['attachments']);
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }
            $errors = $this->errors($error->errors());

            return $request->expectsJson()
                ? response()->json(['message' => __('visa_request_ui.fix_errors'), 'errors' => $errors], 422)
                : $this->form($request, $page + ['errors' => $errors, 'keyProblem' => isset($error->errors()['idempotency_key'])], 422);
        } catch (Throwable $error) {
            // The save may have committed: never report success, keep the key, log the exception class only (no SQL or bindings).
            Log::warning('visa_request_create_uncertain', ['exception' => $error::class]);

            return $request->expectsJson()
                ? response()->json(['message' => __('visa_request_ui.uncertain'), 'outcome' => 'uncertain'], 503)
                : $this->form($request, $page + ['outcome' => 'uncertain'], 503);
        }

        $show = route('staff.visa-requests.show', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]);
        // The flashed status carries only the request number.
        $request->session()->flash('status', __($result['replayed'] ? 'visa_request_ui.replayed' : 'visa_request_ui.created', ['id' => $result['public_id']]));

        return $request->expectsJson()
            ? response()->json(['redirect' => $show, 'public_id' => $result['public_id'], 'replayed' => $result['replayed']], $result['replayed'] ? 200 : 201)
            : redirect()->to($show, 303);
    }

    /**
     * Splits the POST into service input and render context. Only the protocol keys (_token, idempotency_key and the
     * passport_lines mapping) are removed; every other field reaches the service, which rejects unknown input.
     */
    private function submission(Request $request): array
    {
        $body = $request->request->all();
        // Multipart test clients leave an empty body placeholder after separating uploaded files.
        $unexpectedAttachmentBody = array_key_exists('attachments', $body) && $body['attachments'] !== [];
        unset($body['attachments']);
        $key = is_string($body['idempotency_key'] ?? null) ? $body['idempotency_key'] : '';
        unset($body['_token'], $body['idempotency_key']);
        $old = array_filter($body, fn (mixed $value, mixed $field): bool => is_string($value) && in_array($field, self::visibleFields(), true), ARRAY_FILTER_USE_BOTH);
        // The submitted mode and IDs are echoed exactly, so a failed save never silently changes the payload.
        $hidden = array_filter($body, fn (mixed $value, mixed $field): bool => is_string($value) && in_array($field, ['request_mode', ...array_values(self::IDS)], true), ARRAY_FILTER_USE_BOTH);
        if (array_key_exists('passport_lines', $body) && ! array_key_exists('passports', $body) && (is_string($body['passport_lines']) || $body['passport_lines'] === null)) {
            // One passport per line; trailing blank lines are layout, every other line is submitted as typed.
            $text = rtrim((string) $body['passport_lines'], " \t\r\n");
            $body['passports'] = $text === '' ? [] : preg_split('/\r\n|\r|\n/', $text);
            unset($body['passport_lines']);
        }
        $files = $request->files->all();
        unset($files['attachments']);
        $selection = ['mode' => $hidden['request_mode'] ?? null, 'lang' => $this->locale($request)];
        foreach (self::IDS as $field) {
            $selection[$field] = $hidden[$field] ?? null;
        }

        return [
            'input' => $body, 'key' => $key, 'old' => $old, 'hidden' => $hidden, 'state' => $this->state($selection),
            'attachments' => $request->file('attachments'),
            'extraFiles' => [...array_map('strval', array_keys($files)), ...($unexpectedAttachmentBody ? ['attachments'] : [])],
        ];
    }

    public function show(Request $request, string $publicId): Response|RedirectResponse|JsonResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $publicId): Response {
            $item = $this->requests->detail($request->session(), $publicId);
            abort_if($item === null, 404);

            return response()->view('visa.requests.show', $shell + [
                'item' => $item,
                'catalogLanguageUrl' => route('staff.visa-requests.show', ['publicId' => $item->public_id, 'lang' => $this->otherLocale($request)]),
            ]);
        });
    }

    /** Request fields that have a visible control on the final form; only these are echoed back after a failure. */
    public static function visibleFields(): array
    {
        return ['custom_supplier_name', 'transport_from', 'transport_to', 'payment_status', 'cash_location', 'cash_method', 'cash_channel', 'customer_type', 'customer_name', 'phone',
            'submission_date', 'currency_code', 'sale_amount', 'cost_amount', 'initial_notes', 'passport_lines'];
    }

    /**
     * The one-page form. $page holds the shell, state, chosen rows, key and hidden choice values; on a GET also the
     * fallback picker notices/options, and after a failed save the old input, errors, outcome and keyProblem.
     */
    private function form(Request $request, array $page, int $status = 200): Response
    {
        $state = $page['state'];

        return response()->view('visa.requests.form', [
            'old' => [], 'outcome' => null, 'keyProblem' => false, 'notices' => [], 'options' => null, 'searchError' => null, ...$page,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($page['errors'] ?? [])), 'failed' => $status !== 200,
            'route' => $page['chosen']['service'] !== null && (int) $page['chosen']['service']->requires_transport_route === 1,
            'link' => fn (array $changes = []): string => route('staff.visa-requests.create', $this->query($state, $changes)),
            'newUrl' => route('staff.visa-requests.create', ['lang' => $state['lang']]),
            'catalogLanguageUrl' => route('staff.visa-requests.create', $this->query($state, ['lang' => $this->otherLocale($request)])),
        ], $status);
    }

    /** Service errors keyed for the form: passport and file positions become readable line/file messages on their control. */
    private function errors(array $errors): array
    {
        $mapped = [];
        foreach ($errors as $field => $messages) {
            if (preg_match('/\A(passports|attachments)\.([0-9]+)\z/', (string) $field, $match) === 1) {
                $label = $match[1] === 'passports' ? 'visa_request_ui.passport_line' : 'visa_request_ui.file_number';
                $target = $match[1] === 'passports' ? 'passport_lines' : 'attachments';
                foreach ($messages as $message) {
                    $mapped[$target][] = __($label, ['number' => (int) $match[2] + 1]).' '.$message;
                }

                continue;
            }
            $target = match (true) {
                $field === 'passports' => 'passport_lines',
                in_array($field, ['attachments', 'request_mode', ...array_values(self::IDS), ...self::visibleFields()], true) => $field,
                default => 'form',
            };
            $mapped[$target] = [...($mapped[$target] ?? []), ...$messages];
        }

        return $mapped;
    }

    /** Session rejection goes to sign-in (401 for XHR); a valid non-employee session gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse|JsonResponse
    {
        $locale = $this->locale($request);
        if ($error instanceof ValidationException || $shell === []) {
            return $request->expectsJson()
                ? response()->json(['message' => __('visa_request_ui.session_expired')], 401)
                : redirect()->route('login', ['lang' => $locale])->withErrors($error instanceof ValidationException ? $error->errors() : []);
        }

        return $request->expectsJson()
            ? response()->json(['message' => __('visa_request.forbidden')], 403)
            : response()->view('visa.requests.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $this->otherLocale($request)]),
            ], 403);
    }

    private function screen(Request $request, callable $action): Response|RedirectResponse|JsonResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request, $this->locale($request));

            return $action($shell);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
    }

    /** Same shell data as the other staff pages, read under the current-session check. */
    private function shell(Request $request, string $locale): array
    {
        app()->setLocale($locale);
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'];
    }

    /** Parses only non-personal selection values; malformed values are treated as not chosen. */
    private function state(array $query): array
    {
        $mode = in_array($query['mode'] ?? null, VisaRequestInput::MODES, true) ? $query['mode'] : null;
        $ids = [];
        foreach (self::IDS as $kind => $field) {
            $value = $query[$field] ?? null;
            $ids[$kind] = is_string($value) && preg_match(self::ID, $value) === 1
                && (strlen($value) < strlen((string) PHP_INT_MAX) || strcmp($value, (string) PHP_INT_MAX) <= 0)
                && ($mode === null || ! in_array($kind, self::NOT_FOR_MODE[$mode], true))
                ? (int) $value : null;
        }
        $picker = is_string($query['picker'] ?? null) && isset(self::IDS[$query['picker']]) ? $query['picker'] : null;
        if ($picker !== null && ($mode === null || in_array($picker, self::NOT_FOR_MODE[$mode], true)
            || (in_array($picker, ['type', 'service'], true) && $ids['country'] === null))) {
            $picker = null;
        }

        return [
            'mode' => $mode, 'ids' => $ids, 'picker' => $picker,
            'q' => $picker !== null && is_string($query['q'] ?? null) ? $query['q'] : null,
            'lang' => ($query['lang'] ?? null) === 'en' ? 'en' : 'ar',
        ];
    }

    /** Drops unknown IDs and types/services of another country, with a notice instead of a silent change. */
    private function reconcile(array $state, array $chosen): array
    {
        $notices = [];
        foreach (self::IDS as $kind => $field) {
            if ($state['ids'][$kind] === null) {
                continue;
            }
            $row = $chosen[$kind];
            $foreign = $row !== null && in_array($kind, ['type', 'service'], true) && (int) $row->country_id !== (int) $state['ids']['country'];
            if ($row === null || $foreign) {
                $notices[] = __('visa_request_ui.selection_dropped', ['kind' => __('visa_request_ui.kinds.'.$kind)]);
                $state['ids'][$kind] = null;
                $chosen[$kind] = null;
            }
        }

        return [$state, $chosen, $notices];
    }

    /** The GET query for a selection state; only mode, IDs, picker, search, page and lang ever appear. */
    private function query(array $state, array $changes = []): array
    {
        $query = ['lang' => $state['lang'], 'mode' => $state['mode']];
        foreach (self::IDS as $kind => $field) {
            $query[$field] = $state['ids'][$kind];
        }
        $query += ['picker' => $state['picker'], 'q' => $state['q']];

        return array_filter(array_replace($query, $changes), fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }

    private function otherLocale(Request $request): string
    {
        return $this->locale($request) === 'ar' ? 'en' : 'ar';
    }
}

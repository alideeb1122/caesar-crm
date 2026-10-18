<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Visa\EmployeeVisaRequests;
use App\Visa\VisaRequestCreation;
use App\Visa\VisaRequestInput;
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
 * this controller only parses the non-personal GET selection, maps the passport lines and renders the result.
 * Catalog choices are made by GET before any personal data or file is entered; the final form only POSTs.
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

    public function index(Request $request): Response|RedirectResponse|JsonResponse
    {
        $perPage = (int) $request->query('per_page', '25');
        $perPage = in_array($perPage, EmployeeVisaRequests::PER_PAGE, true) ? $perPage : 25;

        return $this->screen($request, function (array $shell) use ($request, $perPage): Response {
            $items = $this->requests->own($request->session(), $perPage)
                ->withPath(route('staff.visa-requests.index'))->appends(['lang' => $shell['locale'], 'per_page' => $perPage]);
            $page = $items->currentPage() > 1 ? ['page' => $items->currentPage()] : [];

            return response()->view('visa.requests.index', $shell + [
                'items' => $items, 'perPage' => $perPage,
                'catalogLanguageUrl' => route('staff.visa-requests.index', ['lang' => $this->otherLocale($request), 'per_page' => $perPage, ...$page]),
            ]);
        });
    }

    /** GET-only selection: mode, catalog IDs, picker kind, search and page. The final form step follows once the choice is complete. */
    public function create(Request $request): Response|RedirectResponse|JsonResponse
    {
        $state = $this->state($request->query());

        return $this->screen($request, function (array $shell) use ($request, $state): Response {
            [$state, $chosen, $notices] = $this->reconcile($state, $this->requests->selection($request->session(), $state['ids']));
            $ready = $this->ready($state, $chosen);
            if ($state['stage'] === 'form' && $ready) {
                $hidden = ['request_mode' => $state['mode']];
                foreach (self::IDS as $kind => $field) {
                    $hidden[$field] = $state['ids'][$kind] === null ? null : (string) $state['ids'][$kind];
                }

                // A fresh key only here: each explicit visit to the final step is a new intended request.
                return $this->form($request, $shell + ['state' => $state, 'chosen' => $chosen, 'key' => bin2hex(random_bytes(16)), 'hidden' => array_filter($hidden)]);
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

            return response()->view('visa.requests.create', $shell + [
                'state' => $state, 'chosen' => $chosen, 'notices' => $notices, 'ready' => $ready, 'options' => $options, 'searchError' => $searchError,
                'link' => fn (array $changes = []): string => route('staff.visa-requests.create', $this->query($state, $changes)),
                'catalogLanguageUrl' => route('staff.visa-requests.create', $this->query($state, ['lang' => $this->otherLocale($request)])),
            ]);
        });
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
        return ['custom_supplier_name', 'transport_from', 'transport_to', 'payment_status', 'customer_type', 'customer_name', 'phone',
            'submission_date', 'currency_code', 'sale_amount', 'cost_amount', 'initial_notes', 'passport_lines'];
    }

    /**
     * The final form step. $page holds the shell, state, chosen rows, key and hidden choice values, plus old input,
     * errors, outcome and keyProblem after a failed save.
     */
    private function form(Request $request, array $page, int $status = 200): Response
    {
        $state = $page['state'];

        return response()->view('visa.requests.form', [
            'old' => [], 'outcome' => null, 'keyProblem' => false, ...$page,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($page['errors'] ?? [])), 'failed' => $status !== 200,
            'route' => $page['chosen']['service'] !== null && (int) $page['chosen']['service']->requires_transport_route === 1,
            'changeUrl' => route('staff.visa-requests.create', $this->query($state, ['stage' => null])),
            'newUrl' => route('staff.visa-requests.create', ['lang' => $state['lang']]),
            'catalogLanguageUrl' => route('staff.visa-requests.create', $this->query($state, ['stage' => 'form', 'lang' => $this->otherLocale($request)])),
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
            'stage' => ($query['stage'] ?? null) === 'form' ? 'form' : null,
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

    private function ready(array $state, array $chosen): bool
    {
        $required = ['visa' => ['country', 'type'], 'service' => ['country', 'service'], 'other' => []][$state['mode']] ?? null;
        if ($required === null) {
            return false;
        }
        foreach (self::IDS as $kind => $field) {
            $row = $chosen[$kind];
            if (($row === null && in_array($kind, $required, true)) || ($row !== null && $row->status !== 'active')) {
                return false;
            }
        }

        return true;
    }

    /** The GET query for a selection state; only mode, IDs, picker, search, page, stage and lang ever appear. */
    private function query(array $state, array $changes = []): array
    {
        $query = ['lang' => $state['lang'], 'mode' => $state['mode']];
        foreach (self::IDS as $kind => $field) {
            $query[$field] = $state['ids'][$kind];
        }
        $query += ['picker' => $state['picker'], 'q' => $state['q'], 'stage' => $state['stage']];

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

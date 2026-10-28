<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Reservations\GroundCreation;
use App\Reservations\GroundInput;
use App\Reservations\GroundReminders;
use App\Reservations\GroundRequests;
use App\Reservations\TicketInput;
use App\Reservations\TicketSuppliers;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Internal ground transport screens for the active reservations employee and head (S-07-U1). GroundRequests,
 * TicketSuppliers and GroundCreation authorize every read and the save; this controller only parses non-personal query
 * values, separates the protocol keys (CSRF, idempotency_key, lang, attachments[]) from the GroundInput fields and renders.
 * The supplier is chosen through options() with JavaScript, or through the GET search on the same page without it.
 *
 * The owner* actions are the Owner's read-only entry to the same list and detail: only these Owner routes select the
 * Owner session and the Owner shell. The Owner has no create, supplier or correction action here.
 */
final class GroundController extends Controller
{
    public const PUBLIC_ID = 'GRD-[0-9]{4}-[0-9]{6,19}';

    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    /** The list's own query keys; anything else in the query is ignored, never echoed. */
    private const FILTERS = ['currency' => TicketInput::CURRENCIES, 'payment' => TicketInput::PAYMENT_STATUSES, 'customer' => TicketInput::CUSTOMER_TYPES];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly GroundRequests $orders,
        private readonly TicketSuppliers $suppliers,
        private readonly GroundCreation $creation,
        private readonly GroundReminders $reminders,
    ) {}

    /** Own orders (employee) or department orders (head), newest first. */
    public function index(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, false);
    }

    /** Every department's orders for the Owner, read-only. */
    public function ownerIndex(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, true);
    }

    public function show(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->detail($request, $publicId, false);
    }

    public function ownerShow(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->detail($request, $publicId, true);
    }

    private function listing(Request $request, bool $asOwner): Response|RedirectResponse
    {
        // Filter errors are translated before the shell would set the locale.
        app()->setLocale($this->locale($request));
        [$filters, $context, $errors] = $this->filters($request);
        $page = $this->page($request->query('page'));

        return $this->screen($request, $asOwner, function (array $shell) use ($request, $filters, $context, $errors, $page, $asOwner): Response {
            $items = $this->orders->list($request->session(), $filters + ['page' => $page], $asOwner);
            $items->withPath(route($shell['groundRoutes'].'index'))->appends(['lang' => $shell['locale']] + $context);

            return $this->view('reservations.ground.index', $shell + [
                'items' => $items, 'filters' => $context, 'errors' => $this->bag($errors),
                'catalogLanguageUrl' => route($shell['groundRoutes'].'index', ['lang' => $this->otherLocale($request)] + $context + ($page > 1 ? ['page' => $page] : [])),
            ]);
        });
    }

    /**
     * Bounded list filters: one search term, three code filters and a Damascus trip-date range. An invalid value is
     * reported on its field and dropped; it never reaches the query or the page links.
     *
     * @return array{0: array, 1: array<string, string>, 2: array<string, list<string>>}
     */
    private function filters(Request $request): array
    {
        $errors = [];
        $context = [];
        $q = $request->query('q');
        if ($q !== null && (! is_string($q) || ! mb_check_encoding($q, 'UTF-8') || mb_strlen($q, 'UTF-8') > GroundRequests::SEARCH_MAX
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $q) !== 0)) {
            $errors['q'] = [__('reservation_ground_ui.search_invalid', ['max' => GroundRequests::SEARCH_MAX])];
            $q = null;
        }
        $q = is_string($q) && trim($q) !== '' ? trim($q) : null;
        if ($q !== null) {
            $context['q'] = $q;
        }
        $filters = ['q' => $q];
        foreach (self::FILTERS as $name => $allowed) {
            $value = $request->query($name);
            if ($value !== null && $value !== '' && (! is_string($value) || ! in_array($value, $allowed, true))) {
                $errors[$name] = [__('reservation_ground_ui.filter_invalid')];
            }
            $filters[$name] = is_string($value) && in_array($value, $allowed, true) ? $value : null;
            if ($filters[$name] !== null) {
                $context[$name] = $filters[$name];
            }
        }
        $days = [];
        foreach (['trip_from', 'trip_to'] as $name) {
            $value = $request->query($name);
            $days[$name] = null;
            if ($value === null || $value === '') {
                continue;
            }
            $day = is_string($value) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value) === 1
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(TicketInput::TIMEZONE)) : false;
            if ($day === false || $day->format('Y-m-d') !== $value) {
                $errors[$name] = [__('reservation_ground_ui.date_invalid')];

                continue;
            }
            $days[$name] = $day;
        }
        if ($days['trip_from'] !== null && $days['trip_to'] !== null && $days['trip_from'] > $days['trip_to']) {
            $errors['trip_to'] = [__('reservation_ground_ui.date_order')];
            $days['trip_to'] = null;
        }
        foreach ($days as $name => $day) {
            if ($day !== null) {
                $context[$name] = $day->format('Y-m-d');
            }
        }
        // The earliest local day can start before MariaDB's UTC DATETIME range; no stored trip can precede that range.
        $utc = fn (?DateTimeImmutable $day): ?string => $day === null ? null
            : max('1000-01-01 00:00:00', $day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        // Whole Damascus days: from the start of the first day up to, not including, the start of the day after the last.
        $filters['trip_from_utc'] = $utc($days['trip_from']);
        $filters['trip_before_utc'] = $utc($days['trip_to']?->modify('+1 day'));

        return [$filters, $context, $errors];
    }

    /** The one-page form. The GET query carries only the non-personal supplier search (q, supplier_id, page, lang). */
    public function create(Request $request): Response|RedirectResponse
    {
        $supplierId = $this->id($request->query('supplier_id'));

        return $this->screen($request, false, function (array $shell) use ($request, $supplierId): Response {
            $chosen = $this->suppliers->active($request->session(), $supplierId);
            [$options, $searchError, $q] = $this->picker($request, $shell, $chosen?->id);

            // A fresh key on every page load: each deliberate visit is a new intended order. A failed save keeps its key.
            return $this->form($request, $shell + [
                'chosen' => $chosen, 'options' => $options, 'searchError' => $searchError, 'q' => $q, 'old' => [],
                'key' => bin2hex(random_bytes(16)), 'notice' => $supplierId !== null && $chosen === null ? __('reservation_ground_ui.supplier_dropped') : null,
            ]);
        });
    }

    /**
     * JSON supplier lookup for the in-place picker: active suppliers, 25 per page, through the ticket supplier reads.
     * A blank search lists the first page; a one-character search is answered as "keep typing".
     */
    public function options(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale, false);
            $q = $request->query('q');
            $page = $request->query('page', '1');
            $errors = [];
            if ($q !== null && ! is_string($q)) {
                $errors['q'] = [__('reservation_ground_ui.search_invalid', ['max' => TicketSuppliers::SEARCH_MAX])];
            }
            if (! is_string($page) || preg_match('/\A[1-9][0-9]{0,4}\z/', $page) !== 1) {
                $errors['page'] = [__('reservation_ground.invalid')];
            }
            // The creator check runs before parameters are judged, so other roles always get the refusal.
            $this->suppliers->active($request->session(), null);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            if (is_string($q) && mb_strlen(trim($q), 'UTF-8') === 1) {
                return $this->json(['items' => [], 'page' => 1, 'last_page' => 1, 'total' => 0, 'short' => true]);
            }
            $result = $this->suppliers->options($request->session(), $q, (int) $page);
        } catch (AuthorizationException) {
            return $this->json(['message' => __($shell === [] ? 'reservation_ground_ui.session_expired' : 'reservation_ground_ui.forbidden')], $shell === [] ? 401 : 403);
        } catch (ValidationException $error) {
            if ($shell === [] || isset($error->errors()['login'])) {
                return $this->json(['message' => __('reservation_ground_ui.session_expired')], 401);
            }

            return $this->json(['message' => __('reservation_ground_ui.lookup_invalid'), 'errors' => $error->errors()], 422);
        } catch (Throwable $error) {
            Log::warning('reservation_ground_supplier_lookup_unavailable', ['exception' => $error::class]);

            return $this->json(['message' => __('reservation_ground_ui.lookup_failed')], 503);
        }
        $items = array_map(fn (object $row): array => ['id' => (int) $row->id, 'name_ar' => $row->name_ar, 'name_en' => $row->name_en], $result->items());

        return $this->json(['items' => $items, 'page' => $result->currentPage(), 'last_page' => $result->lastPage(), 'total' => $result->total()]);
    }

    /**
     * Shell and the chosen supplier are read BEFORE saving, so a failed save is re-rendered from memory without querying a
     * database that may be failing. Nothing here stores order input in the session, the query string or the log.
     */
    public function store(Request $request): Response|RedirectResponse
    {
        $submission = $this->submission($request);
        try {
            $shell = $this->shell($request, $this->locale($request), false);
            $chosen = $this->suppliers->active($request->session(), $this->id($submission['old']['supplier_id'] ?? null));
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            // Nothing was attempted; without the shell the draft cannot be redrawn, so the page only says so.
            Log::warning('reservation_ground_create_unavailable', ['exception' => $error::class]);

            return response(__('reservation_ground_ui.unavailable_plain'), 503, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $page = $shell + ['chosen' => $chosen, 'key' => $submission['key'], 'old' => $submission['old'], 'options' => null, 'searchError' => null, 'q' => '', 'notice' => null];

        try {
            if ($submission['extra'] !== []) {
                throw ValidationException::withMessages(array_fill_keys($submission['extra'], [__('reservation_ground.unknown_field')]));
            }
            $result = $this->creation->create($request->session(), $submission['key'], $submission['input'], $submission['attachments']);
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->form($request, $page + ['errors' => $this->errors($error->errors()), 'keyProblem' => isset($error->errors()['idempotency_key'])], 422);
        } catch (Throwable $error) {
            // The save may have committed: never report success, keep the key, log the exception class only.
            Log::warning('reservation_ground_create_uncertain', ['exception' => $error::class]);

            return $this->form($request, $page + ['outcome' => 'uncertain'], 503);
        }

        // The flashed status carries only the order number.
        $request->session()->flash('status', __($result['replayed'] ? 'reservation_ground_ui.replayed' : 'reservation_ground_ui.created', ['id' => $result['public_id']]));

        return redirect()->to(route('staff.reservation-ground.show', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    private function detail(Request $request, string $publicId, bool $asOwner): Response|RedirectResponse
    {
        return $this->screen($request, $asOwner, function (array $shell) use ($request, $publicId, $asOwner): Response {
            $order = $this->orders->detail($request->session(), $publicId, $asOwner);
            abort_if($order === null, 404);
            try {
                // Read-only state of the current version's reminder; a failed read is shown as unavailable, never as "sent".
                $reminder = $this->reminders->state($request->session(), $order->public_id, $asOwner) ?? ['status' => 'unavailable'];
            } catch (AuthorizationException|ValidationException $error) {
                throw $error;
            } catch (Throwable $error) {
                Log::warning('reservation_ground_reminder_unavailable', ['exception' => $error::class]);
                $reminder = ['status' => 'unavailable'];
            }

            return $this->view('reservations.ground.show', $shell + [
                'order' => $order, 'reminder' => $reminder,
                'catalogLanguageUrl' => route($shell['groundRoutes'].'show', ['publicId' => $order->public_id, 'lang' => $this->otherLocale($request)]),
            ]);
        });
    }

    /**
     * The no-JavaScript supplier search: the options page, its error and the term (empty when not searching). A blank
     * search lists the first page; a one-character search asks to keep typing.
     */
    private function picker(Request $request, array $shell, ?int $chosenId): array
    {
        $q = $request->query('q');
        if (! is_string($q)) {
            return [null, null, ''];
        }
        $searchError = null;
        try {
            $term = mb_strlen(trim($q), 'UTF-8') === 1 ? null : $q;
            $searchError = $term === null && trim($q) !== '' ? __('reservation_ground_ui.search_short') : null;
            $options = $this->suppliers->options($request->session(), $term, $this->page($request->query('page')));
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                throw $error;
            }
            $searchError = $error->errors()['q'][0] ?? __('reservation_ground.invalid');
            $options = $this->suppliers->options($request->session(), null, 1);
        }
        $options->withPath(route('staff.reservation-ground.create'))
            ->appends(array_filter(['lang' => $shell['locale'], 'q' => $q, 'supplier_id' => $chosenId], fn (mixed $value): bool => $value !== null));

        return [$options, $searchError, $q];
    }

    /**
     * Strict body allowlist: only the protocol keys (_token, idempotency_key, lang, attachments[]) are removed; every
     * other body field reaches GroundInput, which refuses unknown or server-owned fields. Uploaded files other than
     * attachments[] are refused here.
     */
    private function submission(Request $request): array
    {
        $body = $request->request->all();
        // Multipart test clients leave an empty body placeholder after separating uploaded files.
        $unexpectedBody = array_key_exists('attachments', $body) && $body['attachments'] !== [];
        unset($body['attachments']);
        $key = is_string($body['idempotency_key'] ?? null) ? $body['idempotency_key'] : '';
        unset($body['_token'], $body['idempotency_key'], $body['lang']);
        $files = $request->files->all();
        unset($files['attachments']);

        return [
            'input' => $body, 'key' => $key,
            'old' => array_filter($body, fn (mixed $value, mixed $field): bool => is_string($value) && in_array($field, GroundInput::FIELDS, true), ARRAY_FILTER_USE_BOTH),
            'attachments' => $this->attachments($request->file('attachments')),
            'extra' => [...array_map('strval', array_keys($files)), ...($unexpectedBody ? ['attachments'] : [])],
        ];
    }

    /**
     * Repeated native batches post several attachments[] inputs; an input left empty arrives as null or as a no-file
     * upload. Only those empty controls are dropped from a plain list; any other shape reaches the intake unchanged.
     * No file at all is a valid empty list: ground files are optional.
     */
    private function attachments(mixed $files): mixed
    {
        if ($files === null) {
            return [];
        }
        if (! is_array($files) || ! array_is_list($files)) {
            return $files;
        }

        return array_values(array_filter($files, fn (mixed $file): bool => $file !== null
            && ! ($file instanceof UploadedFile && $file->getError() === UPLOAD_ERR_NO_FILE)));
    }

    /** Service errors keyed for the form: file positions become "File N:" messages; anything unmapped is a form error. */
    private function errors(array $errors): array
    {
        $mapped = [];
        foreach ($errors as $field => $messages) {
            if (preg_match('/\Aattachments\.([0-9]+)\z/', (string) $field, $match) === 1) {
                foreach ($messages as $message) {
                    $mapped['attachments'][] = __('reservation_ground_ui.file_number', ['number' => (int) $match[1] + 1]).' '.$message;
                }

                continue;
            }
            $target = in_array($field, [...GroundInput::FIELDS, 'attachments', 'idempotency_key'], true) ? $field : 'form';
            $mapped[$target] = [...($mapped[$target] ?? []), ...$messages];
        }

        return $mapped;
    }

    private function form(Request $request, array $page, int $status = 200): Response
    {
        return $this->view('reservations.ground.create', [
            'outcome' => null, 'keyProblem' => false, ...$page,
            'errors' => $this->bag($page['errors'] ?? []), 'failed' => $status !== 200,
            'catalogLanguageUrl' => route('staff.reservation-ground.create', array_filter(['lang' => $this->otherLocale($request), 'supplier_id' => $page['chosen']?->id])),
        ], $status);
    }

    /** Session rejection goes to sign-in; a valid session without ground authority gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }

        return $this->view('reservations.ground.index', $shell + [
            'denied' => true, 'catalogLanguageUrl' => route($shell['asOwner'] ? 'owner.home' : 'staff.home', ['lang' => $this->otherLocale($request)]),
        ], 403);
    }

    private function screen(Request $request, bool $asOwner, callable $action): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request, $this->locale($request), $asOwner);

            return $action($shell);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
    }

    /**
     * Same shell data as the ticket screens, read under the current-session check; the Owner's routes render the Owner
     * shell after the Owner session check. Both shells search ground orders from these pages only.
     */
    private function shell(Request $request, string $locale, bool $asOwner): array
    {
        app()->setLocale($locale);
        $search = fn (string $routes): array => ['action' => route($routes.'index'), 'label' => 'reservation_ground_ui.search_label', 'submit' => 'reservation_ground_ui.apply', 'max' => GroundRequests::SEARCH_MAX];
        if ($asOwner) {
            $this->owners->touch($request->session());

            // The Owner workspace's own ground transport area, separate from flight tickets.
            return OwnerController::presentation($locale, $this->owners->current($request->session()), 'transport') + [
                'role' => 'owner', 'asOwner' => true, 'groundRoutes' => 'owner.reservation-ground.', 'shellLayout' => 'owner.layout',
                'shellSearch' => $search('owner.reservation-ground.'),
            ];
        }
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'asOwner' => false, 'groundRoutes' => 'staff.reservation-ground.',
            'shellSearch' => $search('staff.reservation-ground.')];
    }

    private function view(string $view, array $data, int $status = 200): Response
    {
        return response()->view($view, $data, $status, self::HEADERS);
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, self::HEADERS);
    }

    private function bag(array $errors): ViewErrorBag
    {
        return (new ViewErrorBag)->put('default', new MessageBag($errors));
    }

    private function id(mixed $value): ?int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1
            && (strlen($value) < strlen((string) PHP_INT_MAX) || strcmp($value, (string) PHP_INT_MAX) <= 0) ? (int) $value : null;
    }

    private function page(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/', $value) === 1 ? (int) $value : 1;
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

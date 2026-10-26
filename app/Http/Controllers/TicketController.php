<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFares;
use App\Reservations\TicketInput;
use App\Reservations\TicketRequests;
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
 * Air ticket screens for the active reservations employee and head (S-04-U2). TicketRequests, TicketSuppliers and
 * TicketCreation authorize every read and the save; this controller only parses non-personal query values, separates
 * the protocol keys from the ticket input and renders. The supplier is chosen in place through options() with
 * JavaScript, or through the GET search on the same page without it. The form itself only POSTs.
 */
final class TicketController extends Controller
{
    public const PUBLIC_ID = 'TKT-[0-9]{4}-[0-9]{6,19}';

    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly TicketRequests $tickets,
        private readonly TicketSuppliers $suppliers,
        private readonly TicketCreation $creation,
    ) {}

    /** Own tickets (employee) or department tickets (head), newest first; the search term stays in this no-store page. */
    public function index(Request $request): Response|RedirectResponse
    {
        // The search error below is translated before the shell would set the locale.
        app()->setLocale($this->locale($request));
        $errors = [];
        $q = $request->query('q');
        if ($q !== null && (! is_string($q) || ! mb_check_encoding($q, 'UTF-8') || mb_strlen($q, 'UTF-8') > TicketRequests::SEARCH_MAX
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $q) !== 0)) {
            $errors['q'] = [__('reservation_ticket_ui.search_invalid', ['max' => TicketRequests::SEARCH_MAX])];
            $q = null;
        }
        $q = is_string($q) && trim($q) !== '' ? trim($q) : null;
        $operation = $request->query('operation');
        $operation = is_string($operation) && in_array($operation, TicketInput::OPERATION_TYPES, true) ? $operation : null;
        $page = $this->page($request->query('page'));

        return $this->screen($request, function (array $shell) use ($request, $q, $operation, $page, $errors): Response {
            $items = $this->tickets->list($request->session(), ['q' => $q, 'operation' => $operation, 'page' => $page]);
            $context = array_filter(['q' => $q, 'operation' => $operation], fn (?string $value): bool => $value !== null);
            $items->withPath(route('staff.reservation-tickets.index'))->appends(['lang' => $shell['locale']] + $context);

            return $this->view('reservations.tickets.index', $shell + [
                'items' => $items, 'q' => $q, 'operation' => $operation, 'errors' => $this->bag($errors),
                'catalogLanguageUrl' => route('staff.reservation-tickets.index', ['lang' => $this->otherLocale($request)] + $context + ($page > 1 ? ['page' => $page] : [])),
            ]);
        });
    }

    /** The one-page form. The GET query carries only the non-personal supplier search (q, supplier_id, page, lang). */
    public function create(Request $request): Response|RedirectResponse
    {
        $supplierId = $this->id($request->query('supplier_id'));
        $q = $request->query('q');
        $picker = is_string($q);
        $page = $this->page($request->query('page'));

        return $this->screen($request, function (array $shell) use ($request, $supplierId, $q, $picker, $page): Response {
            $chosen = $this->suppliers->active($request->session(), $supplierId);
            $options = null;
            $searchError = null;
            if ($picker) {
                try {
                    $term = mb_strlen(trim($q), 'UTF-8') === 1 ? null : $q;
                    $searchError = $term === null && trim($q) !== '' ? __('reservation_ticket_ui.search_short') : null;
                    $options = $this->suppliers->options($request->session(), $term, $page);
                } catch (ValidationException $error) {
                    if (isset($error->errors()['login'])) {
                        throw $error;
                    }
                    $searchError = $error->errors()['q'][0] ?? __('reservation_ticket.invalid');
                    $options = $this->suppliers->options($request->session(), null, 1);
                }
                $options->withPath(route('staff.reservation-tickets.create'))->appends(array_filter(['lang' => $shell['locale'], 'q' => is_string($q) ? $q : null,
                    'supplier_id' => $chosen?->id], fn (mixed $value): bool => $value !== null));
            }

            // A fresh key on every page load: each deliberate visit is a new intended ticket. A failed save keeps its key.
            return $this->form($request, $shell + [
                'chosen' => $chosen, 'options' => $options, 'searchError' => $searchError, 'q' => $picker ? $q : '',
                // A new form starts with one adult and no children or infants; a failed POST re-renders what was submitted.
                'old' => ['adult_count' => '1', 'child_count' => '0', 'infant_count' => '0'],
                'key' => bin2hex(random_bytes(16)), 'notice' => $supplierId !== null && $chosen === null ? __('reservation_ticket_ui.supplier_dropped') : null,
            ]);
        });
    }

    /**
     * JSON supplier lookup for the in-place picker: active suppliers, 25 per page. A blank search lists the first page;
     * a one-character search is answered as "keep typing", not as an empty result. Every outcome is an explicit status.
     */
    public function options(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale);
            $q = $request->query('q');
            $page = $request->query('page', '1');
            $errors = [];
            if ($q !== null && ! is_string($q)) {
                $errors['q'] = [__('reservation_ticket_ui.search_invalid', ['max' => TicketSuppliers::SEARCH_MAX])];
            }
            if (! is_string($page) || preg_match('/\A[1-9][0-9]{0,4}\z/', $page) !== 1) {
                $errors['page'] = [__('reservation_ticket.invalid')];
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
            return $this->json(['message' => __($shell === [] ? 'reservation_ticket_ui.session_expired' : 'reservation_ticket.forbidden')], $shell === [] ? 401 : 403);
        } catch (ValidationException $error) {
            if ($shell === [] || isset($error->errors()['login'])) {
                return $this->json(['message' => __('reservation_ticket_ui.session_expired')], 401);
            }

            return $this->json(['message' => __('reservation_ticket_ui.lookup_invalid'), 'errors' => $error->errors()], 422);
        } catch (Throwable $error) {
            Log::warning('reservation_supplier_lookup_unavailable', ['exception' => $error::class]);

            return $this->json(['message' => __('reservation_ticket_ui.lookup_failed')], 503);
        }
        $items = array_map(fn (object $row): array => ['id' => (int) $row->id, 'name_ar' => $row->name_ar, 'name_en' => $row->name_en], $result->items());

        return $this->json(['items' => $items, 'page' => $result->currentPage(), 'last_page' => $result->lastPage(), 'total' => $result->total()]);
    }

    /**
     * Shell and the chosen supplier are read BEFORE saving, so a failed save is re-rendered from memory without querying a
     * database that may be failing. Nothing here stores ticket input in the session or logs it.
     */
    public function store(Request $request): Response|RedirectResponse
    {
        $submission = $this->submission($request);
        try {
            $shell = $this->shell($request, $this->locale($request));
            $chosen = $this->suppliers->active($request->session(), $this->id($submission['old']['supplier_id'] ?? null));
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            // Nothing was attempted; without the shell the draft cannot be redrawn, so the page only says so.
            Log::warning('reservation_ticket_create_unavailable', ['exception' => $error::class]);

            return response(__('reservation_ticket_ui.unavailable_plain'), 503, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $page = $shell + ['chosen' => $chosen, 'key' => $submission['key'], 'old' => $submission['old'], 'options' => null, 'searchError' => null, 'q' => '', 'notice' => null];

        try {
            if ($submission['extra'] !== []) {
                throw ValidationException::withMessages(array_fill_keys($submission['extra'], [__('reservation_ticket.unknown_field')]));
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
            Log::warning('reservation_ticket_create_uncertain', ['exception' => $error::class]);

            return $this->form($request, $page + ['outcome' => 'uncertain'], 503);
        }

        // The flashed status carries only the ticket number.
        $request->session()->flash('status', __($result['replayed'] ? 'reservation_ticket_ui.replayed' : 'reservation_ticket_ui.created', ['id' => $result['public_id']]));

        return redirect()->to(route('staff.reservation-tickets.show', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    public function show(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $publicId): Response {
            $ticket = $this->tickets->detail($request->session(), $publicId);
            abort_if($ticket === null, 404);
            $ticket->flight_local = (new DateTimeImmutable($ticket->flight_at_utc, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone(TicketInput::TIMEZONE))->format('Y-m-d H:i');
            // The exact stored totals through the accepted calculator: sale - cost, or refund from supplier - refund to customer.
            $refund = in_array($ticket->operation_type, TicketInput::REFUND_OPERATIONS, true);
            $result = TicketFares::calculate([
                'fare_mode' => 'total_only', 'adult_count' => (int) $ticket->adult_count, 'child_count' => (int) $ticket->child_count, 'infant_count' => (int) $ticket->infant_count,
                'total_sale_amount' => $refund ? $ticket->refund_from_supplier : $ticket->total_sale_amount,
                'total_cost_amount' => $refund ? $ticket->refund_to_customer : $ticket->total_cost_amount,
            ]);
            $ticket->result_amount = $result['profit_amount'];
            $ticket->is_loss = $result['is_loss'];

            return $this->view('reservations.tickets.show', $shell + [
                'ticket' => $ticket,
                'catalogLanguageUrl' => route('staff.reservation-tickets.show', ['publicId' => $ticket->public_id, 'lang' => $this->otherLocale($request)]),
            ]);
        });
    }

    /**
     * Only the protocol keys (_token, idempotency_key, lang) are removed; every other body field reaches TicketInput,
     * which refuses unknown or server-owned fields. Uploaded files other than attachments[] are refused here.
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
            'old' => array_filter($body, fn (mixed $value, mixed $field): bool => is_string($value) && in_array($field, TicketInput::FIELDS, true), ARRAY_FILTER_USE_BOTH),
            'attachments' => $this->attachments($request->file('attachments')),
            'extra' => [...array_map('strval', array_keys($files)), ...($unexpectedBody ? ['attachments'] : [])],
        ];
    }

    /**
     * Repeated native batches post several attachments[] inputs; an input left empty arrives as null or as a no-file
     * upload. Only those empty controls are dropped from a plain list; any other shape reaches the intake unchanged
     * so it is refused there (nested, keyed or forged values are never flattened).
     */
    private function attachments(mixed $files): mixed
    {
        if (! is_array($files) || ! array_is_list($files)) {
            return $files;
        }

        return array_values(array_filter($files, fn (mixed $file): bool => $file !== null
            && ! ($file instanceof UploadedFile && $file->getError() === UPLOAD_ERR_NO_FILE)));
    }

    /** Service errors keyed for the form: file positions become "File N:" messages on the attachments control. */
    private function errors(array $errors): array
    {
        $mapped = [];
        foreach ($errors as $field => $messages) {
            if (preg_match('/\Aattachments\.([0-9]+)\z/', (string) $field, $match) === 1) {
                foreach ($messages as $message) {
                    $mapped['attachments'][] = __('reservation_ticket_ui.file_number', ['number' => (int) $match[1] + 1]).' '.$message;
                }

                continue;
            }
            $target = in_array($field, [...TicketInput::FIELDS, 'attachments', 'fares', 'idempotency_key'], true) ? $field : 'form';
            $mapped[$target] = [...($mapped[$target] ?? []), ...$messages];
        }

        return $mapped;
    }

    private function form(Request $request, array $page, int $status = 200): Response
    {
        $errors = $this->bag($page['errors'] ?? []);
        // x-reservation-ticket-finance reads the shared bag, so its fields show the same server errors.
        view()->share('errors', $errors);

        return $this->view('reservations.tickets.create', [
            'old' => [], 'outcome' => null, 'keyProblem' => false, ...$page,
            'errors' => $errors, 'failed' => $status !== 200,
            'catalogLanguageUrl' => route('staff.reservation-tickets.create', array_filter(['lang' => $this->otherLocale($request), 'supplier_id' => $page['chosen']?->id])),
        ], $status);
    }

    /** Session rejection goes to sign-in; a valid session without ticket authority gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }

        return $this->view('reservations.tickets.index', $shell + [
            'denied' => true, 'catalogLanguageUrl' => route('staff.home', ['lang' => $this->otherLocale($request)]),
        ], 403);
    }

    private function screen(Request $request, callable $action): Response|RedirectResponse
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

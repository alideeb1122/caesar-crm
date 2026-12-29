<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Reservations\TicketCorrection;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFares;
use App\Reservations\TicketFileReadiness;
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
 *
 * The owner* actions (S-06-O1) are the Owner's exceptional entry to the same list, detail, history and correction screens:
 * only these Owner routes select the Owner session and the Owner shell; nothing from the request does. The Owner has no
 * create or supplier action.
 */
final class TicketController extends Controller
{
    public const PUBLIC_ID = 'TKT-[0-9]{4}-[0-9]{6,19}';

    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly TicketRequests $tickets,
        private readonly TicketSuppliers $suppliers,
        private readonly TicketCreation $creation,
        private readonly TicketCorrection $correction,
        private readonly TicketFileReadiness $readiness,
    ) {}

    /** Own tickets (employee) or department tickets (head), newest first; the search term stays in this no-store page. */
    public function index(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, false);
    }

    /** Every department's tickets for the Owner, newest first, with the same search. */
    public function ownerIndex(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, true);
    }

    /** The RESERVATIONS head's "ticket corrections" list; TicketRequests::correctionList refuses every other role. */
    public function corrections(Request $request): Response|RedirectResponse
    {
        return $this->listing($request, false, true);
    }

    public function options(Request $request): JsonResponse
    {
        return $this->lookup($request, false);
    }

    /** Active suppliers for the Owner's correction form only. */
    public function ownerOptions(Request $request): JsonResponse
    {
        return $this->lookup($request, true);
    }

    public function show(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->detail($request, $publicId, false);
    }

    public function ownerShow(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->detail($request, $publicId, true);
    }

    public function edit(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->editing($request, $publicId, false);
    }

    public function ownerEdit(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->editing($request, $publicId, true);
    }

    public function correct(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->correcting($request, $publicId, false);
    }

    /** The Owner's exceptional correction: same command, reason, version and file rules; the actor is the Owner. */
    public function ownerCorrect(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->correcting($request, $publicId, true);
    }

    private function listing(Request $request, bool $asOwner, bool $corrections = false): Response|RedirectResponse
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

        return $this->screen($request, $asOwner, function (array $shell) use ($request, $q, $operation, $page, $errors, $asOwner, $corrections): Response {
            $filters = ['q' => $q, 'operation' => $operation, 'page' => $page];
            $items = $corrections ? $this->tickets->correctionList($request->session(), $filters) : $this->tickets->list($request->session(), $filters, $asOwner);
            $listRoute = $shell['ticketRoutes'].($corrections ? 'corrections' : 'index');
            $context = array_filter(['q' => $q, 'operation' => $operation], fn (?string $value): bool => $value !== null);
            $items->withPath(route($listRoute))->appends(['lang' => $shell['locale']] + $context);

            return $this->view('reservations.tickets.index', $shell + [
                'items' => $items, 'q' => $q, 'operation' => $operation, 'errors' => $this->bag($errors), 'corrections' => $corrections, 'listRoute' => $listRoute,
                'catalogLanguageUrl' => route($listRoute, ['lang' => $this->otherLocale($request)] + $context + ($page > 1 ? ['page' => $page] : [])),
            ]);
        });
    }

    /** The one-page form. The GET query carries only the non-personal supplier search (q, supplier_id, page, lang). */
    public function create(Request $request): Response|RedirectResponse
    {
        $supplierId = $this->id($request->query('supplier_id'));

        return $this->screen($request, false, function (array $shell) use ($request, $supplierId): Response {
            $chosen = $this->suppliers->active($request->session(), $supplierId);
            [$options, $searchError, $q] = $this->picker($request, $shell, $chosen?->id, []);

            // A fresh key on every page load: each deliberate visit is a new intended ticket. A failed save keeps its key.
            return $this->form($request, $shell + [
                'chosen' => $chosen, 'options' => $options, 'searchError' => $searchError, 'q' => $q,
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
    private function lookup(Request $request, bool $asOwner): JsonResponse
    {
        $locale = $this->locale($request);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale, $asOwner);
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
            $this->suppliers->active($request->session(), null, $asOwner);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            if (is_string($q) && mb_strlen(trim($q), 'UTF-8') === 1) {
                return $this->json(['items' => [], 'page' => 1, 'last_page' => 1, 'total' => 0, 'short' => true]);
            }
            $result = $this->suppliers->options($request->session(), $q, (int) $page, $asOwner);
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

    private function detail(Request $request, string $publicId, bool $asOwner): Response|RedirectResponse
    {
        return $this->screen($request, $asOwner, function (array $shell) use ($request, $publicId, $asOwner): Response {
            $ticket = $this->tickets->detail($request->session(), $publicId, $asOwner);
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
            // Only the department head and the Owner see the correction link and history; an employee sees the current version alone.
            $history = null;
            if (in_array($shell['role'], ['department_head', 'owner'], true)) {
                $history = $this->tickets->history($request->session(), $ticket->public_id, $this->page($request->query('history_page')), $asOwner);
                $history?->withPath(route($shell['ticketRoutes'].'show', ['publicId' => $ticket->public_id]))->appends(['lang' => $shell['locale']]);
                $history?->setCollection($history->getCollection()->map(fn (object $revision): object => $this->revision($revision)));
            }

            return $this->view('reservations.tickets.show', $shell + [
                'ticket' => $ticket, 'history' => $history,
                // S-07-S1-T: the head's own staff screen alone offers the Staging release; never the Owner or an employee.
                'catalogLanguageUrl' => route($shell['ticketRoutes'].'show', ['publicId' => $ticket->public_id, 'lang' => $this->otherLocale($request)]),
            ]);
        });
    }

    /**
     * The same one-page form, prefilled from the saved ticket for the department head's correction. A fresh key per visit;
     * the version shown is the one the correction expects. The supplier search works as on the create page.
     */
    private function editing(Request $request, string $publicId, bool $asOwner): Response|RedirectResponse
    {
        $supplierId = $this->id($request->query('supplier_id'));

        return $this->screen($request, $asOwner, function (array $shell) use ($request, $publicId, $supplierId, $asOwner): Response {
            $ticket = $this->tickets->correctable($request->session(), $publicId, $asOwner);
            abort_if($ticket === null, 404);
            $picked = $supplierId !== null && $supplierId !== (int) $ticket->supplier_id ? $this->suppliers->active($request->session(), $supplierId, $asOwner) : null;
            [$options, $searchError, $q] = $this->picker($request, $shell, $picked?->id ?? (int) $ticket->supplier_id, ['publicId' => $ticket->public_id]);

            return $this->form($request, $shell + [
                'ticket' => $ticket, 'chosen' => $picked ?? $this->savedSupplier($ticket), 'options' => $options, 'searchError' => $searchError, 'q' => $q,
                'old' => $this->stored($ticket), 'reason' => '', 'removed' => [], 'expectedVersion' => (string) $ticket->version,
                'key' => bin2hex(random_bytes(16)), 'notice' => $supplierId !== null && $picked === null && $supplierId !== (int) $ticket->supplier_id ? __('reservation_ticket_ui.supplier_dropped') : null,
            ]);
        });
    }

    /**
     * Head correction POST. The protocol fields (expected_version, reason, remove_attachments[]) are separated from the
     * ticket input; anything unknown is still refused by TicketInput. A failed save re-renders the attempted version,
     * reason, removal choices and key, never the latest version; files must be chosen again.
     */
    private function correcting(Request $request, string $publicId, bool $asOwner): Response|RedirectResponse
    {
        $submission = $this->submission($request, ['expected_version', 'reason', 'remove_attachments']);
        $protocol = $submission['protocol'];
        try {
            $shell = $this->shell($request, $this->locale($request), $asOwner);
            $ticket = $this->tickets->correctable($request->session(), $publicId, $asOwner);
            $posted = $this->id($submission['old']['supplier_id'] ?? null);
            $chosen = $ticket === null || $posted === null || $posted === (int) $ticket->supplier_id ? null : $this->suppliers->active($request->session(), $posted, $asOwner);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            Log::warning('reservation_ticket_correct_unavailable', ['exception' => $error::class]);

            return response(__('reservation_ticket_ui.unavailable_plain'), 503, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        abort_if($ticket === null, 404);
        $chosen ??= $posted === (int) $ticket->supplier_id || $posted === null ? $this->savedSupplier($ticket) : null;
        $version = is_string($protocol['expected_version'] ?? null) ? $protocol['expected_version'] : '';
        $remove = $protocol['remove_attachments'] ?? [];
        $page = $shell + ['ticket' => $ticket, 'chosen' => $chosen, 'key' => $submission['key'], 'old' => $submission['old'], 'options' => null, 'searchError' => null,
            'q' => '', 'notice' => null, 'expectedVersion' => $version, 'reason' => is_string($protocol['reason'] ?? null) ? $protocol['reason'] : '',
            'removed' => is_array($remove) ? array_filter($remove, 'is_string') : []];

        try {
            if ($submission['extra'] !== []) {
                throw ValidationException::withMessages(array_fill_keys($submission['extra'], [__('reservation_ticket.unknown_field')]));
            }
            if (preg_match('/\A[1-9][0-9]{0,9}\z/', $version) !== 1) {
                throw ValidationException::withMessages(['expected_version' => [__('reservation_ticket.invalid')]]);
            }
            $result = $this->correction->correct($request->session(), $publicId, (int) $version, $submission['key'], $submission['input'], $protocol['reason'] ?? null,
                ['remove' => $remove, 'attachments' => $submission['attachments'] ?? []], $asOwner);
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->form($request, $page + ['errors' => $this->errors($error->errors()), 'keyProblem' => isset($error->errors()['idempotency_key'])], 422);
        } catch (Throwable $error) {
            // The correction may have committed: never report success, keep the key, log the exception class only.
            Log::warning('reservation_ticket_correct_uncertain', ['exception' => $error::class]);

            return $this->form($request, $page + ['outcome' => 'uncertain'], 503);
        }

        $request->session()->flash('status', __($result['replayed'] ? 'reservation_ticket_ui.correction_replayed' : 'reservation_ticket_ui.corrected',
            ['id' => $result['public_id'], 'version' => $result['version']]));

        return redirect()->to(route($shell['ticketRoutes'].'show', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    /**
     * The no-JavaScript supplier search shared by the create and correction pages: the options page, its error and the term
     * (empty when not searching). A blank search lists the first page; a one-character search asks to keep typing.
     */
    private function picker(Request $request, array $shell, ?int $chosenId, array $route): array
    {
        $q = $request->query('q');
        if (! is_string($q)) {
            return [null, null, ''];
        }
        $searchError = null;
        try {
            $term = mb_strlen(trim($q), 'UTF-8') === 1 ? null : $q;
            $searchError = $term === null && trim($q) !== '' ? __('reservation_ticket_ui.search_short') : null;
            $options = $this->suppliers->options($request->session(), $term, $this->page($request->query('page')), $shell['asOwner']);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                throw $error;
            }
            $searchError = $error->errors()['q'][0] ?? __('reservation_ticket.invalid');
            $options = $this->suppliers->options($request->session(), null, 1, $shell['asOwner']);
        }
        $options->withPath(route($shell['ticketRoutes'].($route === [] ? 'create' : 'edit'), $route))
            ->appends(array_filter(['lang' => $shell['locale'], 'q' => $q, 'supplier_id' => $chosenId], fn (mixed $value): bool => $value !== null));

        return [$options, $searchError, $q];
    }

    /** The saved supplier as the chosen option, by its saved name: it stays selectable even if deactivated since. */
    private function savedSupplier(object $ticket): object
    {
        return (object) ['id' => (int) $ticket->supplier_id, 'name_ar' => $ticket->supplier_name_snapshot, 'name_en' => null];
    }

    /** The saved ticket as form strings: the flight time in the form's own Damascus time, amounts as stored. */
    private function stored(object $ticket): array
    {
        $refund = in_array($ticket->operation_type, TicketInput::REFUND_OPERATIONS, true);
        $old = [
            'operation_type' => $ticket->operation_type, 'payment_status' => $ticket->payment_status, 'cash_location' => $ticket->cash_location,
            'cash_method' => $ticket->cash_method, 'cash_channel' => $ticket->cash_channel,
            'customer_type' => $ticket->customer_type, 'customer_name' => $ticket->customer_name, 'agent_rep_name' => $ticket->agent_rep_name,
            'passenger_name' => $ticket->passenger_name, 'pnr' => $ticket->pnr, 'booking_reference' => $ticket->booking_reference,
            'supplier_id' => (string) $ticket->supplier_id, 'currency' => $ticket->currency,
            'flight_datetime' => (new DateTimeImmutable($ticket->flight_at_utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(TicketInput::TIMEZONE))->format('Y-m-d\TH:i'),
            'notes' => $ticket->notes, 'fare_mode' => $ticket->fare_mode,
            'adult_count' => (string) $ticket->adult_count, 'child_count' => (string) $ticket->child_count, 'infant_count' => (string) $ticket->infant_count,
        ];
        if ($refund) {
            $old += ['refund_to_customer' => $ticket->refund_to_customer, 'refund_from_supplier' => $ticket->refund_from_supplier];
        } else {
            $old += ['total_sale_amount' => $ticket->total_sale_amount, 'total_cost_amount' => $ticket->total_cost_amount];
            foreach ($ticket->fare_mode === 'per_category' ? $ticket->lines : [] as $line) {
                $old[$line->passenger_category.'_unit_sale_amount'] = $line->unit_sale_amount;
                $old[$line->passenger_category.'_unit_cost_amount'] = $line->unit_cost_amount;
            }
        }

        return array_filter($old, 'is_string');
    }

    /**
     * One stored revision as readable rows: field label, before and after through the frozen finance labels and codes;
     * never internal keys, IDs, hashes or JSON.
     */
    private function revision(object $revision): object
    {
        $before = json_decode($revision->before_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode($revision->after_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $codes = ['operation_type' => 'operations', 'customer_type' => 'customer_types', 'payment_status' => 'payment_statuses', 'cash_location' => 'cash_locations', 'fare_mode' => 'fare_modes'];
        $labels = ['supplier_name_snapshot' => 'supplier', 'flight_at_utc' => 'flight_at', 'currency' => 'currency_code', 'total_sale_amount' => 'sale_amount',
            'total_cost_amount' => 'cost_amount', 'files' => 'attachments'];
        $show = function (string $field, mixed $value, array $snapshot) use ($codes): string {
            $money = fn (mixed $amount): string => $amount.' '.($snapshot['currency'] ?? '');

            return match (true) {
                $value === null || $value === '' || $value === [] => '—',
                $field === 'files' => implode(', ', array_column($value, 'name')),
                $field === 'flight_at_utc' => (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(TicketInput::TIMEZONE))->format('Y-m-d H:i'),
                $field === 'fare_lines' => implode("\n", array_map(fn (array $line): string => __('finance_mail.ticket.categories.'.$line['passenger_category']).': '
                    .$line['passenger_count_snapshot'].' × '.$money($line['unit_sale_amount']).' / '.$money($line['unit_cost_amount']), $value)),
                in_array($field, ['total_sale_amount', 'total_cost_amount', 'refund_to_customer', 'refund_from_supplier'], true) => $money($value),
                $field === 'cash_method' => __('visa_request_ui.cash_methods.'.$snapshot['cash_location'].'.'.$value),
                $field === 'cash_channel' => __('visa_request_ui.cash_channels.'.$value),
                isset($codes[$field]) => __('finance_mail.ticket.'.$codes[$field].'.'.$value),
                default => (string) $value,
            };
        };
        $rows = [];
        foreach (json_decode($revision->changed_fields, true, 512, JSON_THROW_ON_ERROR) as $field) {
            // The supplier's name row already shows a changed supplier.
            if ($field === 'supplier_id') {
                continue;
            }
            $label = $labels[$field] ?? $field;
            $rows[] = [__('finance_mail.ticket.fields.'.$label), $show($field, $before[$field] ?? null, $before), $show($field, $after[$field] ?? null, $after)];
        }
        $revision->rows = $rows;
        unset($revision->before_snapshot, $revision->after_snapshot, $revision->changed_fields);

        return $revision;
    }

    /**
     * Only the protocol keys (_token, idempotency_key, lang) are removed; every other body field reaches TicketInput,
     * which refuses unknown or server-owned fields. Uploaded files other than attachments[] are refused here.
     */
    private function submission(Request $request, array $protocolFields = []): array
    {
        $body = $request->request->all();
        // A correction's own protocol fields are never ticket input.
        $protocol = array_intersect_key($body, array_flip($protocolFields));
        $body = array_diff_key($body, $protocol);
        // Multipart test clients leave an empty body placeholder after separating uploaded files.
        $unexpectedBody = array_key_exists('attachments', $body) && $body['attachments'] !== [];
        unset($body['attachments']);
        $key = is_string($body['idempotency_key'] ?? null) ? $body['idempotency_key'] : '';
        unset($body['_token'], $body['idempotency_key'], $body['lang']);
        $files = $request->files->all();
        unset($files['attachments']);

        return [
            'input' => $body, 'key' => $key, 'protocol' => $protocol,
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
            $target = in_array($field, [...TicketInput::FIELDS, 'attachments', 'fares', 'idempotency_key', 'reason', 'remove_attachments', 'expected_version', 'correction'], true) ? $field : 'form';
            $mapped[$target] = [...($mapped[$target] ?? []), ...$messages];
        }

        return $mapped;
    }

    private function form(Request $request, array $page, int $status = 200): Response
    {
        $errors = $this->bag($page['errors'] ?? []);
        // x-reservation-ticket-finance reads the shared bag, so its fields show the same server errors.
        view()->share('errors', $errors);

        $ticket = $page['ticket'] ?? null;

        return $this->view('reservations.tickets.create', [
            'old' => [], 'outcome' => null, 'keyProblem' => false, 'ticket' => null, ...$page,
            'legacyCashLocation' => $ticket?->payment_status === 'cash_payment' && $ticket->cash_method === null ? $ticket->cash_location : null,
            'errors' => $errors, 'failed' => $status !== 200,
            'catalogLanguageUrl' => $ticket === null
                ? route('staff.reservation-tickets.create', array_filter(['lang' => $this->otherLocale($request), 'supplier_id' => $page['chosen']?->id]))
                : route($page['ticketRoutes'].'edit', ['publicId' => $ticket->public_id, 'lang' => $this->otherLocale($request)]),
        ], $status);
    }

    /** Session rejection goes to sign-in; a valid session without ticket authority gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }

        return $this->view('reservations.tickets.index', $shell + [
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
     * Same shell data as the other staff pages, read under the current-session check. The Owner's routes render the Owner
     * shell instead, after the same touch-then-current Owner session check as the Owner's own pages.
     */
    private function shell(Request $request, string $locale, bool $asOwner = false): array
    {
        app()->setLocale($locale);
        if ($asOwner) {
            $this->owners->touch($request->session());

            return OwnerController::presentation($locale, $this->owners->current($request->session()), 'reservations') + [
                'role' => 'owner', 'asOwner' => true, 'ticketRoutes' => 'owner.reservation-tickets.', 'shellLayout' => 'owner.layout',
            ];
        }
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'asOwner' => false, 'ticketRoutes' => 'staff.reservation-tickets.'];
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

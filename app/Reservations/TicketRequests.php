<?php

namespace App\Reservations;

use Illuminate\Contracts\Session\Session;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Air ticket reads for the current creator (D-091): an employee sees only their own tickets of the current department,
 * the reservations head every ticket of that department. Each read re-checks the session, role and department.
 * Rows are addressed by public ID only; storage keys, hashes and internal JSON are never returned to a screen (attachment()
 * hands one file's storage fields to the download service alone).
 */
final class TicketRequests
{
    public const PER_PAGE = 25;

    public const SEARCH_MAX = 100;

    private const LIST_COLUMNS = ['t.id', 't.public_id', 't.operation_type', 't.customer_type', 't.customer_name', 't.agent_rep_name', 't.passenger_name',
        't.pnr', 't.booking_reference', 't.currency', 't.flight_at_utc', 't.supplier_name_snapshot', 't.created_at', 't.creator_user_id'];

    public function __construct(private readonly TicketCreatorAccess $access, private readonly TicketFileReadiness $readiness) {}

    /**
     * $asOwner is set only by the Owner's own routes: the Owner reads every department's tickets through the Owner session.
     *
     * @param  array{q: ?string, operation: ?string, page: int}  $filters
     */
    public function list(Session $session, array $filters, bool $asOwner = false): LengthAwarePaginator
    {
        return $this->reader($session, $asOwner, fn (object $user): LengthAwarePaginator => $this->filtered($this->scoped($user, $asOwner), $filters));
    }

    /**
     * The head's explicit "ticket corrections" entry: the same department list and search, behind the same asHead
     * boundary as correctable(), so employees and every other department's head are refused here, not by a hidden link.
     *
     * @param  array{q: ?string, operation: ?string, page: int}  $filters
     */
    public function correctionList(Session $session, array $filters): LengthAwarePaginator
    {
        return $this->corrector($session, false, fn (object $user): LengthAwarePaginator => $this->filtered($this->scoped($user, false), $filters));
    }

    private function filtered($query, array $filters): LengthAwarePaginator
    {
        if ($filters['operation'] !== null) {
            $query->where('t.operation_type', $filters['operation']);
        }
        if ($filters['q'] !== null) {
            $like = '%'.addcslashes($filters['q'], '\\%_').'%';
            $query->where(fn ($where) => $where->where('t.public_id', 'like', $like)->orWhere('t.pnr', 'like', $like)->orWhere('t.booking_reference', 'like', $like)
                ->orWhere('t.customer_name', 'like', $like)->orWhere('t.agent_rep_name', 'like', $like)->orWhere('t.passenger_name', 'like', $like));
        }

        return $query->leftJoin('users as u', 'u.id', '=', 't.creator_user_id')
            ->orderByDesc('t.created_at')->orderByDesc('t.id')
            ->paginate(self::PER_PAGE, [...self::LIST_COLUMNS, 'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en'], 'page', $filters['page']);
    }

    /** The ticket with its fare lines and file labels, or null when it is not in the reader's scope. */
    public function detail(Session $session, string $publicId, bool $asOwner = false): ?object
    {
        return $this->reader($session, $asOwner, function (object $user) use ($publicId, $asOwner): ?object {
            $ticket = $this->scoped($user, $asOwner)->where('t.public_id', $publicId)->leftJoin('users as u', 'u.id', '=', 't.creator_user_id')
                ->first(['t.*', 'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en']);
            if ($ticket === null) {
                return null;
            }
            $database = DB::connection('mariadb');
            $ticket->lines = $database->table('ticket_fare_lines')->where('air_ticket_id', $ticket->id)->orderBy('id')
                ->get(['passenger_category', 'passenger_count_snapshot', 'unit_sale_amount', 'unit_cost_amount', 'line_sale_amount', 'line_cost_amount'])->all();
            // Each active file's own ID (for this ticket's links only) and its D-262 Staging state; the download itself still
            // proves the bytes. unscanned_test_mode lets the screen say that unscanned test files go to finance automatically.
            $ticket->unscanned_test_mode = $this->readiness->exceptionActive();
            $ticket->attachments = $database->table('reservation_attachments as a')->where('a.air_ticket_id', $ticket->id)
                ->whereNull('a.removed_at')->orderBy('a.id')
                ->get(['a.id', 'a.air_ticket_id', 'a.original_name', 'a.mime_type', 'a.size_bytes', 'a.scan_status', 'a.removed_at', 'a.purged_at'])
                ->map(function (object $file): object {
                    $file->downloadable = $this->readiness->usable($file);
                    $file->unscanned_test = $this->readiness->unscannedTest($file);
                    // RES-B2-30: bytes removed by the monthly cleanup; the file stays listed as unavailable.
                    $file->purged = $file->purged_at !== null;
                    unset($file->air_ticket_id, $file->removed_at, $file->purged_at);

                    return $file;
                })->all();
            // Delivery state only, never recipient addresses: the head/Owner follows the shared finance tracking page.
            // The latest notice: a correction's notice follows the creation notice, which stays unchanged.
            $ticket->finance = $database->table('finance_notifications')->where('air_ticket_id', $ticket->id)
                ->orderByDesc('record_version')->orderByDesc('id')->first(['id', 'status', 'next_attempt_at']);
            unset($ticket->creation_command_id);

            return $ticket;
        });
    }

    /**
     * One usable file of a ticket in the reader's detail scope (own ticket, the head's department, or the Owner's routes), with
     * its private storage fields for TicketAttachmentDownloads only; null when the ticket or file is out of scope or unusable.
     */
    public function attachment(Session $session, string $publicId, int $id, bool $asOwner = false): ?object
    {
        return $this->reader($session, $asOwner, function (object $user) use ($publicId, $id, $asOwner): ?object {
            $ticketId = $this->scoped($user, $asOwner)->where('t.public_id', $publicId)->value('t.id');
            $file = $ticketId === null ? null : ($this->readiness->files((int) $ticketId, [$id])[$id] ?? null);

            return $file !== null && $this->readiness->usable($file) ? $file : null;
        });
    }

    /**
     * The head's correction view of a ticket of the current department: row, fare lines and active file labels/metadata,
     * or null outside that department. Employees and other roles are refused by asHead. The Owner's
     * exceptional correction reads the ticket in its original department, whatever the Owner's own department.
     */
    public function correctable(Session $session, string $publicId, bool $asOwner = false): ?object
    {
        return $this->corrector($session, $asOwner, function (object $user) use ($publicId, $asOwner): ?object {
            $database = DB::connection('mariadb');
            $ticket = $this->headScope($database->table('air_tickets'), $user, $asOwner)->where('public_id', $publicId)->first();
            if ($ticket === null) {
                return null;
            }
            $ticket->lines = $database->table('ticket_fare_lines')->where('air_ticket_id', $ticket->id)->orderBy('id')
                ->get(['passenger_category', 'unit_sale_amount', 'unit_cost_amount'])->all();
            $ticket->attachments = $database->table('reservation_attachments')->where('air_ticket_id', $ticket->id)->whereNull('removed_at')->orderBy('id')
                ->get(['id', 'original_name', 'size_bytes', 'scan_status'])->all();
            unset($ticket->creation_command_id);

            return $ticket;
        });
    }

    /**
     * The head's correction history of a ticket of the current department, newest first, 25 per page: versions, actor,
     * UTC time, reason and the stored before/after snapshots. Never finance recipients. The explicit Owner context reads
     * company-wide; the head gets null outside the current department.
     */
    public function history(Session $session, string $publicId, int $page, bool $asOwner = false): ?LengthAwarePaginator
    {
        return $this->corrector($session, $asOwner, function (object $user) use ($publicId, $page, $asOwner): ?LengthAwarePaginator {
            $database = DB::connection('mariadb');
            $ticketId = $this->headScope($database->table('air_tickets'), $user, $asOwner)->where('public_id', $publicId)->value('id');

            return $ticketId === null ? null : $database->table('reservation_revisions as r')->leftJoin('users as u', 'u.id', '=', 'r.actor_user_id')
                ->where('r.air_ticket_id', $ticketId)->orderByDesc('r.to_version')
                ->paginate(self::PER_PAGE, ['r.from_version', 'r.to_version', 'r.before_snapshot', 'r.after_snapshot', 'r.changed_fields', 'r.reason', 'r.created_at',
                    'u.display_name_ar as actor_name_ar', 'u.display_name_en as actor_name_en'], 'history_page', $page);
        });
    }

    /** The role key the current creator holds; read with the same fresh authorization. */
    public function role(Session $session): string
    {
        return $this->access->asCreator($session, fn (object $user): string => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'));
    }

    private function reader(Session $session, bool $asOwner, callable $action): mixed
    {
        return $asOwner ? $this->access->asOwner($session, $action) : $this->access->asCreator($session, $action);
    }

    private function corrector(Session $session, bool $asOwner, callable $action): mixed
    {
        return $asOwner ? $this->access->asOwner($session, $action) : $this->access->asHead($session, $action);
    }

    /** The head stays in the current department; the Owner is not limited to a department. */
    private function headScope($query, object $user, bool $asOwner)
    {
        return $asOwner ? $query : $query->where('department_id', $user->current_department_id);
    }

    private function scoped(object $user, bool $asOwner)
    {
        if ($asOwner) {
            return DB::connection('mariadb')->table('air_tickets as t');
        }
        $query = DB::connection('mariadb')->table('air_tickets as t')->where('t.department_id', $user->current_department_id);
        $role = DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key');

        return $role === 'department_head' ? $query : $query->where('t.creator_user_id', $user->id);
    }
}

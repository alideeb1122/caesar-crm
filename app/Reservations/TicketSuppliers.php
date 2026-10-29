<?php

namespace App\Reservations;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Air ticket suppliers for the current reservations creator. Both creator roles search active suppliers to choose one;
 * only the reservations head adds, disables, reactivates or deletes an unused supplier (S-08-B). Nothing is seeded, a
 * supplier that any saved row or snapshot names is never deleted, and a ticket never takes a free-text supplier.
 * The unique normalized name (NFKC, lower case, single spaces) prevents duplicates that differ only in case or spacing.
 */
final class TicketSuppliers
{
    public const PER_PAGE = 25;

    public const NAME_MAX = 190;

    public const SEARCH_MAX = 100;

    public const EVENT = 'reservation_supplier.created';

    public const STATUS_EVENT = 'reservation_supplier.status_changed';

    public const DELETE_EVENT = 'reservation_supplier.deleted';

    public const STATUSES = ['active', 'inactive'];

    /** Rows whose supplier_id names a supplier; their RESTRICT foreign keys also refuse the delete. */
    private const USED_BY = ['air_tickets', 'ground_transport_orders'];

    /** Frozen ticket correction snapshots: a supplier replaced by a correction is still named in before_snapshot. */
    private const SNAPSHOTS = ['reservation_revisions' => ['before_snapshot', 'after_snapshot']];

    /** Same boundary as ticket text: joiners stay valid, other format controls and invisible fillers are refused. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    public function __construct(private readonly TicketCreatorAccess $access) {}

    /** Active suppliers matching an optional Arabic/English search, 25 per page in stable name order. */
    public function options(Session $session, ?string $q, int $page = 1, bool $asOwner = false): LengthAwarePaginator
    {
        $q = $this->search($q);

        return $this->reader($session, $asOwner, fn (): LengthAwarePaginator => $this->matching(
            DB::connection('mariadb')->table('reservation_suppliers')->where('status', 'active'), $q,
        )->orderBy('normalized_name')->orderBy('id')->paginate(self::PER_PAGE, ['id', 'name_ar', 'name_en'], 'page', $page));
    }

    /**
     * The supplier page list: the head sees active and disabled suppliers with an optional status filter to manage them;
     * an employee still reads active suppliers only. Same search and order as options().
     */
    public function managed(Session $session, ?string $q, ?string $status, int $page = 1): LengthAwarePaginator
    {
        $q = $this->search($q);

        return $this->access->asCreator($session, function (object $user) use ($q, $status, $page): LengthAwarePaginator {
            $status = ! $this->isHead($user) ? 'active' : (in_array($status, self::STATUSES, true) ? $status : null);
            $query = $this->matching(DB::connection('mariadb')->table('reservation_suppliers'), $q);
            if ($status !== null) {
                $query->where('status', $status);
            }

            return $query->orderBy('normalized_name')->orderBy('id')->paginate(self::PER_PAGE, ['id', 'name_ar', 'name_en', 'status'], 'page', $page);
        });
    }

    /**
     * The head disables or reactivates a supplier. Returns false for a no-op, which writes neither the row nor an audit
     * event. The row lock waits for a ticket or ground order that share-locked the supplier while choosing it.
     */
    public function setStatus(Session $session, int $id, mixed $status): bool
    {
        return $this->access->asHead($session, function (object $user) use ($id, $status): bool {
            if (! is_string($status) || ! in_array($status, self::STATUSES, true)) {
                throw ValidationException::withMessages(['status' => [__('supplier_feedback.status_invalid')]]);
            }
            $database = DB::connection('mariadb');
            $row = $this->locked($id);
            if ($row->status === $status) {
                return false;
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $database->table('reservation_suppliers')->where('id', $id)->update(['status' => $status, 'updated_at' => $now]);
            $this->audit($user, self::STATUS_EVENT, $id, ['status' => $row->status], ['status' => $status], $now);

            return true;
        });
    }

    /**
     * The head's explicitly confirmed delete of an unused supplier. A supplier named by any ticket or ground order, or by a
     * frozen correction snapshot, is refused with the disable alternative; history is never cascaded or rewritten. The row
     * lock plus locking reads see uses committed after this transaction began, and the RESTRICT keys refuse the rest.
     */
    public function delete(Session $session, int $id, mixed $confirmed): void
    {
        $this->access->asHead($session, function (object $user) use ($id, $confirmed): void {
            if ($confirmed !== '1') {
                throw ValidationException::withMessages(['confirm' => [__('supplier_feedback.delete_confirm_required')]]);
            }
            $database = DB::connection('mariadb');
            $row = $this->locked($id);
            if ($this->used($id)) {
                throw ValidationException::withMessages(['supplier' => [__('supplier_feedback.delete_used')]]);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            try {
                $database->table('reservation_suppliers')->where('id', $id)->delete();
            } catch (QueryException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1451) {
                    throw ValidationException::withMessages(['supplier' => [__('supplier_feedback.delete_used')]]);
                }
                throw $error;
            }
            // The earlier created/status events stay; this one closes the trail with the last status only.
            $this->audit($user, self::DELETE_EVENT, $id, ['status' => $row->status], null, $now);
        });
    }

    /** One active supplier by ID for showing the current choice; null when missing or inactive. */
    public function active(Session $session, ?int $id, bool $asOwner = false): ?object
    {
        return $this->reader($session, $asOwner, fn (): ?object => $id === null ? null
            : DB::connection('mariadb')->table('reservation_suppliers')->where('id', $id)->where('status', 'active')->first(['id', 'name_ar', 'name_en']));
    }

    /** True when the current creator is the reservations head and may add and manage suppliers. */
    public function canManage(Session $session): bool
    {
        return $this->access->asCreator($session, fn (object $user): bool => $this->isHead($user));
    }

    /** @return int the new active supplier ID */
    public function add(Session $session, array $input): int
    {
        return $this->access->asCreator($session, function (object $user) use ($input): int {
            if (! $this->isHead($user)) {
                throw new AuthorizationException(__('reservation_ticket_ui.suppliers_forbidden'));
            }
            $errors = [];
            foreach (array_keys($input) as $field) {
                if (! in_array($field, ['name_ar', 'name_en'], true)) {
                    $errors[(string) $field][] = __('reservation_ticket.unknown_field');
                }
            }
            $nameAr = $this->name($input['name_ar'] ?? null, true, 'name_ar', $errors);
            $nameEn = $this->name($input['name_en'] ?? null, false, 'name_en', $errors);
            // NFKC can expand a valid 190-character name (U+FDFA alone becomes 18 characters), so the key is bounded too.
            $normalized = $nameAr === null ? null : $this->normalized($nameAr);
            if ($nameAr !== null && ($normalized === null || $normalized === '' || mb_strlen($normalized, 'UTF-8') > self::NAME_MAX)) {
                $errors['name_ar'][] = __('reservation_ticket_ui.supplier_name_normalized');
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $database = DB::connection('mariadb');
            if ($database->table('reservation_suppliers')->where('normalized_name', $normalized)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['name_ar' => [__('reservation_ticket_ui.supplier_duplicate')]]);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            try {
                $id = (int) $database->table('reservation_suppliers')->insertGetId([
                    'name_ar' => $nameAr, 'name_en' => $nameEn, 'normalized_name' => $normalized, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (QueryException $error) {
                if ($error->getCode() === '23000' && (int) ($error->errorInfo[1] ?? 0) === 1062) {
                    throw ValidationException::withMessages(['name_ar' => [__('reservation_ticket_ui.supplier_duplicate')]]);
                }
                throw $error;
            }
            $this->audit($user, self::EVENT, $id, null, ['status' => 'active'], $now);

            return $id;
        });
    }

    /** NFKC, lower case and single spaces; null when normalization fails, never the unnormalized text. */
    public function normalized(string $name): ?string
    {
        $value = Normalizer::normalize($name, Normalizer::FORM_KC);
        if (! is_string($value)) {
            return null;
        }

        return mb_strtolower(trim(preg_replace('/[ \p{Zs}]+/u', ' ', $value), ' '), 'UTF-8');
    }

    /** A bounded, safe search term or null for no search; a malformed term is refused rather than ignored. */
    private function search(?string $q): ?string
    {
        if ($q === null) {
            return null;
        }
        if (! mb_check_encoding($q, 'UTF-8') || preg_match(self::UNSAFE, $q) !== 0 || mb_strlen($q, 'UTF-8') > self::SEARCH_MAX) {
            throw ValidationException::withMessages(['q' => [__('reservation_ticket_ui.search_invalid', ['max' => self::SEARCH_MAX])]]);
        }
        $clean = trim(preg_replace('/[ \p{Zs}]+/u', ' ', $q), ' ');

        return $clean === '' ? null : $clean;
    }

    private function name(mixed $value, bool $required, string $field, array &$errors): ?string
    {
        if ($value !== null && (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match(self::UNSAFE, $value) !== 0)) {
            $errors[$field][] = __('reservation_ticket.invalid');

            return null;
        }
        $clean = trim(preg_replace('/[ \p{Zs}]+/u', ' ', (string) $value), ' ');
        if ($clean === '') {
            if ($required) {
                $errors[$field][] = __('reservation_ticket.required');
            }

            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > self::NAME_MAX) {
            $errors[$field][] = __('reservation_ticket.too_long', ['max' => self::NAME_MAX]);

            return null;
        }

        return $clean;
    }

    /** The Owner's correction form only searches active suppliers (S-06-O1); adding one stays the head's. */
    private function reader(Session $session, bool $asOwner, callable $action): mixed
    {
        return $asOwner ? $this->access->asOwner($session, $action) : $this->access->asCreator($session, $action);
    }

    private function isHead(object $user): bool
    {
        return DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key') === 'department_head';
    }

    private function matching(Builder $query, ?string $q): Builder
    {
        if ($q !== null) {
            $like = '%'.addcslashes($q, '\\%_').'%';
            $normalized = $this->normalized($q);
            $query->where(function ($where) use ($like, $normalized): void {
                $where->where('name_ar', 'like', $like)->orWhere('name_en', 'like', $like);
                // No normalized key, no key match: an unnormalized term is never compared with normalized keys.
                if ($normalized !== null && $normalized !== '') {
                    $where->orWhere('normalized_name', 'like', '%'.addcslashes($normalized, '\\%_').'%');
                }
            });
        }

        return $query;
    }

    private function locked(int $id): object
    {
        return DB::connection('mariadb')->table('reservation_suppliers')->where('id', $id)->lockForUpdate()->first(['id', 'status'])
            ?? throw ValidationException::withMessages(['supplier' => [__('supplier_feedback.not_found')]]);
    }

    /** Locking (current) reads, so a use committed after this transaction's snapshot is still seen. */
    private function used(int $id): bool
    {
        $database = DB::connection('mariadb');
        foreach (self::USED_BY as $table) {
            if ($database->table($table)->where('supplier_id', $id)->sharedLock()->exists()) {
                return true;
            }
        }
        foreach (self::SNAPSHOTS as $table => $columns) {
            $query = $database->table($table)->sharedLock();
            foreach ($columns as $column) {
                // Any depth, so a nested snapshot shape is matched too; the IDs are stored as JSON integers.
                $query->orWhereRaw("JSON_CONTAINS(JSON_EXTRACT({$column}, '$**.supplier_id'), ?)", [(string) $id]);
            }
            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Bounded identifiers only: the supplier names are not copied into the audit trail. */
    private function audit(object $user, string $event, int $id, ?array $before, ?array $after, string $now): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'reservation_supplier', 'subject_id' => $id,
            'department_id' => $user->current_department_id,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}

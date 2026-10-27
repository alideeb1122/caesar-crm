<?php

namespace App\Reservations;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Air ticket suppliers for the current reservations creator. Both creator roles search active suppliers to choose one;
 * only the reservations head adds a supplier. Nothing is seeded or deleted, and a ticket never takes a free-text supplier.
 * The unique normalized name (NFKC, lower case, single spaces) prevents duplicates that differ only in case or spacing.
 */
final class TicketSuppliers
{
    public const PER_PAGE = 25;

    public const NAME_MAX = 190;

    public const SEARCH_MAX = 100;

    public const EVENT = 'reservation_supplier.created';

    /** Same boundary as ticket text: joiners stay valid, other format controls and invisible fillers are refused. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    public function __construct(private readonly TicketCreatorAccess $access) {}

    /** Active suppliers matching an optional Arabic/English search, 25 per page in stable name order. */
    public function options(Session $session, ?string $q, int $page = 1, bool $asOwner = false): LengthAwarePaginator
    {
        $q = $this->search($q);

        return $this->reader($session, $asOwner, function () use ($q, $page): LengthAwarePaginator {
            $query = DB::connection('mariadb')->table('reservation_suppliers')->where('status', 'active');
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

            return $query->orderBy('normalized_name')->orderBy('id')->paginate(self::PER_PAGE, ['id', 'name_ar', 'name_en'], 'page', $page);
        });
    }

    /** One active supplier by ID for showing the current choice; null when missing or inactive. */
    public function active(Session $session, ?int $id, bool $asOwner = false): ?object
    {
        return $this->reader($session, $asOwner, fn (): ?object => $id === null ? null
            : DB::connection('mariadb')->table('reservation_suppliers')->where('id', $id)->where('status', 'active')->first(['id', 'name_ar', 'name_en']));
    }

    /** True when the current creator is the reservations head and may add suppliers. */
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
            // Bounded identifiers only: the supplier names are not copied into the audit trail.
            $database->table('audit_events')->insert([
                'event_type' => self::EVENT, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'reservation_supplier', 'subject_id' => $id,
                'department_id' => $user->current_department_id, 'after_json' => json_encode(['status' => 'active'], JSON_THROW_ON_ERROR),
                'result' => 'success', 'occurred_at' => $now,
            ]);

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
}

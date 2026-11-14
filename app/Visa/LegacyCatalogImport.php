<?php

namespace App\Visa;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * S16 one-way import of the old visa catalogs into the D-149 catalog. Names go through CatalogNames exactly like
 * CatalogManagement; a source row whose key already exists (per country for types/services) is matched and never
 * changed, so a rerun creates nothing. Source IDs only link children to their source country and are never target IDs.
 * Any problem refuses the whole import; apply re-plans under row locks and writes nothing unless that plan is clean.
 * A committed batch marker makes any later apply a no-op (same dump) or a refusal (other dump), so entries renamed after
 * the import are never recreated. The marker is the only audit record: CatalogManagement per-row history stays empty.
 */
final class LegacyCatalogImport
{
    /** Owner decision for S16: the old ground-transport service is not carried into the visa catalog. */
    public const EXCLUDED_SERVICES = [7 => 'نقل بري'];

    /** kind => [source table, target table]; countries first so children can be resolved. */
    private const KINDS = [
        'country' => ['countries', 'visa_countries'], 'type' => ['visa_types', 'visa_types'],
        'service' => ['services', 'visa_services'], 'supplier' => ['suppliers', 'visa_suppliers'],
    ];

    /** audit_events type of the one-time batch marker; its after_json.source_sha256 names the applied dump. */
    public const MARKER = 'visa_catalog.legacy_import';

    private const LOCK = 'caesar_crm.visa_catalog_legacy_import';

    private const CHILDREN = ['type', 'service'];

    private const MAX_LENGTH = 120;

    public function __construct(private readonly CatalogNames $names) {}

    /**
     * $source is LegacyCatalogDump::parse() output; $existing is kind => rows of id, country_id (children), normalized_name, status.
     * Returns problems, create (kind => source id => target values), matched (kind => source id => target id), excluded
     * service ids and counts of dropped source values. Dropped values themselves are never returned.
     */
    public function plan(array $source, array $existing = []): array
    {
        $plan = ['problems' => [], 'create' => [], 'matched' => [], 'excluded' => [], 'dropped' => []];
        // Source country id => status of the country its children will join; null when the country itself is refused.
        $countries = [];
        $countryStatus = array_column(array_map(fn (array $row): array => ['id' => (int) $row['id'], 'status' => $row['status']], $existing['country'] ?? []), 'status', 'id');
        foreach (self::KINDS as $kind => [$sourceTable]) {
            $plan['create'][$kind] = [];
            $plan['matched'][$kind] = [];
            $targets = [];
            foreach ($existing[$kind] ?? [] as $row) {
                $targets[(in_array($kind, self::CHILDREN, true) ? $row['country_id'].'|' : '').$row['normalized_name']] = (int) $row['id'];
            }
            $seen = [];
            foreach ($source[$sourceTable] as $id => $row) {
                if ($kind === 'service' && array_key_exists($id, self::EXCLUDED_SERVICES)) {
                    if (is_string($row['name_ar']) && $this->names->isSafe($row['name_ar'])
                        && $this->names->key($row['name_ar']) === $this->names->key(self::EXCLUDED_SERVICES[$id])) {
                        $plan['excluded'][] = $id;
                    } else {
                        $plan['problems'][] = "service #{$id}: not the expected excluded ground-transport service";
                    }

                    continue;
                }
                try {
                    $values = $this->values($row);
                } catch (InvalidArgumentException $error) {
                    $plan['problems'][] = "{$kind} #{$id}: {$error->getMessage()}";
                    if ($kind === 'country') {
                        $countries[$id] = null;
                    }

                    continue;
                }
                $key = $values['normalized_name'];
                $targetKey = $key;
                if (in_array($kind, self::CHILDREN, true)) {
                    $countryId = $row['country_id'];
                    if (! is_int($countryId) || ! array_key_exists($countryId, $countries)) {
                        $plan['problems'][] = "{$kind} #{$id}: unknown source country";

                        continue;
                    }
                    if ($countries[$countryId] === null) {
                        $plan['problems'][] = "{$kind} #{$id}: its country #{$countryId} cannot be imported";

                        continue;
                    }
                    $key = $countryId.'|'.$key;
                    $targetCountry = $plan['matched']['country'][$countryId] ?? null;
                    $targetKey = $targetCountry === null ? null : $targetCountry.'|'.$targetKey;
                }
                if (isset($seen[$key])) {
                    $plan['problems'][] = "{$kind} #{$id}: same normalized name as {$kind} #{$seen[$key]}";

                    continue;
                }
                $seen[$key] = $id;
                if ($targetKey !== null && isset($targets[$targetKey])) {
                    $plan['matched'][$kind][$id] = $targets[$targetKey];
                    if ($kind === 'country') {
                        $countries[$id] = $countryStatus[$targets[$targetKey]];
                    }

                    continue;
                }
                if ($kind === 'country') {
                    $countries[$id] = $values['status'];
                } elseif (in_array($kind, self::CHILDREN, true)) {
                    // CatalogManagement never accepts an active child under an inactive country.
                    if ($values['status'] === 'active' && $countries[$countryId] !== 'active') {
                        $plan['problems'][] = "{$kind} #{$id}: active entry under inactive country #{$countryId}";

                        continue;
                    }
                    $values['source_country_id'] = $countryId;
                }
                if ($kind === 'service') {
                    $values['requires_transport_route'] = 0;
                }
                $plan['create'][$kind][$id] = $values;
            }
        }
        $imported = array_diff_key($source['services'], array_flip($plan['excluded']));
        $plan['dropped'] = [
            'service.category' => $this->filled($imported, 'category'),
            'supplier.email' => $this->filled($source['suppliers'], 'email'),
            'supplier.phone' => $this->filled($source['suppliers'], 'phone'),
        ];

        return $plan;
    }

    /** Plain reads for a dry run; apply() takes the locking read itself. */
    public function existing(bool $lock = false): array
    {
        $database = DB::connection('mariadb');
        $existing = [];
        foreach (self::KINDS as $kind => [, $table]) {
            $query = $database->table($table)->orderBy('id');
            if ($lock) {
                $query->lockForUpdate();
            }
            $columns = ['id', ...(in_array($kind, self::CHILDREN, true) ? ['country_id'] : []), 'normalized_name', 'status'];
            $existing[$kind] = $query->get($columns)->map(fn (object $row): array => (array) $row)->all();
        }

        return $existing;
    }

    /** The one-time batch marker, if any; it is the only legacy-import record, there is no per-row history. */
    public function marker(): ?array
    {
        $event = DB::connection('mariadb')->table('audit_events')->where('event_type', self::MARKER)
            ->orderBy('id')->first(['id', 'after_json', 'occurred_at']);
        if ($event === null) {
            return null;
        }
        $after = json_decode((string) $event->after_json, true, 512, JSON_THROW_ON_ERROR);

        return ['id' => (int) $event->id, 'sha256' => (string) ($after['source_sha256'] ?? ''), 'occurred_at' => $event->occurred_at];
    }

    /**
     * Runs at most once per target database. A session named lock serializes importers and is taken before the transaction,
     * so the transaction snapshot already sees a marker committed by an earlier importer; a busy lock is refused, never waited.
     * Inside one transaction: marker check, catalog tables locked parent first (as CatalogManagement does), re-plan, insert only
     * new rows and the marker. Any problem or error writes nothing. Existing rows are never updated.
     *
     * @return array{status: 'applied'|'already_applied'|'other_dump'|'problems'|'busy', plan: ?array, marker: ?array}
     */
    public function apply(array $source, string $sha256): array
    {
        $database = DB::connection('mariadb');
        if ((int) $database->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK])->acquired !== 1) {
            return ['status' => 'busy', 'plan' => null, 'marker' => null];
        }
        try {
            return $database->transaction(fn (): array => $this->applyLocked($source, $sha256));
        } finally {
            $database->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::LOCK]);
        }
    }

    private function applyLocked(array $source, string $sha256): array
    {
        $database = DB::connection('mariadb');
        $marker = $this->marker();
        if ($marker !== null) {
            return ['status' => hash_equals($marker['sha256'], $sha256) ? 'already_applied' : 'other_dump', 'plan' => null, 'marker' => $marker];
        }
        $plan = $this->plan($source, $this->existing(true));
        if ($plan['problems'] !== []) {
            return ['status' => 'problems', 'plan' => $plan, 'marker' => null];
        }
        $countries = $plan['matched']['country'];
        foreach (self::KINDS as $kind => [, $table]) {
            foreach ($plan['create'][$kind] as $id => $values) {
                if (isset($values['source_country_id'])) {
                    $values['country_id'] = $countries[$values['source_country_id']];
                    unset($values['source_country_id']);
                }
                $created = $database->table($table)->insertGetId([
                    ...$values, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
                ]);
                if ($kind === 'country') {
                    $countries[$id] = $created;
                }
            }
        }
        // A system batch event: no actor, subject or department, and counts only (no names, contacts or row IDs).
        $database->table('audit_events')->insert([
            'event_type' => self::MARKER, 'actor_user_id' => null, 'actor_role_id' => null, 'actor_department_id' => null,
            'subject_type' => null, 'subject_id' => null, 'department_id' => null,
            'reason' => 'S16 one-time legacy visa catalog import; per-row catalog history is not recorded.',
            'after_json' => json_encode([
                'source_sha256' => $sha256, 'created' => array_map('count', $plan['create']), 'matched' => array_map('count', $plan['matched']),
                'excluded_service_ids' => $plan['excluded'], 'not_carried' => $plan['dropped'],
            ], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);

        return ['status' => 'applied', 'plan' => $plan, 'marker' => null];
    }

    private function values(array $row): array
    {
        $nameAr = $this->clean($row['name_ar'], 'name_ar') ?? throw new InvalidArgumentException('blank name_ar');
        $key = $this->names->key($nameAr);
        if ($key === '') {
            throw new InvalidArgumentException('name_ar has no letters');
        }
        if (mb_strlen($key) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('normalized name_ar is longer than '.self::MAX_LENGTH);
        }
        $status = match ($row['is_active']) {
            1 => 'active',
            0 => 'inactive',
            default => throw new InvalidArgumentException('is_active is not 0 or 1'),
        };
        if (! is_int($row['sort_order']) || $row['sort_order'] < 0 || $row['sort_order'] > 65535) {
            throw new InvalidArgumentException('sort_order is outside 0..65535');
        }

        return [
            'name_ar' => $nameAr, 'name_en' => $this->clean($row['name_en'], 'name_en'), 'normalized_name' => $key,
            'status' => $status, 'display_order' => $row['sort_order'],
        ];
    }

    /** Same cleaning as CatalogManagement::cleanName(); a blank optional English name becomes NULL. */
    private function clean(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! $this->names->isSafe($value)) {
            throw new InvalidArgumentException("{$field} has unsafe characters");
        }
        $value = $this->names->display($value);
        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw new InvalidArgumentException("{$field} is longer than ".self::MAX_LENGTH);
        }

        return $value === '' ? null : $value;
    }

    private function filled(array $rows, string $column): int
    {
        return count(array_filter($rows, fn (array $row): bool => is_string($row[$column]) && trim($row[$column]) !== ''));
    }
}

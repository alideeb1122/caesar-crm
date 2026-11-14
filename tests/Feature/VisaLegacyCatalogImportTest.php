<?php

namespace Tests\Feature;

use App\Visa\CatalogNames;
use App\Visa\LegacyCatalogDump;
use App\Visa\LegacyCatalogImport;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\TestCase;
use Tests\Unit\VisaLegacyCatalogImportTest as Fixture;

/**
 * S16 apply over real MariaDB: existing rows and IDs stay untouched, the batch marker commits with the rows or not at all,
 * and any later apply (same dump, other dump, after a rename) writes nothing.
 */
#[RequiresPhpExtension('intl')]
class VisaLegacyCatalogImportTest extends TestCase
{
    private ConnectionInterface $database;

    private const TABLES = ['visa_countries', 'visa_types', 'visa_services', 'visa_suppliers'];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Visa catalog import requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        $this->database->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function apply(array $tables = [], ?string $sha256 = null): array
    {
        $sql = Fixture::dump($tables);

        return app(LegacyCatalogImport::class)->apply((new LegacyCatalogDump)->parse($sql), $sha256 ?? hash('sha256', $sql));
    }

    private function snapshot(): array
    {
        $rows = fn (string $table, ?string $event = null): array => $this->database->table($table)
            ->when($event !== null, fn ($query) => $query->where('event_type', $event))->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        return [...array_map($rows, self::TABLES), $rows('audit_events', LegacyCatalogImport::MARKER)];
    }

    private function insert(string $table, array $values): int
    {
        return $this->database->table($table)->insertGetId([...$values, 'normalized_name' => (new CatalogNames)->key($values['name_ar']),
            'name_en' => $values['name_en'] ?? null, 'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000']);
    }

    public function test_apply_adds_only_new_rows_with_one_system_marker_and_a_rerun_writes_nothing(): void
    {
        $country = $this->insert('visa_countries', ['name_ar' => 'مِصْر', 'name_en' => 'Egypt', 'status' => 'active', 'display_order' => 3]);
        $type = $this->insert('visa_types', ['country_id' => $country, 'name_ar' => 'موافقة سريعة', 'status' => 'inactive', 'display_order' => 9]);
        $supplier = $this->insert('visa_suppliers', ['name_ar' => 'Adnan', 'status' => 'active', 'display_order' => 1]);
        $before = $this->snapshot();
        $visaEvents = $this->database->table('audit_events')->where('subject_type', 'like', 'visa\_%')->count();

        $result = $this->apply();

        $this->assertSame('applied', $result['status']);
        $plan = $result['plan'];
        $after = $this->snapshot();
        foreach (array_slice($before, 0, 4) as $index => $rows) {
            // Every pre-existing row keeps its id and every column; new rows only follow.
            $this->assertSame($rows, array_slice($after[$index], 0, count($rows)));
        }
        $this->assertSame([2, 2, 2, 2, 1], array_map('count', $after));
        $jordan = (int) $this->database->table('visa_countries')->where('normalized_name', 'الأردن')->value('id');
        $this->assertSame($jordan, (int) $this->database->table('visa_types')->where('normalized_name', 'سياحية')->value('country_id'));
        $this->assertSame([$jordan, $country], $this->database->table('visa_services')->orderBy('id')->pluck('country_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([0, 0], $this->database->table('visa_services')->pluck('requires_transport_route')->map(fn ($flag): int => (int) $flag)->all());
        $this->assertFalse($this->database->table('visa_services')->where('normalized_name', (new CatalogNames)->key('نقل بري'))->exists());
        $this->assertSame([$country, $type, $supplier], [$plan['matched']['country'][1], $plan['matched']['type'][1], $plan['matched']['supplier'][1]]);

        // One honest system event: no actor, subject or department, counts only. Per-row catalog history stays empty.
        $marker = (object) $after[4][0];
        $this->assertSame([null, null, null, null, null, null, 'success'], [$marker->actor_user_id, $marker->actor_role_id, $marker->actor_department_id,
            $marker->subject_type, $marker->subject_id, $marker->department_id, $marker->result]);
        $this->assertSame([
            'source_sha256' => hash('sha256', Fixture::dump()),
            'created' => ['country' => 1, 'type' => 1, 'service' => 2, 'supplier' => 1],
            'matched' => ['country' => 1, 'type' => 1, 'service' => 0, 'supplier' => 1],
            'excluded_service_ids' => [7],
            'not_carried' => ['service.category' => 2, 'supplier.email' => 1, 'supplier.phone' => 1],
        ], json_decode($marker->after_json, true));
        $this->assertStringNotContainsString('example.test', $marker->after_json);
        $this->assertSame($visaEvents, $this->database->table('audit_events')->where('subject_type', 'like', 'visa\_%')->count());

        $rerun = $this->apply();

        $this->assertSame(['already_applied', null, (int) $marker->id], [$rerun['status'], $rerun['plan'], $rerun['marker']['id']]);
        $this->assertSame($after, $this->snapshot());
    }

    public function test_rerun_after_a_rename_does_not_recreate_the_old_entry(): void
    {
        $this->assertSame('applied', $this->apply()['status']);
        $names = new CatalogNames;
        foreach (['visa_countries' => 'مصر', 'visa_types' => 'موافقة سريعة', 'visa_services' => 'تأييد عمل', 'visa_suppliers' => 'ADNAN'] as $table => $name) {
            $this->database->table($table)->where('normalized_name', $names->key($name))
                ->update(['name_ar' => $name.' الجديد', 'normalized_name' => $names->key($name.' الجديد')]);
        }
        $renamed = $this->snapshot();

        $this->assertSame('already_applied', $this->apply()['status']);
        $this->assertSame($renamed, $this->snapshot());
    }

    public function test_a_different_dump_after_an_import_is_refused(): void
    {
        $this->assertSame('applied', $this->apply()['status']);
        $before = $this->snapshot();

        $other = $this->apply(['suppliers' => ["(9, 'NEW SUPPLIER', NULL, NULL, NULL, 1, 1, 'x', 'x')"]]);

        $this->assertSame(['other_dump', hash('sha256', Fixture::dump())], [$other['status'], $other['marker']['sha256']]);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_refused_plan_writes_neither_rows_nor_marker(): void
    {
        $this->insert('visa_countries', ['name_ar' => 'مصر', 'status' => 'inactive', 'display_order' => 1]);
        $before = $this->snapshot();

        // Country 2 and the suppliers are valid on their own; the active type under inactive Egypt refuses everything.
        $result = $this->apply();

        $this->assertSame('problems', $result['status']);
        $this->assertContains('type #1: active entry under inactive country #1', $result['plan']['problems']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_failure_at_the_marker_or_mid_batch_rolls_back_every_row(): void
    {
        $before = $this->snapshot();
        $failOn = null;
        DB::listen(function (QueryExecuted $query) use (&$failOn): void {
            if ($failOn !== null && str_starts_with($query->sql, 'insert into `'.$failOn.'`')) {
                throw new RuntimeException('Injected failure.');
            }
        });
        foreach (['audit_events', 'visa_suppliers'] as $table) {
            $failOn = $table;
            try {
                $this->apply();
                $this->fail("No failure at {$table}.");
            } catch (RuntimeException $error) {
                $this->assertSame('Injected failure.', $error->getMessage());
            }
            $failOn = null;
            $this->assertSame($before, $this->snapshot(), $table);
        }

        $this->assertSame('applied', $this->apply()['status']);
    }

    public function test_a_held_import_lock_is_refused_without_waiting(): void
    {
        config()->set('database.connections.s16_lock', config('database.connections.mariadb'));
        $other = DB::connection('s16_lock');
        $this->assertSame(1, (int) $other->selectOne("SELECT GET_LOCK('caesar_crm.visa_catalog_legacy_import', 0) AS acquired")->acquired);
        $before = $this->snapshot();
        try {
            $this->assertSame('busy', $this->apply()['status']);
            $this->assertSame($before, $this->snapshot());
        } finally {
            $other->selectOne("SELECT RELEASE_LOCK('caesar_crm.visa_catalog_legacy_import')");
            DB::purge('s16_lock');
        }
    }

    public function test_dry_run_reports_the_marker_state_and_stays_read_only(): void
    {
        $path = tempnam(sys_get_temp_dir(), 's16');
        file_put_contents($path, Fixture::dump());
        try {
            $this->artisan('visa:import-legacy-catalog', ['dump' => $path])->expectsOutputToContain('Import marker: none.')->assertSuccessful();
            $this->assertSame([[], [], [], [], []], $this->snapshot());
            $this->assertSame('applied', $this->apply()['status']);
            $this->artisan('visa:import-legacy-catalog', ['dump' => $path])
                ->expectsOutputToContain('This dump is already applied; --apply would write nothing.')->assertSuccessful();
            file_put_contents($path, Fixture::dump(['suppliers' => ["(9, 'NEW SUPPLIER', NULL, NULL, NULL, 1, 1, 'x', 'x')"]]));
            $this->artisan('visa:import-legacy-catalog', ['dump' => $path])
                ->expectsOutputToContain('A different dump was applied; --apply would be refused.')->assertFailed();
        } finally {
            unlink($path);
        }
    }
}

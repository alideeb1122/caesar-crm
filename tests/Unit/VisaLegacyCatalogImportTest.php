<?php

namespace Tests\Unit;

use App\Visa\CatalogNames;
use App\Visa\LegacyCatalogDump;
use App\Visa\LegacyCatalogImport;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\TestCase;

/** S16 dump reader and import plan without a database; the locked apply path is covered by the MariaDB feature test. */
#[RequiresPhpExtension('intl')]
class VisaLegacyCatalogImportTest extends TestCase
{
    public static function dump(array $tables = []): string
    {
        $tables = array_replace([
            'countries' => ["(1, 'مصر', NULL, 1, 10, 'x', 'x')", "(2, 'الأردن', 'Jordan', 1, 20, 'x', 'x')"],
            'visa_types' => ["(1, 1, 'موافقة سريعة', NULL, 1, 10, 'x', 'x')", "(2, 2, 'سياحية', NULL, 0, 5, 'x', 'x')"],
            'services' => [
                "(5, 2, 'تفييز مستند', NULL, 'تأشيرات', 1, 30, 'x', 'x')", "(7, 1, 'نقل بري', NULL, 'نقل', 1, 20, 'x', 'x')",
                "(14, 1, 'تأييد عمل', '', 'General', 1, 0, 'x', 'x')",
            ],
            'suppliers' => ["(1, 'ADNAN', NULL, 'a@example.test', NULL, 1, 10, 'x', 'x')", "(2, 'O\\'Brien', 'it''s', NULL, '+100', 0, 20, 'x', 'x')"],
        ], $tables);
        $sql = "-- dump\nSET NAMES utf8mb4;\nCREATE TABLE `countries` (\n  `id` bigint\n);\n";
        foreach ($tables as $table => $tuples) {
            $columns = implode(', ', array_map(fn (string $column): string => "`{$column}`", LegacyCatalogDump::COLUMNS[$table]));
            $sql .= "INSERT INTO `{$table}` ({$columns}) VALUES\n".implode(",\n", $tuples).";\n\n";
        }

        return $sql;
    }

    private function plan(array $tables = [], array $existing = []): array
    {
        return (new LegacyCatalogImport(new CatalogNames))->plan((new LegacyCatalogDump)->parse(self::dump($tables)), $existing);
    }

    public function test_reader_decodes_strings_null_and_integers_keyed_by_source_id(): void
    {
        $source = (new LegacyCatalogDump)->parse(self::dump());

        $this->assertSame([1, 2], array_keys($source['countries']));
        $this->assertSame([5, 7, 14], array_keys($source['services']));
        $this->assertSame("O'Brien", $source['suppliers'][2]['name_ar']);
        $this->assertSame("it's", $source['suppliers'][2]['name_en']);
        $this->assertNull($source['countries'][1]['name_en']);
        $this->assertSame(20, $source['countries'][2]['sort_order']);
    }

    public function test_reader_refuses_unexpected_shapes(): void
    {
        $columns = implode(', ', array_map(fn (string $column): string => "`{$column}`", LegacyCatalogDump::COLUMNS['countries']));
        $cases = [
            'duplicate id' => self::dump(['countries' => ["(1, 'a', NULL, 1, 1, 'x', 'x')", "(1, 'b', NULL, 1, 2, 'x', 'x')"]]),
            'wrong value count' => self::dump(['countries' => ["(1, 'a', NULL, 1, 'x', 'x')"]]),
            'expression value' => self::dump(['countries' => ["(1, CONCAT('a'), NULL, 1, 1, 'x', 'x')"]]),
            'unterminated string' => str_replace("'مصر'", "'مصر", self::dump()),
            'other columns' => str_replace("({$columns})", '(`id`, `name_ar`)', self::dump()),
            'missing table' => preg_replace('/INSERT INTO `suppliers`.*?;\n/s', '', self::dump()),
            'invalid utf-8' => self::dump()."\xC3",
        ];
        foreach ($cases as $case => $sql) {
            try {
                (new LegacyCatalogDump)->parse($sql);
                $this->fail("Accepted: {$case}");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_new_catalog_maps_children_by_source_country_and_excludes_ground_transport(): void
    {
        $plan = $this->plan();

        $this->assertSame([], $plan['problems']);
        $this->assertSame([7], $plan['excluded']);
        $this->assertSame([1, 2], array_keys($plan['create']['country']));
        $this->assertSame([5, 14], array_keys($plan['create']['service']));
        $this->assertSame(['name_ar' => 'الأردن', 'name_en' => 'Jordan', 'normalized_name' => 'الأردن', 'status' => 'active', 'display_order' => 20], $plan['create']['country'][2]);
        $this->assertSame(1, $plan['create']['type'][1]['source_country_id']);
        $this->assertSame('inactive', $plan['create']['type'][2]['status']);
        $this->assertSame(0, $plan['create']['service'][5]['requires_transport_route']);
        $this->assertNull($plan['create']['service'][14]['name_en']);
        $this->assertArrayNotHasKey('category', $plan['create']['service'][5]);
        $this->assertSame(['name_ar', 'name_en', 'normalized_name', 'status', 'display_order'], array_keys($plan['create']['supplier'][1]));
        $this->assertSame(['service.category' => 2, 'supplier.email' => 1, 'supplier.phone' => 1], $plan['dropped']);
    }

    public function test_existing_rows_are_matched_by_key_and_never_planned_for_writes(): void
    {
        $names = new CatalogNames;
        $existing = [
            'country' => [['id' => 40, 'normalized_name' => $names->key('مِصْر'), 'status' => 'active']],
            'type' => [['id' => 41, 'country_id' => 40, 'normalized_name' => $names->key('موافقة  سريعة'), 'status' => 'inactive']],
            'service' => [['id' => 42, 'country_id' => 99, 'normalized_name' => $names->key('تأييد عمل'), 'status' => 'active']],
            'supplier' => [['id' => 43, 'normalized_name' => 'adnan', 'status' => 'inactive']],
        ];
        $plan = $this->plan([], $existing);

        $this->assertSame([], $plan['problems']);
        $this->assertSame([1 => 40], $plan['matched']['country']);
        $this->assertSame([1 => 41], $plan['matched']['type']);
        $this->assertSame([1 => 43], $plan['matched']['supplier']);
        // The same service name under another target country is a different entry.
        $this->assertSame([], $plan['matched']['service']);
        $this->assertSame([2], array_keys($plan['create']['country']));
        $this->assertSame([2], array_keys($plan['create']['type']));
        $this->assertSame([5, 14], array_keys($plan['create']['service']));
        $this->assertSame([2], array_keys($plan['create']['supplier']));
    }

    public function test_rerun_after_import_plans_nothing(): void
    {
        $first = $this->plan();
        $existing = [];
        $countryIds = [];
        $next = 100;
        foreach ($first['create'] as $kind => $rows) {
            foreach ($rows as $id => $values) {
                $row = ['id' => ++$next, 'normalized_name' => $values['normalized_name'], 'status' => $values['status']];
                if (isset($values['source_country_id'])) {
                    $row['country_id'] = $countryIds[$values['source_country_id']];
                }
                $existing[$kind][] = $row;
                if ($kind === 'country') {
                    $countryIds[$id] = $next;
                }
            }
        }
        $second = $this->plan([], $existing);

        $this->assertSame([], $second['problems']);
        foreach ($second['create'] as $rows) {
            $this->assertSame([], $rows);
        }
        $this->assertSame([2, 2, 2, 2], array_map('count', array_values($second['matched'])));
    }

    public function test_problems_refuse_the_plan(): void
    {
        $long = str_repeat('ب', 121);
        $cases = [
            'country #2: same normalized name as country #1' => ['countries' => ["(1, 'مصر', NULL, 1, 1, 'x', 'x')", "(2, 'مِصْر ', NULL, 1, 2, 'x', 'x')"]],
            'type #2: same normalized name as type #1' => ['visa_types' => ["(1, 1, 'سريعة', NULL, 1, 1, 'x', 'x')", "(2, 1, 'سَريعة', NULL, 1, 2, 'x', 'x')"]],
            'type #1: unknown source country' => ['visa_types' => ["(1, 9, 'سريعة', NULL, 1, 1, 'x', 'x')"]],
            'service #5: unknown source country' => ['services' => ["(5, 9, 'خدمة', NULL, 'c', 1, 1, 'x', 'x')"]],
            'supplier #1: name_ar is longer than 120' => ['suppliers' => ["(1, '{$long}', NULL, NULL, NULL, 1, 1, 'x', 'x')"]],
            'supplier #1: name_ar has unsafe characters' => ['suppliers' => ["(1, 'A\\nB', NULL, NULL, NULL, 1, 1, 'x', 'x')"]],
            'supplier #1: blank name_ar' => ['suppliers' => ["(1, '  ', NULL, NULL, NULL, 1, 1, 'x', 'x')"]],
            'supplier #1: sort_order is outside 0..65535' => ['suppliers' => ["(1, 'A', NULL, NULL, NULL, 1, 70000, 'x', 'x')"]],
            'supplier #1: is_active is not 0 or 1' => ['suppliers' => ["(1, 'A', NULL, NULL, NULL, 2, 1, 'x', 'x')"]],
            'service #7: not the expected excluded ground-transport service' => ['services' => ["(7, 1, 'حجز فندقي', NULL, 'c', 1, 1, 'x', 'x')"]],
            'type #1: its country #1 cannot be imported' => [
                'countries' => ["(1, '{$long}', NULL, 1, 1, 'x', 'x')"], 'visa_types' => ["(1, 1, 'سريعة', NULL, 1, 1, 'x', 'x')"],
                'services' => ["(7, 1, 'نقل بري', NULL, 'c', 1, 1, 'x', 'x')"],
            ],
        ];
        foreach ($cases as $problem => $tables) {
            $this->assertContains($problem, $this->plan($tables)['problems'], $problem);
        }
    }

    public function test_active_child_under_an_existing_inactive_country_is_refused(): void
    {
        $plan = $this->plan([], ['country' => [['id' => 40, 'normalized_name' => 'مصر', 'status' => 'inactive']]]);

        $this->assertSame(['type #1: active entry under inactive country #1', 'service #14: active entry under inactive country #1'], $plan['problems']);
    }

    public function test_source_only_dry_run_reports_counts_without_contact_values(): void
    {
        $path = tempnam(sys_get_temp_dir(), 's16');
        file_put_contents($path, self::dump());
        try {
            $this->artisan('visa:import-legacy-catalog', ['dump' => $path, '--source-only' => true])
                ->expectsOutputToContain('Dump SHA-256: '.hash_file('sha256', $path))
                ->expectsOutputToContain('Import marker: not read.')
                ->expectsOutputToContain('Excluded service ids: 7')
                ->expectsOutputToContain('service.category 2, supplier.email 1, supplier.phone 1')
                ->doesntExpectOutputToContain('a@example.test')
                ->expectsOutputToContain('0 problem(s).')
                ->assertSuccessful();
            $this->artisan('visa:import-legacy-catalog', ['dump' => $path, '--source-only' => true, '--apply' => true])->assertFailed();
        } finally {
            unlink($path);
        }
    }
}

<?php

namespace Tests\Unit;

use App\Finance\FinanceWorkbookSnapshot;
use App\Finance\FinanceWorkspaceAssets;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** FIN-V5-29: the server's own checks of a workbook the browser sends, with synthetic snapshots only. */
class FinanceWorkbookSnapshotTest extends TestCase
{
    public static function book(array $cells = [], array $extraSheets = []): string
    {
        $sheets = ['s1' => ['id' => 's1', 'name' => 'Main', 'cellData' => $cells]] + $extraSheets;

        return json_encode(['id' => 'crm', 'sheetOrder' => array_keys($sheets), 'sheets' => $sheets, 'styles' => [], 'resources' => []], JSON_THROW_ON_ERROR);
    }

    private function refused(callable $check, string $field): void
    {
        try {
            $check();
            $this->fail('The snapshot must be refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    public function test_a_workbook_with_formulas_linked_across_its_own_sheets_is_kept_byte_for_byte(): void
    {
        $json = self::book([0 => [0 => ['v' => 7], 1 => ['f' => '=Input!B1*2']], 1 => [0 => ['f' => '=SUM(A1:A1)&"http://x [a]b!"']]],
            ['s2' => ['id' => 's2', 'name' => 'Input', 'cellData' => [0 => [1 => ['v' => 3]]]]]);
        $checked = FinanceWorkbookSnapshot::check($json);
        $this->assertSame($json, $checked['json']);
        $this->assertSame([2, ['s1', 's2']], [$checked['sheets'], $checked['ids']]);
        $this->assertSame('s2', FinanceWorkbookSnapshot::sheet('s2', $checked['ids']));
        $this->assertNull(FinanceWorkbookSnapshot::sheet('s3', $checked['ids']));
        $this->assertNull(FinanceWorkbookSnapshot::sheet('../x', $checked['ids']));
    }

    public function test_formulas_that_leave_the_workbook_are_refused_like_the_importer_does(): void
    {
        foreach (['=[Other.xlsx]Sheet1!A1', "='C:\\dir\\[Book.xlsx]S'!A1", '=WEBSERVICE("x")', '=ImAgE("a")', '=cmd|\' /c calc\'!A0', '=RTD("a",,"b")',
            '=CALL("k","f")', '=HYPERLINK(file:x)'] as $formula) {
            $this->assertFalse(FinanceWorkbookSnapshot::safe($formula), $formula);
            $this->refused(fn () => FinanceWorkbookSnapshot::check(self::book([0 => [0 => ['f' => $formula]]])), 'snapshot');
        }
        $this->assertTrue(FinanceWorkbookSnapshot::safe("='Sheet | 2'!A1+1"), 'A pipe inside a quoted sheet name is not DDE.');
    }

    public function test_shape_size_and_cell_limits(): void
    {
        config()->set('finance_workspace.max_snapshot_bytes', 200);
        $this->refused(fn () => FinanceWorkbookSnapshot::check(self::book([0 => [0 => ['v' => str_repeat('x', 300)]]])), 'snapshot');
        config()->set('finance_workspace.max_snapshot_bytes', 24 * 1024 * 1024);
        foreach (['', 'not json', '[]', '{"sheetOrder":[],"sheets":{}}', '{"sheetOrder":["a"],"sheets":{"b":{"name":"B"}}}',
            '{"sheetOrder":["a","b"],"sheets":{"a":{"name":"Same"},"b":{"name":"same"}}}', '{"sheetOrder":["a"],"sheets":{"a":{"name":" "}}}'] as $bad) {
            $this->refused(fn () => FinanceWorkbookSnapshot::check($bad), 'snapshot');
        }
        $this->refused(fn () => FinanceWorkbookSnapshot::check(['sheets' => []]), 'snapshot');
        $sheets = [];
        foreach (range(1, 65) as $i) {
            $sheets['s'.$i] = ['id' => 's'.$i, 'name' => 'S'.$i];
        }
        $this->refused(fn () => FinanceWorkbookSnapshot::check(json_encode(['sheetOrder' => array_keys($sheets), 'sheets' => $sheets])), 'snapshot');
    }

    public function test_the_real_limit_follows_the_post_and_memory_settings_of_the_server(): void
    {
        $mb = 1048576;
        $this->assertSame(24 * $mb, FinanceWorkbookSnapshot::capacity(24 * $mb, '64M', '1G'));
        $this->assertSame(24 * $mb, FinanceWorkbookSnapshot::capacity(24 * $mb, '0', '-1'), 'Unlimited settings add no bound.');
        $this->assertSame(24 * $mb, FinanceWorkbookSnapshot::capacity(24 * $mb, false, 'nonsense'));
        $this->assertSame(intdiv(96 * $mb, 18), FinanceWorkbookSnapshot::capacity(24 * $mb, '8M', '128M'), 'A 128M host decodes about 5 MB.');
        $this->assertSame(8 * $mb - 256 * 1024, FinanceWorkbookSnapshot::capacity(24 * $mb, '8M', '2G'), 'post_max_size leaves room for the other fields.');
        $this->assertSame(0, FinanceWorkbookSnapshot::capacity(24 * $mb, '1K', '16M'));
        $this->assertSame(['5.3', '5.4'], [FinanceWorkbookSnapshot::megabytes(intdiv(96 * $mb, 18)), FinanceWorkbookSnapshot::megabytes(intdiv(96 * $mb, 18), true)]);
    }

    public function test_a_synthetic_workbook_above_the_old_6_mb_cap_is_kept_whole_and_still_checked(): void
    {
        $memory = ini_get('memory_limit');
        ini_set('memory_limit', '1G');
        try {
            $rows = [];
            for ($r = 0; $r < 9000; $r++) {
                for ($c = 0; $c < 12; $c++) {
                    $rows[$r][$c] = $c % 3 === 2 ? ['f' => '=A'.($r + 1).'*2', 'v' => $r * 2, 't' => 2] : ['v' => 'نص تجريبي '.$r.'-'.$c, 's' => 'st'.$c, 't' => 1];
                }
            }
            $json = self::book($rows);
            $this->assertGreaterThan(6 * 1048576, strlen($json));
            if (FinanceWorkbookSnapshot::limit() < strlen($json) + 64) {
                $this->markTestSkipped('This PHP runner accepts at most '.FinanceWorkbookSnapshot::limit().' bytes (post_max_size).');
            }
            $this->assertSame(hash('sha256', $json), hash('sha256', FinanceWorkbookSnapshot::check($json)['json']), 'Nothing is cut or rewritten.');

            // One unsafe formula in the last cell of the large workbook is still found.
            $rows[8999][11] = ['f' => '=WEBSERVICE("http://example.test")'];
            $this->refused(fn () => FinanceWorkbookSnapshot::check(self::book($rows)), 'snapshot');

            // Above the limit: refused whole, with the size it needs and the size allowed.
            config()->set('finance_workspace.max_snapshot_bytes', 6 * 1048576);
            try {
                FinanceWorkbookSnapshot::check($json);
                $this->fail('A workbook above the limit must be refused.');
            } catch (ValidationException $error) {
                $this->assertSame(__('finance_workspace.errors.snapshot_too_large', ['need' => FinanceWorkbookSnapshot::megabytes(strlen($json), true), 'size' => '6.0']),
                    $error->errors()['snapshot'][0]);
            }
        } finally {
            config()->set('finance_workspace.max_snapshot_bytes', 24 * 1048576);
            unset($rows, $json);
            gc_collect_cycles();
            @ini_set('memory_limit', $memory);
        }
    }

    public function test_titles_sources_and_notes(): void
    {
        $this->assertSame('ميزانية 2026.xlsx', FinanceWorkbookSnapshot::title("  ميزانية\t2026.xlsx "));
        $this->assertSame('ميزانية 2026.xlsx', FinanceWorkbookSnapshot::title("ميزانية\n2026.xlsx"));
        foreach (['', '   ', str_repeat('a', 121), ['x'], null] as $bad) {
            $this->refused(fn () => FinanceWorkbookSnapshot::title($bad), 'title');
        }
        $this->assertSame('xlsm', FinanceWorkbookSnapshot::source('xlsm'));
        $this->refused(fn () => FinanceWorkbookSnapshot::source('exe'), 'source');
        $this->assertNull(FinanceWorkbookSnapshot::notes(null));
        $this->assertSame('["التعليقات لم تُستورد"]', FinanceWorkbookSnapshot::notes(['التعليقات لم تُستورد', '  ']));
        $this->refused(fn () => FinanceWorkbookSnapshot::notes(array_fill(0, 61, 'x')), 'notes');
        $this->refused(fn () => FinanceWorkbookSnapshot::notes([str_repeat('x', 401)]), 'notes');
    }

    public function test_the_feature_is_off_by_default_and_every_route_is_registered(): void
    {
        $this->assertFalse((bool) config('finance_workspace.enabled'), 'Off unless FINANCE_WORKSPACE_ENABLED is set.');
        $this->assertStringContainsString("env('FINANCE_WORKSPACE_ENABLED', false)", (string) file_get_contents(base_path('config/finance_workspace.php')));
        foreach (['staff.finance-workspace.index', 'staff.finance-workspace.files.index', 'staff.finance-workspace.files.store', 'staff.finance-workspace.files.show',
            'staff.finance-workspace.files.update', 'staff.finance-workspace.files.rename', 'staff.daily-report.workbook', 'staff.daily-report.workbook-data',
            'owner.department-reports.workbook', 'owner.department-reports.workbook-data'] as $name) {
            $this->assertTrue(Route::has($name), $name);
        }
        $urls = FinanceWorkspaceAssets::urls();
        $this->assertTrue($urls === null || (str_contains($urls['script'], '/build/finance-workspace/workspace.js?v=') && str_contains($urls['style'], '/build/finance-workspace/workspace.css?v=')));
    }

    public function test_both_languages_have_the_same_keys(): void
    {
        $keys = fn (array $lines, string $prefix = ''): array => collect($lines)->flatMap(fn ($value, $key) => is_array($value)
            ? array_map(fn ($inner) => $prefix.$key.'.'.$inner, array_keys($value)) : [$prefix.$key])->sort()->values()->all();
        $this->assertSame($keys(require base_path('lang/en/finance_workspace.php')), $keys(require base_path('lang/ar/finance_workspace.php')));
    }
}

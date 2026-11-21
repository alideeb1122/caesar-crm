<?php

namespace Tests\Unit;

use App\DepartmentFiles\DepartmentFileReadiness;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * D-282: Finance administrative files without a scanner on Staging only. The rule needs exactly "staging" and its own boolean
 * flag; it opens only versions stored under it (unscanned_at) that still wait for a scan, never a rejected or earlier pending
 * version, and is never a scan verdict. Off by default, and the regular scan-before-access rule applies everywhere else.
 */
class DepartmentFileReadinessTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->app->instance('env', 'testing');
        parent::tearDown();
    }

    private function readiness(string $environment, mixed $flag): DepartmentFileReadiness
    {
        $this->app->instance('env', $environment);
        config()->set('department_files.unscanned_staging', $flag);

        return app(DepartmentFileReadiness::class);
    }

    private function version(string $status, ?string $unscannedAt = '2026-11-20 08:00:00.000000'): object
    {
        return (object) ['scan_status' => $status, 'unscanned_at' => $unscannedAt];
    }

    public function test_the_exception_is_off_by_default(): void
    {
        $this->app->instance('env', 'staging');
        $this->assertFalse(config('department_files.unscanned_staging'));
        $this->assertFalse(app(DepartmentFileReadiness::class)->unscannedActive());
        $this->assertFalse(app(DepartmentFileReadiness::class)->usable($this->version('pending_scan')));
    }

    public static function environments(): array
    {
        return [
            'staging with the flag' => ['staging', true, true],
            'staging without the flag' => ['staging', false, false],
            'staging with a string flag' => ['staging', 'true', false],
            'production with the flag' => ['production', true, false],
            'local with the flag' => ['local', true, false],
            'testing with the flag' => ['testing', true, false],
            'Staging in another case' => ['Staging', true, false],
        ];
    }

    #[DataProvider('environments')]
    public function test_exception_is_active_only_on_exact_staging_with_its_own_boolean_flag(string $environment, mixed $flag, bool $active): void
    {
        $readiness = $this->readiness($environment, $flag);
        // Other modules' Staging flags never open administrative files.
        config()->set('reservations.unscanned_test_release', true);
        config()->set('visa.unscanned_test_release', true);

        $this->assertSame($active, $readiness->unscannedActive());
        $this->assertSame($active, $readiness->usable($this->version('pending_scan')));
        $this->assertSame($active ? 'unscanned' : 'pending_scan', $readiness->state($this->version('pending_scan')));
        $this->assertTrue($readiness->usable($this->version('available', null)), 'A clean version is usable everywhere.');
        $this->assertSame('available', $readiness->state($this->version('available', null)));
    }

    public function test_only_versions_stored_under_the_exception_and_still_unscanned_are_opened(): void
    {
        $readiness = $this->readiness('staging', true);
        $this->assertTrue($readiness->unscanned($this->version('pending_scan')));
        $this->assertFalse($readiness->usable($this->version('pending_scan', null)), 'A version stored before the exception stays behind the scan.');
        $this->assertSame('pending_scan', $readiness->state($this->version('pending_scan', null)));
        $this->assertFalse($readiness->usable($this->version('rejected')), 'A rejected version is never opened, even if it was stored unscanned.');
        $this->assertSame('rejected', $readiness->state($this->version('rejected')));
        $this->assertFalse($readiness->unscanned($this->version('available')), 'A version a scanner made clean is not labelled unscanned.');
        $this->assertSame('available', $readiness->state($this->version('available')));
        $this->assertFalse($readiness->usable((object) ['scan_status' => 'pending_scan']), 'No marker proven, no access.');
        $this->assertFalse($readiness->usable($this->version('unknown')));
    }

    public function test_the_usable_query_matches_the_rule(): void
    {
        $query = fn (DepartmentFileReadiness $readiness) => $readiness->whereUsable(DB::table('department_file_versions as v'), 'v');
        $off = $query($this->readiness('production', true));
        $this->assertSame('select * from "department_file_versions" as "v" where ("v"."scan_status" = ?)', $off->toSql());
        $this->assertSame(['available'], $off->getBindings());
        $on = $query($this->readiness('staging', true));
        $this->assertSame('select * from "department_file_versions" as "v" where ("v"."scan_status" = ? or ("v"."scan_status" = ? and "v"."unscanned_at" is not null))', $on->toSql());
        $this->assertSame(['available', 'pending_scan'], $on->getBindings());
    }
}

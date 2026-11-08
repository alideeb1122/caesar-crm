<?php

namespace Tests\Unit;

use App\Visa\VisaFileReadiness;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisaFileReadinessTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->app->instance('env', 'testing');
        parent::tearDown();
    }

    public static function environments(): array
    {
        return [
            'staging enabled' => ['staging', true, true],
            'staging disabled' => ['staging', false, false],
            'string is not enabled' => ['staging', 'true', false],
            'production enabled' => ['production', true, false],
            'similar environment' => ['staging-x', true, false],
            'case differs' => ['Staging', true, false],
            'testing enabled' => ['testing', true, false],
        ];
    }

    #[DataProvider('environments')]
    public function test_pending_file_without_release_is_usable_only_in_exact_staging_with_boolean_flag(string $environment, mixed $flag, bool $allowed): void
    {
        $this->app->instance('env', $environment);
        config()->set('visa.unscanned_test_release', $flag);
        $readiness = app(VisaFileReadiness::class);
        $file = (object) ['scan_status' => 'pending_scan', 'removed_at' => null];

        $this->assertSame($allowed, $readiness->usable($file));
        $this->assertSame($allowed, $readiness->unscannedTest($file));
        $this->assertSame('pending_scan', $file->scan_status);
    }

    public static function fileStates(): array
    {
        return [
            'pending' => ['pending_scan', null, true, true],
            'quarantined' => ['quarantined', null, false, false],
            'removed pending' => ['pending_scan', '2026-11-08 08:00:00', false, false],
            'removed state' => ['removed', '2026-11-08 08:00:00', false, false],
            'scanned' => ['available', null, true, false],
            'removed scanned' => ['available', '2026-11-08 08:00:00', false, false],
        ];
    }

    #[DataProvider('fileStates')]
    public function test_staging_exception_never_reopens_removed_or_quarantined_files_or_labels_scanned_as_test(string $state, ?string $removedAt, bool $usable, bool $unscanned): void
    {
        $this->app->instance('env', 'staging');
        config()->set('visa.unscanned_test_release', true);
        $readiness = app(VisaFileReadiness::class);
        $file = (object) ['scan_status' => $state, 'removed_at' => $removedAt];

        $this->assertSame($usable, $readiness->usable($file));
        $this->assertSame($unscanned, $readiness->unscannedTest($file));
    }
}

<?php

namespace Tests\Unit;

use App\Attendance\AttendanceExceptionInput;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AttendanceExceptionInputTest extends TestCase
{
    private static function draft(): array
    {
        return ['exception_type' => 'official_holiday', 'scope' => 'company', 'start_work_date' => '2026-11-02',
            'end_work_date' => '2026-11-02', 'reason' => 'عطلة رسمية معتمدة'];
    }

    public function test_a_scope_is_canonical_and_keeps_inclusive_work_dates(): void
    {
        $draft = (new AttendanceExceptionInput)->normalize(array_replace(self::draft(), ['scope' => 'departments',
            'department_ids' => ['7', 2], 'end_work_date' => '2026-11-03', 'reason' => '  سبب واضح  ']));
        $this->assertSame(['exception_type' => 'official_holiday', 'scope' => 'departments', 'start_work_date' => '2026-11-02',
            'end_work_date' => '2026-11-03', 'reason' => 'سبب واضح', 'department_ids' => [2, 7], 'user_ids' => []], $draft);
    }

    #[DataProvider('invalidDrafts')]
    public function test_invalid_ranges_or_ambiguous_scopes_are_refused(array $changes): void
    {
        $this->expectException(ValidationException::class);
        (new AttendanceExceptionInput)->normalize(array_replace(self::draft(), $changes));
    }

    public static function invalidDrafts(): array
    {
        return [
            'impossible date' => [['start_work_date' => '2026-02-30']],
            'reversed dates' => [['end_work_date' => '2026-11-01']],
            'exclusive boundary overflow' => [['end_work_date' => '9999-12-31']],
            'time not work date' => [['start_work_date' => '2026-11-02 06:00']],
            'unknown type' => [['exception_type' => 'leave']],
            'unknown writable field' => [['cancelled_at' => '2026-11-02']],
            'company with people' => [['user_ids' => [1]]],
            'empty department scope' => [['scope' => 'departments']],
            'both scopes' => [['scope' => 'users', 'user_ids' => [1], 'department_ids' => [2]]],
            'duplicate identity variants' => [['scope' => 'users', 'user_ids' => [1, '1']]],
            'non list ids' => [['scope' => 'users', 'user_ids' => ['person' => 1]]],
            'negative identity' => [['scope' => 'users', 'user_ids' => [-1]]],
            'fractional identity' => [['scope' => 'users', 'user_ids' => [1.5]]],
            'oversized identity' => [['scope' => 'users', 'user_ids' => ['9999999999999999999']]],
            'blank reason' => [['reason' => '  ']],
            'reason control' => [['reason' => "hidden\0reason"]],
            'oversized reason' => [['reason' => str_repeat('ا', 1001)]],
        ];
    }
}

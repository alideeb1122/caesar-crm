<?php

namespace Tests\Feature;

use App\Attendance\AttendanceAccess;
use App\Attendance\AttendanceReads;
use Tests\Support\AttendanceTestCase;

/**
 * FIN-WORKSPACE slice 2 on MariaDB: a FINANCE department records attendance through the unchanged D-172 rules. Its employees
 * see their own rows, its head the rows recorded in Finance, and neither gains HR corrections or other departments' rows.
 */
class FinanceAttendanceTest extends AttendanceTestCase
{
    private const DAY = ['from' => '2026-10-12', 'to' => '2026-10-12'];

    public function test_finance_staff_record_and_read_within_the_existing_scopes_only(): void
    {
        $this->recorder('department_head');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance']);
        $finance = $this->staff['department'];
        $visa = $this->department('VISA');
        $this->member('clerk', 'employee', $finance);
        $this->member('colleague', 'employee', $finance);
        $this->member('visa', 'employee', $visa);
        $this->moveTo('2026-10-12 09:00:00');
        $head = $this->cycle('staff');
        $clerk = $this->cycle('clerk');
        $colleague = $this->cycle('colleague');
        $other = $this->cycle('visa');

        $this->assertSame([$clerk], $this->ids('clerk'));
        $this->assertSame([$colleague], $this->ids('colleague'));
        $this->assertSame([$head, $clerk, $colleague], $this->ids('staff'), 'The Finance head reads rows recorded in Finance only.');
        $this->assertSame([$other], $this->ids('visa'));
        $this->assertSame([], $this->ids('clerk', ['user_id' => $this->actors['colleague']['id']]));
        $this->forbidden(fn () => app(AttendanceReads::class)->day($this->actors['clerk']['session'], ['work_date' => '2026-10-12', 'user_id' => $this->actors['colleague']['id']]));
        // No company-wide HR correction right comes with the department or its head.
        foreach (['staff', 'clerk'] as $actor) {
            $this->forbidden(fn () => app(AttendanceAccess::class)->asHr($this->actors[$actor]['session'], fn (): bool => true));
            $this->forbidden(fn () => app(AttendanceAccess::class)->asHrViewer($this->actors[$actor]['session'], fn (): bool => true));
        }
        $this->assertSame([$finance, $finance, $finance, $visa], array_map(fn (int $id): int => (int) $this->database->table('attendance_sessions')->where('id', $id)->value('department_id'),
            [$head, $clerk, $colleague, $other]));
    }

    private function cycle(string $actor): int
    {
        $started = $this->clockIn(actor: $actor);
        $this->tick(60);
        $this->clockOut($started, $actor);
        $this->tick(1);

        return $started['session']['id'];
    }

    private function ids(string $actor, array $filters = []): array
    {
        $ids = array_column(app(AttendanceReads::class)->sessions($this->actors[$actor]['session'], self::DAY + $filters)['rows'], 'id');
        sort($ids);

        return $ids;
    }
}

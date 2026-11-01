<?php

namespace Tests\Feature;

use App\Attendance\AttendanceReads;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

class AttendanceAccessTest extends AttendanceTestCase
{
    private const DAY = ['from' => '2026-10-12', 'to' => '2026-10-12'];

    public function test_viewers_are_scoped_by_own_rows_or_historical_department_before_any_detail(): void
    {
        $this->recorder();
        $visa = $this->staff['department'];
        $sales = $this->department('SALES');
        $this->member('head', 'department_head', $visa);
        $this->member('other', 'employee', $sales);
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-10-12 09:00:00');
        $mine = $this->cycle('staff');
        $headOwn = $this->cycle('head');
        $theirs = $this->cycle('other');
        $all = [$mine, $headOwn, $theirs];

        $this->assertSame([$mine], $this->ids('staff'));
        $this->assertSame([$theirs], $this->ids('other'));
        $this->assertSame([$mine, $headOwn], $this->ids('head'));
        $this->assertSame($all, $this->ids('hr'));
        $this->assertSame($all, $this->ownerIds());
        // A user filter narrows an authorized scope; it never widens one.
        $this->assertSame([], $this->ids('staff', ['user_id' => $this->actors['other']['id']]));
        $this->assertSame([], $this->ids('head', ['user_id' => (string) $this->actors['other']['id']]));
        $this->assertSame([$theirs], $this->ids('hr', ['user_id' => $this->actors['other']['id']]));
        $this->forbidden(fn () => app(AttendanceReads::class)->day($this->actors['staff']['session'], ['work_date' => '2026-10-12', 'user_id' => $this->actors['other']['id']]));
        $this->forbidden(fn () => app(AttendanceReads::class)->day($this->actors['hr']['session'], ['work_date' => '2026-10-12']));
        $this->assertSame(0, app(AttendanceReads::class)->day($this->actors['head']['session'], ['work_date' => '2026-10-12', 'user_id' => $this->actors['other']['id']])['regular_seconds']);

        // Rows keep their recorded department: the transferred employee keeps own history, the transferred head loses the old one.
        $this->transfer('staff', $sales);
        $this->transfer('head', $sales);
        $moved = $this->cycle('staff');
        $this->assertSame([$mine, $moved], $this->ids('staff'));
        $this->assertSame([$theirs, $moved], $this->ids('head'));
        $this->assertSame([$headOwn], $this->ids('head', ['user_id' => $this->actors['head']['id']]));
        $partial = app(AttendanceReads::class)->day($this->actors['head']['session'], ['work_date' => '2026-10-12', 'user_id' => $this->staff['id']]);
        $this->assertSame([60, false, null, null], [$partial['regular_seconds'], $partial['requirement_known'],
            $partial['remaining_regular_seconds'], $partial['regular_deficit_seconds']]);
        $this->assertSame([$visa, $sales], array_map(fn (int $id): int => (int) $this->database->table('attendance_sessions')->where('id', $id)->value('department_id'), [$mine, $moved]));

        // An inactive department: its head neither reads nor records, its employees cannot even sign in, HR and the Owner still read.
        $this->database->table('departments')->where('id', $sales)->update(['status' => 'inactive']);
        $this->forbidden(fn () => app(AttendanceReads::class)->sessions($this->actors['head']['session'], self::DAY));
        $this->forbidden(fn () => $this->clockIn(actor: 'head'));
        $this->assertSame([...$all, $moved], $this->ids('hr'));
        $this->assertSame([...$all, $moved], $this->ownerIds());
        try {
            $this->clockIn();
            $this->fail('An employee of an inactive department must not record.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('login', $error->errors());
        }
        $this->assertSame(4, $this->database->table('attendance_sessions')->count());
    }

    public function test_owner_and_hr_role_read_without_any_recording_and_a_staff_login_is_not_an_owner_read(): void
    {
        $this->recorder('hr');
        $this->assertSame(['rows' => [], 'page' => 1, 'has_more' => false], app(AttendanceReads::class)->sessions($this->staffSession, self::DAY));
        $this->assertSame([], $this->ownerIds());
        $this->forbidden(fn () => $this->clockIn());
        try {
            app(AttendanceReads::class)->sessionsForOwner($this->staffSession, self::DAY);
            $this->fail('A staff login must not read through the Owner session.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('login', $error->errors());
        }
        $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->count());
    }

    private function cycle(string $actor): int
    {
        $started = $this->clockIn(actor: $actor);
        $this->tick(60);
        $this->clockOut($started, $actor);
        $this->tick(1);

        return $started['session']['id'];
    }

    private function ids(string $actor, array $filter = []): array
    {
        return $this->sorted(app(AttendanceReads::class)->sessions($this->actors[$actor]['session'], self::DAY + $filter));
    }

    private function ownerIds(): array
    {
        return $this->sorted(app(AttendanceReads::class)->sessionsForOwner($this->session, self::DAY));
    }

    private function sorted(array $page): array
    {
        $ids = array_column($page['rows'], 'id');
        sort($ids);

        return $ids;
    }
}

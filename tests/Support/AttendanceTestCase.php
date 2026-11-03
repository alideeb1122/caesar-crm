<?php

namespace Tests\Support;

use App\Attendance\AttendanceClock;
use App\Identity\OwnerSessions;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Real staff accounts and logins; moving the clock beyond a session's life signs everyone in again instead of extending it. */
abstract class AttendanceTestCase extends StaffSetupTestCase
{
    /** @var array<string, array{id: int, code: string, session: Store, department: int}> */
    protected array $actors = [];

    protected int $now = 1790800030;

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $notices = $this->database->table('notification_events')->where('source_module', 'attendance')->pluck('id');
            $this->database->table('user_notifications')->whereIn('notification_event_id', $notices)->delete();
            $this->database->table('notification_events')->whereIn('id', $notices)->delete();
            // Reminders reference settings, settings their HR commands; a schema test may have rolled 69 back for a moment.
            if ($this->database->getSchemaBuilder()->hasTable('attendance_missing_checkin_alerts')) {
                $this->database->table('attendance_missing_checkin_alerts')->delete();
                $this->database->table('attendance_reminder_settings')->delete();
            }
            // Sessions reference adjustments, anchors and events; adjustments go newest first (each references its predecessor),
            // then anchors, events and attempts. The seeded HR lock row stays; users and departments go with the parent cleanup.
            $this->database->table('attendance_sessions')->delete();
            $this->database->table('attendance_adjustments')->orderByDesc('sequence')->delete();
            $this->database->table('attendance_session_anchors')->delete();
            $this->database->table('attendance_events')->delete();
            $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->delete();
        }
        parent::tearDown();
    }

    /** The main account ("staff"), an active employee by default, signed in through the real staff login. */
    protected function recorder(string $role = 'employee', bool $activeDepartment = true): void
    {
        $this->activeStaff($role);
        if ($role !== 'employee' && $activeDepartment) {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الدوام']);
        }
        $this->signIn($this->staffSession, $this->staff['account_code']);
        $this->actors['staff'] = ['id' => $this->staff['id'], 'code' => $this->staff['account_code'], 'session' => $this->staffSession,
            'department' => $this->staff['department']];
    }

    /** Another active account through the real creation, first login and activation services; needs a current Owner login. */
    protected function member(string $name, string $role, int $department): void
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'زميل', 'display_name_en' => 'Colleague', 'recovery_email' => $name.'@example.test',
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $store = $this->store();
        app(StaffFirstLogin::class)->start($store, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($store, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($store, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($store);
        $this->signIn($store, $handoff['account_code']);
        $this->actors[$name] = ['id' => $id, 'code' => $handoff['account_code'], 'session' => $store, 'department' => $department];
    }

    protected function department(string $code): int
    {
        return (int) $this->database->table('departments')->insertGetId([
            'code' => $code, 'name_ar' => 'قسم', 'name_en' => 'Department', 'display_order' => 0, 'status' => 'active',
            'created_at' => '2026-09-30 00:00:00', 'updated_at' => '2026-09-30 00:00:00',
        ]);
    }

    /** Moves server time to a Damascus local instant; every Owner and staff login is ended and issued again at that time. */
    protected function moveTo(string $local): void
    {
        foreach ($this->actors as $actor) {
            app(StaffSessions::class)->logout($actor['session']);
        }
        app(OwnerSessions::class)->logout($this->session);
        $this->now = $this->instant($local);
        $this->assertSame('authenticated', $this->login($this->session, $this->now));
        foreach ($this->actors as $actor) {
            $this->signIn($actor['session'], $actor['code']);
        }
    }

    /** Small steps within the current logins' idle window. */
    protected function tick(int $seconds): void
    {
        $this->clock($this->now += $seconds);
    }

    /** A real transfer: the account changes, so the old login is ended first and the account signs in again. */
    protected function transfer(string $name, int $department): void
    {
        app(StaffSessions::class)->logout($this->actors[$name]['session']);
        $this->database->table('users')->where('id', $this->actors[$name]['id'])->update(['current_department_id' => $department]);
        $this->actors[$name]['department'] = $department;
        $this->signIn($this->actors[$name]['session'], $this->actors[$name]['code']);
    }

    protected function clockIn(string $type = 'regular', string $actor = 'staff', ?string $key = null): array
    {
        return app(AttendanceClock::class)->clockIn($this->actors[$actor]['session'], $key ?? $this->key(), ['type' => $type]);
    }

    protected function clockOut(array $started, string $actor = 'staff', ?string $key = null): array
    {
        return app(AttendanceClock::class)->clockOut($this->actors[$actor]['session'], $key ?? $this->key(), [
            'session_id' => $started['session']['id'], 'version' => $started['session']['version'], 'type' => $started['event']['session_type'],
        ]);
    }

    protected function key(): string
    {
        return bin2hex(random_bytes(16));
    }

    protected function instant(string $local): int
    {
        return (new DateTimeImmutable($local, new DateTimeZone('Asia/Damascus')))->getTimestamp();
    }

    protected function utc(string $local): string
    {
        return (new DateTimeImmutable($local, new DateTimeZone('Asia/Damascus')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    protected function refused(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('The attendance action must be refused.');
        } catch (ValidationException $error) {
            $this->assertContains(__('attendance.'.$message), array_merge(...array_values($error->errors())));
        }
    }

    protected function forbidden(callable $action): void
    {
        try {
            $action();
            $this->fail('The attendance action must be forbidden.');
        } catch (AuthorizationException $error) {
            $this->assertSame(__('attendance.forbidden'), $error->getMessage());
        }
    }

    protected function signIn(Store $session, string $code): void
    {
        $this->assertSame('authenticated', app(StaffLogin::class)->start($session, $code, self::PASSWORD, $this->device()));
    }
}

<?php

namespace Tests\Feature;

use App\Attendance\AttendanceExceptions;
use App\Attendance\AttendanceReads;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AttendanceTestCase;

class AttendanceExceptionsTest extends AttendanceTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (['attendance_exception_users', 'attendance_exception_departments', 'attendance_calendar_exceptions'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    private function prepareHr(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-02 10:00:00');
    }

    private function createException(array $changes = [], ?string $key = null): array
    {
        return app(AttendanceExceptions::class)->create($this->actors['hr']['session'], $key ?? $this->key(), array_replace([
            'exception_type' => 'official_holiday', 'scope' => 'company', 'start_work_date' => '2026-11-02',
            'end_work_date' => '2026-11-03', 'reason' => 'عطلة معتمدة من الموارد البشرية',
        ], $changes));
    }

    public function test_creation_and_cancellation_replay_without_erasing_history_or_work(): void
    {
        $this->prepareHr();
        $started = $this->clockIn();
        $this->tick(1800);
        $this->clockOut($started);
        $movements = $this->database->table('attendance_events')->orderBy('id')->get()->all();
        $sessions = $this->database->table('attendance_sessions')->get()->all();
        $key = $this->key();
        $created = $this->createException([], $key);
        $this->assertSame(['id' => $created['id'], 'cancelled' => false, 'replayed' => false], $created);
        $this->assertSame(['id' => $created['id'], 'cancelled' => false, 'replayed' => true], $this->createException([], $key));
        $this->assertTrue(app(AttendanceExceptions::class)->coversRecordedDay($this->staff['id'], $this->staff['department'], '2026-11-03'));
        $this->assertFalse(app(AttendanceExceptions::class)->coversRecordedDay($this->staff['id'], $this->staff['department'], '2026-11-04'));
        $cancelKey = $this->key();
        $input = ['id' => $created['id'], 'reason' => 'ألغيت العطلة بقرار موثق'];
        $cancelled = app(AttendanceExceptions::class)->cancel($this->actors['hr']['session'], $cancelKey, $input);
        $this->assertSame(['id' => $created['id'], 'cancelled' => true, 'replayed' => false], $cancelled);
        $this->assertSame(['id' => $created['id'], 'cancelled' => true, 'replayed' => true], app(AttendanceExceptions::class)->cancel($this->actors['hr']['session'], $cancelKey, $input));
        $this->assertFalse(app(AttendanceExceptions::class)->coversRecordedDay($this->staff['id'], $this->staff['department'], '2026-11-02'));
        $this->assertSame(json_encode($movements, JSON_THROW_ON_ERROR), json_encode($this->database->table('attendance_events')->orderBy('id')->get()->all(), JSON_THROW_ON_ERROR));
        $this->assertSame(json_encode($sessions, JSON_THROW_ON_ERROR), json_encode($this->database->table('attendance_sessions')->get()->all(), JSON_THROW_ON_ERROR));
        $this->assertSame(2, $this->database->table('audit_events')->where('subject_type', 'attendance_exception')->count());
        $this->assertSame(1, $this->database->table('attendance_calendar_exceptions')->count());
        $this->assertSame($input['reason'], $this->database->table('attendance_calendar_exceptions')->sole()->cancel_reason);
        $history = app(AttendanceExceptions::class)->forHr($this->actors['hr']['session'], ['from' => '2026-11-02', 'to' => '2026-11-03']);
        $this->assertCount(1, $history['rows']);
        $this->assertFalse($history['has_more']);
    }

    public function test_department_and_user_exemptions_do_not_follow_a_current_department_or_cover_other_people(): void
    {
        $this->prepareHr();
        $original = $this->staff['department'];
        $other = $this->department('OTHER');
        $this->createException(['scope' => 'departments', 'department_ids' => [$original]]);
        $this->transfer('staff', $other);
        $exceptions = app(AttendanceExceptions::class);
        $this->assertTrue($exceptions->coversRecordedDay($this->staff['id'], $original, '2026-11-02'));
        $this->assertFalse($exceptions->coversRecordedDay($this->staff['id'], $other, '2026-11-02'));
        $this->createException(['scope' => 'users', 'user_ids' => [$this->staff['id']]]);
        $this->assertTrue($exceptions->coversRecordedDay($this->staff['id'], $other, '2026-11-02'));
        $this->assertFalse($exceptions->coversRecordedDay($this->actors['hr']['id'], $other, '2026-11-02'));
    }

    public function test_whole_day_exemption_requires_all_recorded_departments_and_cancellation_restores_the_target(): void
    {
        $this->prepareHr();
        $original = $this->staff['department'];
        $other = $this->department('SECOND');
        $first = $this->clockIn();
        $this->tick(600);
        $this->clockOut($first);
        $this->transfer('staff', $other);
        $second = $this->clockIn();
        $this->tick(600);
        $this->clockOut($second);
        $read = fn (): array => app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-11-02']);
        $this->createException(['scope' => 'departments', 'department_ids' => [$original]]);
        $partial = $read();
        $this->assertSame([false, 28800, 1200, 27600], [$partial['day_exempt'], $partial['required_regular_seconds'], $partial['regular_seconds'], $partial['remaining_regular_seconds']]);
        $holiday = $this->createException(['scope' => 'departments', 'department_ids' => [$other]]);
        $full = $read();
        $this->assertSame([true, 0, 1200, 0], [$full['day_exempt'], $full['required_regular_seconds'], $full['regular_seconds'], $full['remaining_regular_seconds']]);
        app(AttendanceExceptions::class)->cancel($this->actors['hr']['session'], $this->key(), ['id' => $holiday['id'], 'reason' => 'إلغاء استثناء القسم الثاني']);
        $this->assertSame($partial, $read());
        $this->assertSame($partial, app(AttendanceReads::class)->dayForOwner($this->session, ['work_date' => '2026-11-02', 'user_id' => $this->staff['id']]));
        $empty = app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-11-03']);
        $this->assertSame([false, null, null], [$empty['requirement_known'], $empty['day_exempt'], $empty['required_regular_seconds']]);
    }

    public function test_employee_head_and_owner_cannot_manage_hr_exceptions(): void
    {
        $this->prepareHr();
        $exception = $this->createException();
        $this->member('head', 'department_head', $this->staff['department']);
        foreach ([$this->staffSession, $this->actors['head']['session']] as $session) {
            $this->forbidden(fn () => app(AttendanceExceptions::class)->cancel($session, $this->key(), ['id' => $exception['id'], 'reason' => 'غير مخول']));
            $this->forbidden(fn () => app(AttendanceExceptions::class)->forHr($session, ['from' => '2026-11-02', 'to' => '2026-11-03']));
        }
        $this->expectException(ValidationException::class);
        app(AttendanceExceptions::class)->cancel($this->session, $this->key(), ['id' => $exception['id'], 'reason' => 'لا يتدخل الأونر بالدوام']);
    }

    public function test_a_reused_key_with_a_different_scope_is_refused(): void
    {
        $this->prepareHr();
        $key = $this->key();
        $this->createException([], $key);
        $this->refused('idempotency_conflict', fn () => $this->createException(['reason' => 'سبب مختلف'], $key));
        $this->assertSame(1, $this->database->table('attendance_calendar_exceptions')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'attendance.exception.create')->count());
    }

    public function test_audit_failure_rolls_back_exception_scope_and_attempt(): void
    {
        $this->prepareHr();
        $armed = true;
        $this->database->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`') && in_array('attendance.exception_created', $bindings, true)) {
                $armed = false;
                throw new RuntimeException('Injected exemption audit failure');
            }
        });
        try {
            $this->createException(['scope' => 'users', 'user_ids' => [$this->staff['id']]]);
            $this->fail('Exception and audit must commit together.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected exemption audit failure', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame(0, $this->database->table('attendance_calendar_exceptions')->count());
        $this->assertSame(0, $this->database->table('attendance_exception_users')->count());
        $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'attendance.exception.create')->count());
    }

    public function test_a_company_exception_cannot_gain_a_department_scope_through_direct_sql(): void
    {
        $this->prepareHr();
        $exception = $this->createException();
        try {
            $this->database->table('attendance_exception_departments')->insert([
                'exception_id' => $exception['id'], 'scope' => 'departments', 'department_id' => $this->staff['department'],
            ]);
            $this->fail('The scope must be enforced by the composite foreign key.');
        } catch (QueryException $error) {
            $this->assertSame(1452, (int) $error->errorInfo[1]);
        }
    }

    #[DataProvider('incompleteCancellations')]
    public function test_incomplete_cancellation_facts_are_rejected_below_the_command(array $changes): void
    {
        $this->prepareHr();
        $exception = $this->createException();
        try {
            $this->database->table('attendance_calendar_exceptions')->where('id', $exception['id'])->update($changes);
            $this->fail('A partial cancellation must fail the SQL CHECK, including nullable fields.');
        } catch (QueryException $error) {
            $this->assertSame(4025, (int) $error->errorInfo[1]);
        }
        $this->assertNull($this->database->table('attendance_calendar_exceptions')->sole()->cancelled_at);
    }

    public static function incompleteCancellations(): array
    {
        return [
            'time without actor' => [['cancelled_at' => '2026-11-02 10:00:00']],
            'reason without time' => [['cancel_reason' => 'سبب واضح']],
            'blank reason alone' => [['cancel_reason' => '  ']],
        ];
    }

    public function test_empty_schema_round_trips_and_populated_rollback_refuses_before_any_ddl(): void
    {
        $this->prepareHr();
        $migration = require database_path('migrations/2026_11_02_000068_create_attendance_exceptions.php');
        $schema = Schema::connection('mariadb');
        $columns = $schema->getColumnListing('notification_events');
        $migration->down();
        try {
            $this->assertFalse($schema->hasTable('attendance_calendar_exceptions'));
            $this->assertFalse($schema->hasTable('attendance_exception_users'));
            $this->assertFalse($schema->hasTable('attendance_exception_departments'));
            $this->assertSame($columns, $schema->getColumnListing('notification_events'));
        } finally {
            $migration->up();
        }
        $exception = $this->createException(['scope' => 'departments', 'department_ids' => [$this->staff['department']]]);
        try {
            $migration->down();
            $this->fail('A populated exception must prevent destructive rollback.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of attendance exception history.', $error->getMessage());
        }
        $this->assertTrue($schema->hasTable('attendance_exception_users'));
        $this->assertSame($exception['id'], (int) $this->database->table('attendance_exception_departments')->sole()->exception_id);
    }
}

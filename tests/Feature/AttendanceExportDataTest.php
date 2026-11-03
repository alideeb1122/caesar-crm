<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDailyReport;
use App\Attendance\AttendanceExceptions;
use App\Attendance\AttendanceExportData;
use App\Attendance\AttendanceReads;
use App\Attendance\AttendanceScreens;
use App\Identity\EligibilityHistory;
use Illuminate\Database\QueryException;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\Support\AttendanceTestCase;

/**
 * ATT6-DATA over real lifecycle commands: one export capture equals the authorized screen reads at the same instant, covers
 * the whole daily cohort beyond a screen page in keyset batches, and reads one snapshot while the actor stays locked.
 */
class AttendanceExportDataTest extends AttendanceTestCase
{
    private const COLLEAGUES = 24;

    /** @var list<int> the colleagues' user IDs, in creation order */
    private array $colleagues = [];

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('attendance_calendar_exceptions')->delete();
            $this->database->table('attendance_user_eligibility_changes')->delete();
            $this->database->table('attendance_department_status_changes')->delete();
            $this->database->table('attendance_eligibility_activation')->update(['activated_at' => null, 'audit_event_id' => null]);
        }
        parent::tearDown();
    }

    public function test_daily_and_monthly_exports_equal_the_authorized_screen_reads(): void
    {
        $this->timeline();
        $export = app(AttendanceExportData::class);
        $reports = app(AttendanceDailyReport::class);
        $reads = app(AttendanceReads::class);
        $visa = $this->staff['department'];
        $ops = $this->actors['head']['department'];
        $readAt = $this->utc('2026-10-06 10:00:00');
        $users = fn (array $rows): array => array_map(fn (array $row): int => $row[0]['user_id'], $rows);
        $staffDay = fn (array $rows): array => array_values(array_filter($rows, fn (array $row): bool => $row[0]['user_id'] === $this->staff['id']))[0];

        // The Owner: all 27 proven people of the 3rd (beyond the 25-row page), exactly the screen pages, with its own names.
        [$meta, $rows] = $this->daily($this->session, true, '2026-10-03');
        $this->assertSame(['kind' => 'daily', 'work_date' => '2026-10-03', 'reader' => 'owner', 'department_id' => null, 'read_at_utc' => $readAt, 'rows' => 27], $meta);
        $this->assertSame($this->pages(fn (string $page): array => $reports->forOwner($this->session, ['work_date' => '2026-10-03', 'page' => $page])), array_column($rows, 0));
        $this->assertSame(['no_registration'], array_values(array_unique(array_column(array_column($rows, 0), 'status'))));
        $names = app(AttendanceScreens::class)->names($this->session, true, false, $users($rows), [$visa, $ops], '2026-10-03');
        foreach ($rows as [$day, $found]) {
            $this->assertSame([(array) $names['users'][$day['user_id']], [$day['proven_department_id'] => (array) $names['departments'][$day['proven_department_id']]]],
                [$found['user'], $found['departments']]);
        }
        $this->assertNotContains($this->actors['late']['id'], $users($rows));

        // HR on the 4th: the worked day keeps its overtime apart, the new account is proven missing, the cohort is complete.
        [$meta, $rows] = $this->daily($this->actors['hr']['session'], false, '2026-10-04');
        $this->assertSame(['hr', 28], [$meta['reader'], $meta['rows']]);
        $this->assertSame($this->pages(fn (string $page): array => $reports->forStaff($this->actors['hr']['session'], ['work_date' => '2026-10-04', 'page' => $page])), array_column($rows, 0));
        [$worked, $workedNames] = $staffDay($rows);
        $this->assertSame(['complete', 32400, 3600, 0, null], [$worked['status'], $worked['regular_seconds'], $worked['overtime_seconds'], $worked['regular_deficit_seconds'], $worked['proven_department_id']]);
        $this->assertSame([$visa], array_keys($workedNames['departments']));
        $this->assertContains($this->actors['late']['id'], $users($rows));
        // The company holiday is exempt for everyone proven.
        [, $rows] = $this->daily($this->actors['hr']['session'], false, '2026-10-05');
        $this->assertSame(['exempt'], array_values(array_unique(array_column(array_column($rows, 0), 'status'))));

        // A head: its historical department only, also on the open day where its own session is still pending.
        [$meta, $rows] = $this->daily($this->actors['lead']['session'], false, '2026-10-03');
        $this->assertSame(['department_head', $visa, 26], [$meta['reader'], $meta['department_id'], $meta['rows']]);
        $this->assertSame($this->pages(fn (string $page): array => $reports->forStaff($this->actors['lead']['session'], ['work_date' => '2026-10-03', 'page' => $page])), array_column($rows, 0));
        $this->assertNotContains($this->actors['head']['id'], $users($rows));
        [, $rows] = $this->daily($this->actors['lead']['session'], false, '2026-10-06');
        $this->assertSame([[$this->actors['lead']['id'], 'pending', null]], array_map(fn (array $row): array => [$row[0]['user_id'], $row[0]['status'], $row[0]['regular_deficit_seconds']], $rows));
        [, $rows] = $this->daily($this->actors['head']['session'], false, '2026-10-03');
        $this->assertSame([$this->actors['head']['id']], $users($rows));
        // An Employee has no daily report.
        $this->forbidden(fn () => $this->daily($this->actors['staff']['session'], false, '2026-10-03'));

        // Months: the same month read, unknown totals stay null, the person is named through its own scope.
        $own = $export->month($this->actors['staff']['session'], false, '2026-10', null);
        $this->assertSame($reads->month($this->actors['staff']['session'], ['month' => '2026-10']), $own['data']);
        $this->assertSame(['monthly', '2026-10', $this->staff['id'], 'employee', null, $readAt], [$own['kind'], $own['month'], $own['user_id'], $own['reader'], $own['department_id'], $own['read_at_utc']]);
        $this->assertSame([null, null, 2, 1], [$own['data']['required_regular_seconds'], $own['data']['regular_deficit_seconds'], $own['data']['not_recorded_days'], $own['data']['days_by_status']['exempt']]);
        $this->assertSame([$this->staff['account_code'], [$visa]], [$own['names']['user']['account_code'], array_keys($own['names']['departments'])]);
        $this->assertSame($own['data'], $export->month($this->actors['staff']['session'], false, '2026-10', $this->staff['id'])['data']);
        $this->forbidden(fn () => $export->month($this->actors['staff']['session'], false, '2026-10', $this->actors['late']['id']));
        $late = $export->month($this->actors['hr']['session'], false, '2026-10', $this->actors['late']['id']);
        $this->assertSame($reads->month($this->actors['hr']['session'], ['month' => '2026-10', 'user_id' => $this->actors['late']['id']]), $late['data']);
        $this->assertSame($this->actors['late']['code'], $late['names']['user']['account_code']);
        $this->assertSame($reads->monthForOwner($this->session, ['month' => '2026-10', 'user_id' => $this->staff['id']]), $export->month($this->session, true, '2026-10', $this->staff['id'])['data']);
        $this->assertSame($reads->month($this->actors['lead']['session'], ['month' => '2026-10', 'user_id' => $this->staff['id']]),
            $export->month($this->actors['lead']['session'], false, '2026-10', $this->staff['id'])['data']);
        // Another department's head names nobody of the staff department.
        $cross = $export->month($this->actors['head']['session'], false, '2026-10', $this->staff['id']);
        $this->assertSame([null, []], [$cross['names']['user'], $cross['names']['departments']]);
    }

    public function test_the_daily_export_reads_bounded_keyset_batches_and_keeps_no_rows(): void
    {
        // 101 colleagues, the staff member, both heads and the late account: 105 proven people on the 4th, over one batch.
        $this->timeline(101);
        $this->database->flushQueryLog();
        $this->database->enableQueryLog();
        [$meta, $rows] = $this->daily($this->session, true, '2026-10-04');
        $cohorts = array_values(array_filter($this->database->getQueryLog(), fn (array $query): bool => str_contains($query['query'], ' union ')));
        $this->database->disableQueryLog();
        // Two keyset cohort queries of at most one batch each, never an offset page; the metadata carries no rows.
        $this->assertCount(2, $cohorts);
        foreach ($cohorts as $cohort) {
            $this->assertStringContainsString('limit '.AttendanceExportData::BATCH, $cohort['query']);
            $this->assertStringNotContainsString('offset', $cohort['query']);
        }
        $this->assertSame(['kind' => 'daily', 'work_date' => '2026-10-04', 'reader' => 'owner', 'department_id' => null,
            'read_at_utc' => $this->utc('2026-10-06 10:00:00'), 'rows' => 105], $meta);
        // Every expected person exactly once, in the screen's strict order, each with the screen's own name for it.
        $ids = array_map(fn (array $row): int => $row[0]['user_id'], $rows);
        $expected = [...$this->colleagues, $this->staff['id'], $this->actors['lead']['id'], $this->actors['head']['id'], $this->actors['late']['id']];
        sort($expected);
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($expected, $sorted);
        $this->assertCount(105, array_unique($ids));
        $this->assertSame($this->pages(fn (string $page): array => app(AttendanceDailyReport::class)->forOwner($this->session, ['work_date' => '2026-10-04', 'page' => $page])),
            array_column($rows, 0));
        $screens = app(AttendanceScreens::class);
        foreach (array_chunk($rows, 100) as $chunk) {
            $names = $screens->names($this->session, true, false, array_map(fn (array $row): int => $row[0]['user_id'], $chunk),
                [$this->staff['department'], $this->actors['head']['department']], '2026-10-04');
            foreach ($chunk as [$day, $found]) {
                $this->assertSame((array) $names['users'][$day['user_id']], $found['user']);
                $shown = array_values(array_unique([...array_column($day['sessions'], 'department_id'), ...array_filter([$day['proven_department_id']])]));
                $this->assertSame(array_map(fn (int $id): array => (array) $names['departments'][$id], array_combine($shown, $shown)), $found['departments']);
            }
        }

        // The keyset continues exactly where a batch ends, in the report order, whatever the batch size.
        $report = app(AttendanceDailyReport::class);
        $order = app(AttendanceReads::class)->capture($this->session, true, function (object $viewer, string $now) use ($report): array {
            $all = [];
            $after = null;
            do {
                $batch = $report->cohortAfter($viewer, '2026-10-04', $now, $after, 5);
                array_push($all, ...$batch);
                $after = $batch === [] ? null : end($batch);
            } while (count($batch) === 5);

            return array_column($all, 1);
        });
        $this->assertSame($ids, $order);

        // A capture's reads end with it.
        $day = app(AttendanceReads::class)->capture($this->session, true, fn (object $viewer, string $now, callable $day): callable => $day);
        $this->expectException(LogicException::class);
        $day('2026-10-04', $this->staff['id']);
    }

    public function test_a_capture_reads_one_snapshot_while_the_actor_stays_locked(): void
    {
        $this->timeline();
        $late = $this->actors['late']['id'];
        $hr = $this->actors['hr'];
        config(['database.connections.export_probe' => config('database.connections.mariadb')]);
        $probe = DB::connection('export_probe');
        try {
            $probe->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $seen = app(AttendanceReads::class)->capture($hr['session'], false, function (object $viewer, string $now, callable $day) use ($probe, $late, $hr): array {
                $before = $day('2026-10-04', $late);
                // Committed elsewhere mid-capture: an untracked live change ending the proof, and a renamed account.
                $probe->table('users')->where('id', $late)->update(['current_department_id' => $this->actors['head']['department'], 'display_name_en' => 'Renamed']);
                $blocked = null;
                try {
                    $probe->table('users')->where('id', $hr['id'])->update(['current_role_id' => $probe->table('roles')->where('key', 'employee')->value('id')]);
                } catch (QueryException $error) {
                    $blocked = (int) ($error->errorInfo[1] ?? 0);
                }
                $names = app(AttendanceScreens::class)->namesFor($viewer, false, [$late], [], ['2026-10-04'], $now);

                return [$before['status'], $day('2026-10-04', $late), $names['users'][$late]->display_name_en ?? null, $blocked, $before];
            });
            [$status, $again, $name, $blocked, $before] = $seen;
            $this->assertSame(['no_registration', $before, 1205], [$status, $again, $blocked]);
            $this->assertNotSame('Renamed', $name);
            $this->assertNotNull($name);
        } finally {
            $probe->disconnect();
            DB::purge('export_probe');
        }

        // Under READ COMMITTED a capture fails closed before any row, while the ordinary screen reads are unchanged.
        $isolation = $this->database->selectOne('SELECT @@session.tx_isolation AS level')->level;
        try {
            $this->database->statement("SET SESSION tx_isolation = 'READ-COMMITTED'");
            $delivered = 0;
            try {
                app(AttendanceExportData::class)->daily($hr['session'], false, '2026-10-04', function () use (&$delivered): void {
                    $delivered++;
                });
                $this->fail('A capture must refuse READ COMMITTED.');
            } catch (RuntimeException $error) {
                $this->assertSame('An attendance capture needs REPEATABLE READ for one consistent snapshot.', $error->getMessage());
            }
            $this->assertSame(0, $delivered);
            $this->assertSame('no_registration', app(AttendanceReads::class)->day($hr['session'], ['work_date' => '2026-10-03', 'user_id' => $this->staff['id']])['status']);
        } finally {
            // Restored from the four MariaDB level names only, never an arbitrary value.
            $restore = in_array($isolation, ['READ-UNCOMMITTED', 'READ-COMMITTED', 'REPEATABLE-READ', 'SERIALIZABLE'], true) ? $isolation : 'REPEATABLE-READ';
            $this->database->statement("SET SESSION tx_isolation = '".$restore."'");
        }
        $this->assertSame($isolation, $this->database->selectOne('SELECT @@session.tx_isolation AS level')->level);

        // After the capture the new state is read: the proof is gone, so the person is unknown and leaves the cohort.
        $this->assertSame('no_visible_record', app(AttendanceReads::class)->day($hr['session'], ['work_date' => '2026-10-04', 'user_id' => $late])['status']);
        [$meta, $rows] = $this->daily($hr['session'], false, '2026-10-04');
        $this->assertSame(27, $meta['rows']);
        $this->assertNotContains($late, array_map(fn (array $row): int => $row[0]['user_id'], $rows));
    }

    /** @return array{0: array, 1: list<array{0: array, 1: array}>} the metadata and every streamed row with its names */
    private function daily(Store $session, bool $asOwner, string $workDate): array
    {
        $rows = [];
        $meta = app(AttendanceExportData::class)->daily($session, $asOwner, $workDate, function (array $day, array $names) use (&$rows): void {
            $rows[] = [$day, $names];
        });

        return [$meta, $rows];
    }

    /** Every day of a paged daily screen report. */
    private function pages(callable $page): array
    {
        $days = [];
        for ($number = 1; ; $number++) {
            $read = $page((string) $number);
            array_push($days, ...$read['days']);
            if (! $read['has_more']) {
                return $days;
            }
        }
    }

    /**
     * Accounts before the activation at exactly 2026-10-02 06:00 (with enough colleagues that a daily cohort spans two screen
     * pages), one account created mid-day on the 3rd, nine regular hours and one overtime hour on the 4th, a company holiday
     * on the 5th, and the VISA head's open session on the 6th; "now" is the 6th at 10:00.
     */
    private function timeline(int $colleagues = self::COLLEAGUES): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('lead', 'department_head', $this->staff['department']);
        $this->member('head', 'department_head', $this->department('OPS'));
        for ($colleague = 1; $colleague <= $colleagues; $colleague++) {
            $this->member('colleague'.$colleague, 'employee', $this->staff['department']);
            $this->colleagues[] = $this->actors['colleague'.$colleague]['id'];
            // They never act, so later clock moves do not sign them in again.
            unset($this->actors['colleague'.$colleague]);
        }
        $this->moveTo('2026-10-02 06:00:00');
        $this->assertTrue(app(EligibilityHistory::class)->activate()['activated']);
        $this->moveTo('2026-10-03 10:00:00');
        $this->member('late', 'employee', $this->staff['department']);
        $this->moveTo('2026-10-04 08:00:00');
        $regular = $this->clockIn();
        $this->moveTo('2026-10-04 17:00:00');
        $this->clockOut($regular);
        $overtime = $this->clockIn('overtime');
        $this->moveTo('2026-10-04 18:00:00');
        $this->clockOut($overtime);
        app(AttendanceExceptions::class)->create($this->actors['hr']['session'], $this->key(), ['exception_type' => 'official_holiday', 'scope' => 'company',
            'start_work_date' => '2026-10-05', 'end_work_date' => '2026-10-05', 'reason' => 'عطلة رسمية']);
        $this->moveTo('2026-10-06 08:00:00');
        $this->clockIn('regular', 'lead');
        $this->moveTo('2026-10-06 10:00:00');
    }
}

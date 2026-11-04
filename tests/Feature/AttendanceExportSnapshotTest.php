<?php

namespace Tests\Feature;

use App\Attendance\AttendanceExportData;
use App\Attendance\Exports\AttendanceExportFiles;
use App\Attendance\Exports\AttendanceExportSnapshot;
use App\Attendance\Exports\AttendanceExportTable;
use App\Identity\StaffSessions;
use Illuminate\Session\Store;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

/**
 * ATT6-RENDER snapshots over real logins and real clock commands: daily() and month() write exactly the ATT6-DATA capture
 * of the same instant, name the exporter from its own current session, label a head's scope only from captured names, and
 * a refused export leaves no snapshot behind. Eligibility history stays inactive, so empty days stay unknown.
 */
class AttendanceExportSnapshotTest extends AttendanceTestCase
{
    /** @var list<string> snapshot and sentinel files this test created */
    private array $made = [];

    protected function tearDown(): void
    {
        $files = app(AttendanceExportFiles::class);
        foreach ($this->made as $path) {
            $files->discard($path);
        }
        parent::tearDown();
    }

    public function test_snapshots_equal_the_capture_and_name_the_exporter_from_its_session(): void
    {
        $this->worked('staff');
        $snapshots = app(AttendanceExportSnapshot::class);
        $data = app(AttendanceExportData::class);
        $readAt = $this->utc('2026-10-04 17:00:00');

        // The employee's own month: every day row and figure exactly as the capture, the exporter from its own session.
        [$meta, $rows] = $this->read($this->made[] = $snapshots->month($this->actors['staff']['session'], false, '2026-10', null));
        $capture = $data->month($this->actors['staff']['session'], false, '2026-10', null);
        $this->assertSame($capture['data']['days'], $rows);
        $summary = $capture['data'];
        unset($summary['days']);
        $this->assertSame(['monthly', '2026-10', $this->staff['id'], 'employee', null, $readAt, 4, $summary, $capture['names'], null],
            [$meta['kind'], $meta['month'], $meta['user_id'], $meta['reader'], $meta['department_id'], $meta['read_at_utc'], $meta['rows'], $meta['summary'],
                $meta['names'], $meta['scope_department']]);
        // The sessions ended, but the 06:00–06:00 work day is still open: its shortfall is not settled yet.
        $this->assertSame(['pending', 32400, 3600, null], [$rows[3]['status'], $rows[3]['regular_seconds'], $rows[3]['overtime_seconds'], $rows[3]['regular_deficit_seconds']]);
        $this->assertSame($this->account($this->staff['id']), $meta['exported_by']);

        // The Owner's daily report: the same streamed rows and names, the Owner named as exporter.
        [$meta, $rows] = $this->read($this->made[] = $snapshots->daily($this->session, true, '2026-10-04'));
        $this->assertSame($this->daily($this->session, true, '2026-10-04'), [array_diff_key($meta, array_flip(['exported_by', 'scope_department', 'sha256'])), $rows]);
        $this->assertSame([[$this->staff['id']], null], [array_column(array_column($rows, 'day'), 'user_id'), $meta['scope_department']]);
        $owner = (int) $this->database->table('users')->join('roles', 'roles.id', '=', 'users.current_role_id')->where('roles.key', 'owner')->value('users.id');
        $this->assertSame($this->account($owner), $meta['exported_by']);
    }

    public function test_a_head_exports_its_historical_department_only_and_labels_it_from_captured_names(): void
    {
        $this->recorder('department_head');
        $visa = $this->staff['department'];
        $this->member('member', 'employee', $visa);
        $this->member('outsider', 'employee', $this->department('OPS'));
        $this->worked('member', 'outsider');
        $snapshots = app(AttendanceExportSnapshot::class);
        $head = $this->actors['staff']['session'];

        [$meta, $rows] = $this->read($this->made[] = $snapshots->daily($head, false, '2026-10-04'));
        $this->assertSame($this->daily($head, false, '2026-10-04'), [array_diff_key($meta, array_flip(['exported_by', 'scope_department', 'sha256'])), $rows]);
        $this->assertSame(['department_head', $visa, [$this->actors['member']['id']]], [$meta['reader'], $meta['department_id'], array_column(array_column($rows, 'day'), 'user_id')]);
        $this->assertSame($rows[0]['names']['departments'][$visa], $meta['scope_department']);
        $this->assertSame($this->account($this->staff['id']), $meta['exported_by']);
        $this->assertContains(['Scope', 'Department: Department'], (new AttendanceExportTable('en'))->facts($meta));

        // No row shows the department: no label is looked up elsewhere, the scope falls back to its identifier.
        [$meta, $rows] = $this->read($this->made[] = $snapshots->daily($head, false, '2026-10-03'));
        $this->assertSame([[], 0, null], [$rows, $meta['rows'], $meta['scope_department']]);
        $this->assertContains(['Scope', 'Department: #'.$visa], (new AttendanceExportTable('en'))->facts($meta));
        // A member's month names no proven department without eligibility history, so its scope stays the identifier too; a head
        // never settles another person's requirement from its department view.
        [$meta, $rows] = $this->read($this->made[] = $snapshots->month($head, false, '2026-10', $this->actors['member']['id']));
        $this->assertSame([$this->actors['member']['id'], $visa, null, 'partial_view'], [$meta['user_id'], $meta['department_id'], $meta['scope_department'], $rows[3]['status']]);
        // Another department's person: no session and no name reach the head's snapshot.
        [$meta, $rows] = $this->read($this->made[] = $snapshots->month($head, false, '2026-10', $this->actors['outsider']['id']));
        $this->assertSame([null, [0, 0, 0, 0]], [$meta['names']['user'], array_column($rows, 'sessions')]);
    }

    public function test_a_refused_export_removes_only_its_own_snapshot(): void
    {
        $this->recorder();
        $this->member('colleague', 'employee', $this->staff['department']);
        $this->worked('staff');
        $snapshots = app(AttendanceExportSnapshot::class);
        $files = app(AttendanceExportFiles::class);
        $sentinel = $this->made[] = $files->reserve('jsonl');
        file_put_contents($sentinel, 'sentinel bytes');
        $before = $this->listing();

        $this->forbidden(fn () => $snapshots->daily($this->actors['staff']['session'], false, '2026-10-04'));
        $this->forbidden(fn () => $snapshots->month($this->actors['staff']['session'], false, '2026-10', $this->actors['colleague']['id']));
        $this->assertSame($before, $this->listing());
        app(StaffSessions::class)->logout($this->actors['staff']['session']);
        try {
            $snapshots->month($this->actors['staff']['session'], false, '2026-10', null);
            $this->fail('An ended login must not export.');
        } catch (ValidationException $error) {
            $this->assertSame([__('login.reauthenticate')], $error->errors()['login']);
        }
        $this->assertSame($before, $this->listing());
        $this->assertSame('sentinel bytes', file_get_contents($sentinel));
    }

    /** Nine regular hours and one overtime hour on 2026-10-04 for each named actor; "now" ends at 17:00 that day. */
    private function worked(string ...$names): void
    {
        if (! isset($this->actors['staff'])) {
            $this->recorder();
        }
        $this->moveTo('2026-10-04 07:00:00');
        $regular = [];
        foreach ($names as $name) {
            $regular[$name] = $this->clockIn('regular', $name);
        }
        $this->moveTo('2026-10-04 16:00:00');
        $overtime = [];
        foreach ($names as $name) {
            $this->clockOut($regular[$name], $name);
            $overtime[$name] = $this->clockIn('overtime', $name);
        }
        $this->moveTo('2026-10-04 17:00:00');
        foreach ($names as $name) {
            $this->clockOut($overtime[$name], $name);
        }
    }

    /** @return array{array, list<array>} the verified metadata and rows of a snapshot */
    private function read(string $path): array
    {
        $snapshots = app(AttendanceExportSnapshot::class);
        $meta = $snapshots->meta($path);

        return [$meta, iterator_to_array($snapshots->rows($path, $meta['sha256']), false)];
    }

    /** @return array{array, list<array>} the ATT6-DATA daily capture itself, rows shaped as the snapshot stores them */
    private function daily(Store $session, bool $asOwner, string $workDate): array
    {
        $rows = [];
        $meta = app(AttendanceExportData::class)->daily($session, $asOwner, $workDate, function (array $day, array $names) use (&$rows): void {
            $rows[] = ['day' => $day, 'names' => $names];
        });

        return [$meta, $rows];
    }

    /** The only exporter fields a snapshot may carry, straight from the account row. */
    private function account(int $id): array
    {
        $user = $this->database->table('users')->where('id', $id)->first(['id', 'account_code', 'display_name_ar', 'display_name_en']);

        return ['id' => (int) $user->id, 'account_code' => $user->account_code, 'display_name_ar' => $user->display_name_ar, 'display_name_en' => $user->display_name_en];
    }

    /** @return list<string> the entries of the private export directory itself */
    private function listing(): array
    {
        return array_values(array_diff(scandir(app(AttendanceExportFiles::class)->directory()), ['.', '..', 'scratch']));
    }
}

<?php

namespace Tests\Support;

use App\Attendance\Exports\AttendanceExportFiles;
use App\Attendance\Exports\AttendanceExportRequests;
use Illuminate\Session\Store;

/**
 * ATT6-INTEGRATION export tests over real logins, real clock commands and MariaDB. Cleanup removes exactly the files the
 * export rows recorded, then the export notices, file rows and requests, before the attendance cleanup removes the commands.
 */
abstract class AttendanceExportTestCase extends AttendanceTestCase
{
    /** @var list<string> extra private files a test reserved itself */
    protected array $made = [];

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $files = app(AttendanceExportFiles::class);
            if ($this->database->getSchemaBuilder()->hasTable('attendance_export_files')) {
                foreach ($this->database->table('attendance_export_files')->get(['file_key', 'format']) as $file) {
                    $files->discard($files->path($file->file_key, 'jsonl'));
                    $files->discard($files->path($file->file_key, $file->format));
                }
                $events = $this->database->table('notification_events')->whereNotNull('attendance_export_request_id')->pluck('id');
                $this->database->table('user_notifications')->whereIn('notification_event_id', $events)->delete();
                $this->database->table('notification_events')->whereIn('id', $events)->delete();
                $this->database->table('attendance_export_files')->delete();
                $this->database->table('attendance_export_requests')->delete();
            }
            foreach ($this->made as $path) {
                $files->discard($path);
            }
            // A cohort fixture activates the dated eligibility history; its rows reference audit events the parent removes.
            if ($this->database->getSchemaBuilder()->hasTable('attendance_eligibility_activation')) {
                $this->database->table('attendance_user_eligibility_changes')->delete();
                $this->database->table('attendance_department_status_changes')->delete();
                $this->database->table('attendance_eligibility_activation')->update(['activated_at' => null, 'audit_event_id' => null]);
            }
        }
        parent::tearDown();
    }

    /** Nine regular hours and one overtime hour on 2026-10-04 for each named actor; "now" ends at 17:00 that day. */
    protected function worked(string ...$names): void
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

    /** @return array{id: int, replayed: bool, direct: bool} */
    protected function ask(Store $session, array $input, bool $asOwner = false, ?string $key = null): array
    {
        return app(AttendanceExportRequests::class)->request($session, $asOwner, $key ?? $this->key(), $input + ['locale' => 'en']);
    }

    protected function row(int $id): object
    {
        return $this->database->table('attendance_export_requests')->where('id', $id)->sole();
    }

    /** @return list<string> the entries of the private export directory itself */
    protected function listing(): array
    {
        return array_values(array_diff(scandir(app(AttendanceExportFiles::class)->directory()), ['.', '..', 'scratch']));
    }
}

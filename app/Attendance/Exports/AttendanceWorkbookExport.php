<?php

namespace App\Attendance\Exports;

use App\Attendance\AttendanceExportData;
use App\Attendance\WorkDate;
use DateTimeImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * HR-ATT-WORKBOOK: the official company attendance workbook of HR and the Owner, one XLSX for a month or a custom inclusive
 * period of Damascus work dates. It is generated within the asking request from one capture of the current session
 * (AttendanceExportSnapshot::workbook, which reauthorizes the session and refuses every other role) and handed to that
 * request only: no export request row, no queue and nothing another person or role could list, retry or download. The
 * transient snapshot is removed once rendered; the caller removes the file once sent.
 */
final class AttendanceWorkbookExport
{
    /** Employee-days of one workbook at most: about a hundred people over a full month. */
    public const MAX_ROWS = 3100;

    public function __construct(
        private readonly AttendanceExportSnapshot $snapshots,
        private readonly AttendanceXlsxRenderer $xlsx,
        private readonly AttendanceExportFiles $files,
    ) {}

    /**
     * $input: mode 'monthly' with month (Y-m), or mode 'custom' with start and end (Y-m-d, inclusive), and locale.
     *
     * @return array{path: string, name: string}
     */
    public function generate(Session $session, bool $asOwner, array $input): array
    {
        ['start' => $start, 'end' => $end, 'locale' => $locale] = $this->normalize($input);
        $snapshot = $this->snapshots->workbook($session, $asOwner, $start, $end, self::MAX_ROWS);
        try {
            $path = $this->xlsx->render($snapshot, $locale);
        } finally {
            $this->files->discard($snapshot);
        }

        return ['path' => $path, 'name' => 'caesar-attendance-workbook-'.$start.'-to-'.$end.'.xlsx'];
    }

    /** @return array{start: string, end: string, locale: string} */
    private function normalize(array $input): array
    {
        $mode = $input['mode'] ?? null;
        $required = ['mode', 'locale', ...($mode === 'monthly' ? ['month'] : ['start', 'end'])];
        if (! in_array($mode, ['monthly', 'custom'], true) || array_diff($required, array_keys($input)) !== [] || array_diff(array_keys($input), $required) !== []
            || ! in_array($input['locale'], ['ar', 'en'], true)) {
            $this->invalid();
        }
        if ($mode === 'monthly') {
            if (! is_string($input['month']) || preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/', $input['month']) !== 1) {
                $this->invalid();
            }
            $start = $input['month'].'-01';
            $end = (new DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');
        } else {
            [$start, $end] = [$input['start'], $input['end']];
            if (! is_string($start) || ! is_string($end)) {
                $this->invalid();
            }
        }
        try {
            WorkDate::bounds($start);
            WorkDate::bounds($end);
        } catch (InvalidArgumentException) {
            $this->invalid();
        }
        $days = (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->format('%r%a');
        if ($days < 0 || $days >= AttendanceExportData::WORKBOOK_DAYS) {
            throw ValidationException::withMessages(['workbook' => [__('attendance_exports.workbook.period_invalid', ['days' => AttendanceExportData::WORKBOOK_DAYS])]]);
        }

        return ['start' => $start, 'end' => $end, 'locale' => $input['locale']];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['workbook' => [__('attendance_exports.workbook.input_invalid')]]);
    }
}

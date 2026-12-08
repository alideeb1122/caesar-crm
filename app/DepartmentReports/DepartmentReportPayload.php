<?php

namespace App\DepartmentReports;

use App\Attendance\AttendanceToday;

/**
 * The frozen content of one sent report, as stored in department_daily_reports.payload_json: title, narrative, obstacles,
 * department and submitter as they were at sending, the business date, the sending instant and the facts. Pure helpers
 * shared by the Word document, the spreadsheet, the mail and the screens, so all of them say the same thing.
 */
final class DepartmentReportPayload
{
    public const VERSION = 1;

    /**
     * Department, writer, business date and sending time as labelled lines in $locale.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function lines(array $payload, string $locale): array
    {
        $t = fn (string $key): string => trans('department_reports.fields.'.$key, [], $locale);

        return [
            [$t('department'), AttendanceToday::name($payload['department'], 'name', $locale)],
            [$t('submitter'), AttendanceToday::name($payload['submitter'], 'name', $locale)],
            [$t('report_date'), $payload['report_date']],
            [$t('submitted_at'), DepartmentReportFacts::local($payload['submitted_at']).' '.trans('department_reports.damascus', [], $locale)],
        ];
    }

    /** Non-empty paragraphs of a narrative field, in order. @return list<string> */
    public static function paragraphs(?string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $text)), fn (string $line): bool => $line !== ''));
    }

    /** An ASCII file name: department code, business date and type; the department name stays inside the file. */
    public static function filename(array $payload, string $extension): string
    {
        return 'caesar-daily-report-'.strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $payload['department']['code'])).'-'.$payload['report_date'].'.'.$extension;
    }
}

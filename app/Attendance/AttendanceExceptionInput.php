<?php

namespace App\Attendance;

use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Work-date exemptions are separate from appointments; dates are inclusive and never converted to civil midnights. */
final class AttendanceExceptionInput
{
    public function normalize(array $input): array
    {
        $required = ['exception_type', 'scope', 'start_work_date', 'end_work_date', 'reason'];
        if (array_diff(array_keys($input), [...$required, 'department_ids', 'user_ids']) !== [] || array_diff($required, array_keys($input)) !== []) {
            $this->invalid();
        }
        if (! in_array($input['exception_type'], ['official_holiday', 'emergency'], true)
            || ! in_array($input['scope'], ['company', 'departments', 'users'], true)) {
            $this->invalid();
        }
        $from = $this->date($input['start_work_date']);
        $to = $this->date($input['end_work_date']);
        if ($to < $from) {
            $this->invalid();
        }

        return ['exception_type' => $input['exception_type'], 'scope' => $input['scope'], 'start_work_date' => $from,
            'end_work_date' => $to, 'reason' => $this->reason($input['reason']),
            'department_ids' => $this->ids($input['department_ids'] ?? [], $input['scope'] === 'departments'),
            'user_ids' => $this->ids($input['user_ids'] ?? [], $input['scope'] === 'users')];
    }

    public function reason(mixed $reason): string
    {
        if (! is_string($reason) || ! mb_check_encoding($reason, 'UTF-8')) {
            $this->invalid();
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000 || preg_match('/[\p{Cc}\p{Cf}]/u', $reason) === 1) {
            $this->invalid();
        }

        return $reason;
    }

    public function date(mixed $date): string
    {
        if (! is_string($date)) {
            $this->invalid();
        }
        try {
            WorkDate::bounds($date);
        } catch (InvalidArgumentException) {
            $this->invalid();
        }

        return $date;
    }

    public function positive(mixed $id): int
    {
        if (is_int($id) && $id > 0 && $id <= 999999999999999999) {
            return $id;
        }
        if (is_string($id) && preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1) {
            return (int) $id;
        }
        $this->invalid();
    }

    private function ids(mixed $ids, bool $required): array
    {
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > 200 || ($required ? $ids === [] : $ids !== [])) {
            $this->invalid();
        }
        $normalized = array_map($this->positive(...), $ids);
        if (count(array_unique($normalized)) !== count($normalized)) {
            $this->invalid();
        }
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['attendance_exception' => [__('attendance.input_invalid')]]);
    }
}

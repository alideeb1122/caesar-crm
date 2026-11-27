<?php

namespace App\Attendance\Exports;

use App\Attendance\AttendanceExportData;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Generator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;

/**
 * ATT6-RENDER: the private transient snapshot of one ATT6-DATA capture, the single source every export file renders from.
 * The daily rows are written to the file inside the held capture as they stream, one batch in memory at a time, so nothing
 * slow (no rendering, no encoding of a document) runs while the actor is locked. The file is JSON lines: a header with the
 * format and kind, one line per row exactly as the capture gave it, and a trailer with the capture metadata and the SHA-256
 * of everything before it. A missing, truncated or altered file is refused; the hash detects corruption, the private
 * directory is the access boundary. A failed capture leaves no snapshot behind.
 */
final class AttendanceExportSnapshot
{
    private const FORMAT = 'caesar-attendance-export';

    private const VERSION = 1;

    /** Bytes per line; a longer or unterminated line is not a snapshot line. */
    private const LINE_MAX = 1048576;

    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private readonly AttendanceExportData $data,
        private readonly AttendanceExportFiles $files,
        private readonly StaffSessions $staff,
        private readonly OwnerSessions $owners,
    ) {}

    /** The whole daily report cohort of $workDate at one read instant; returns the snapshot path. */
    public function daily(Session $session, bool $asOwner, string $workDate): string
    {
        return $this->write('daily', function (callable $put) use ($session, $asOwner, $workDate): array {
            $exporter = $this->exporter($session, $asOwner);
            // Only the exporter's own department name is kept from the captured names, for a head's scope label.
            $scope = null;
            $meta = $this->data->daily($session, $asOwner, $workDate, function (array $day, array $names) use ($put, $exporter, &$scope): void {
                $scope ??= $exporter['department_id'] === null ? null : ($names['departments'][$exporter['department_id']] ?? null);
                $put(['day' => $day, 'names' => $names]);
            });

            return $meta + $this->identity($exporter, $meta['department_id'], $scope);
        });
    }

    /** One person's month at one read instant: the summary in the trailer, each day as a row. */
    public function month(Session $session, bool $asOwner, string $month, ?int $userId): string
    {
        return $this->write('monthly', function (callable $put) use ($session, $asOwner, $month, $userId): array {
            $exporter = $this->exporter($session, $asOwner);

            return $this->monthMeta($put, $exporter, $this->data->month($session, $asOwner, $month, $userId));
        });
    }

    /**
     * HR-ATT-WORKBOOK: every daily report row of the period at one read instant, as daily rows. More than $limit rows refuses
     * the export while it is captured, before anything is rendered: the company workbook is generated within one request.
     */
    public function workbook(Session $session, bool $asOwner, string $start, string $end, int $limit): string
    {
        return $this->write('workbook', function (callable $put) use ($session, $asOwner, $start, $end, $limit): array {
            $exporter = $this->exporter($session, $asOwner);
            $count = 0;
            $meta = $this->data->workbook($session, $asOwner, $start, $end, function (array $day, array $names) use ($put, $limit, &$count): void {
                if (++$count > $limit) {
                    throw ValidationException::withMessages(['export' => [__('attendance_exports.workbook.too_large', ['rows' => $limit])]]);
                }
                $put(['day' => $day, 'names' => $names]);
            });

            return $meta + $this->identity($exporter, null, null);
        });
    }

    /**
     * ATT6-INTEGRATION: the snapshot of one claimed export request, written under the attempt's file key. The capture
     * authorizes the persisted requester and the claim itself (AttendanceAccess::asExportRequest); the exporter's names come
     * from its locked account in that same capture, including when the report has no rows.
     *
     * @param  object{id: int|string, report_kind: string, work_date: ?string, month: ?string, subject_user_id: int|string|null, requester_department_id: int|string|null}  $request
     */
    public function forRequest(object $request, string $token, string $key): string
    {
        $id = (int) $request->id;
        if ($request->report_kind === 'daily') {
            return $this->write('daily', function (callable $put) use ($id, $token, $request): array {
                $scope = null;
                $meta = $this->data->dailyForRequest($id, $token, $request->work_date, function (array $day, array $names) use ($put, $request, &$scope): void {
                    $scope ??= $request->requester_department_id === null ? null : ($names['departments'][(int) $request->requester_department_id] ?? null);
                    $put(['day' => $day, 'names' => $names]);
                });
                $exporter = $meta['exporter'];
                unset($meta['exporter']);

                return $meta + $this->identity($exporter, $meta['department_id'], $scope);
            }, $key);
        }

        return $this->write('monthly', function (callable $put) use ($id, $token, $request): array {
            $capture = $this->data->monthForRequest($id, $token, $request->month, $request->subject_user_id === null ? null : (int) $request->subject_user_id);

            return $this->monthMeta($put, $capture['exporter'], $capture);
        }, $key);
    }

    /** The month capture's rows and trailer, shared by month() and forRequest(). */
    private function monthMeta(callable $put, array $exporter, array $capture): array
    {
        foreach ($capture['data']['days'] as $day) {
            $put($day);
        }
        $summary = $capture['data'];
        unset($summary['days']);

        return ['kind' => 'monthly', 'month' => $capture['month'], 'user_id' => $capture['user_id'], 'reader' => $capture['reader'],
            'department_id' => $capture['department_id'], 'read_at_utc' => $capture['read_at_utc'], 'rows' => count($capture['data']['days']),
            'summary' => $summary, 'names' => $capture['names']] + $this->identity($exporter, $capture['department_id'],
                $capture['department_id'] === null ? null : ($capture['names']['departments'][$capture['department_id']] ?? null));
    }

    /**
     * Who exports, read through the real current-session API before the capture (which reauthenticates the same session):
     * the account code and display names only, and the current department for a head's scope label.
     *
     * @return array{user: array, department_id: ?int}
     */
    private function exporter(Session $session, bool $asOwner): array
    {
        return $this->account($asOwner ? $this->owners->current($session) : $this->staff->current($session));
    }

    /** @return array{user: array, department_id: ?int} */
    private function account(?object $user): array
    {
        if ($user === null) {
            throw new RuntimeException('The exporting account is missing.');
        }

        return ['user' => ['id' => (int) $user->id, 'account_code' => $user->account_code, 'display_name_ar' => $user->display_name_ar,
            'display_name_en' => $user->display_name_en], 'department_id' => $user->current_department_id === null ? null : (int) $user->current_department_id];
    }

    /**
     * The exporter and scope fields of the metadata. The capture's own scope decides: a head's department must still be the
     * exporter's, or the account changed between the two reads and nothing is labelled with a stale identity. $captured is the
     * department's name as the capture itself showed it (null when no row showed it: the label falls back to its identifier).
     *
     * @return array{exported_by: array, scope_department: ?array}
     */
    private function identity(array $exporter, ?int $scopeDepartment, ?array $captured): array
    {
        if ($scopeDepartment !== null && $scopeDepartment !== $exporter['department_id']) {
            throw new RuntimeException('The exporting account changed during the attendance export capture.');
        }

        return ['exported_by' => $exporter['user'], 'scope_department' => $scopeDepartment === null ? null : $captured];
    }

    /**
     * The verified metadata of a snapshot, with its 'sha256'. Reads the whole file once, one line at a time.
     *
     * @return array{kind: string, reader: string, department_id: ?int, read_at_utc: string, rows: int, sha256: string}
     */
    public function meta(string $path): array
    {
        $scan = $this->scan($path, false);
        foreach ($scan as $_) {
        }

        return $scan->getReturn();
    }

    /** The rows of a snapshot in capture order; the file is verified again against $sha256 when the last row was read. */
    public function rows(string $path, string $sha256): Generator
    {
        $meta = yield from $this->scan($path, true);
        if (! hash_equals($sha256, $meta['sha256'])) {
            throw new RuntimeException('The attendance export snapshot changed while it was read.');
        }
    }

    /**
     * The one snapshot format writer, behind daily() and month(); trusted internal code only, never request input (the
     * renderer tests feed it named synthetic fixtures). $produce($put) calls $put(array $row) per row and returns the capture
     * metadata of $kind. The snapshot is complete only once the trailer is written and the file closed; on any failure the
     * reserved file is removed. $key is an export attempt's file key (AttendanceExportFiles::reserve).
     */
    public function write(string $kind, callable $produce, ?string $key = null): string
    {
        $path = $this->files->reserve('jsonl', $key);
        $handle = null;
        $complete = false;
        try {
            $handle = fopen($path, 'wb');
            if ($handle === false) {
                throw new RuntimeException('The attendance export snapshot could not be opened.');
            }
            $hash = hash_init('sha256');
            $line = function (string $line) use ($handle, $hash): void {
                hash_update($hash, $line);
                $this->put($handle, $line);
            };
            $line($this->encode(['format' => self::FORMAT, 'version' => self::VERSION, 'kind' => $kind])."\n");
            $count = 0;
            $meta = $produce(function (array $row) use ($line, &$count): void {
                $line($this->encode(['row' => $row])."\n");
                $count++;
            });
            if (($meta['kind'] ?? null) !== $kind || ($meta['rows'] ?? null) !== $count) {
                throw new RuntimeException('The attendance export capture does not match its rows.');
            }
            $end = $this->encode($meta);
            hash_update($hash, $end);
            $this->put($handle, '{"end":'.$end.',"sha256":"'.hash_final($hash).'"}'."\n");
            $flushed = fflush($handle);
            $closed = fclose($handle);
            $handle = null;
            if (! $flushed || ! $closed) {
                throw new RuntimeException('The attendance export snapshot could not be completed.');
            }
            $complete = true;

            return $path;
        } finally {
            if ($handle !== null) {
                fclose($handle);
            }
            if (! $complete) {
                $this->files->discard($path);
            }
        }
    }

    /** @return Generator<int, array, mixed, array> rows (or nulls when not decoding), returning the verified metadata */
    private function scan(string $path, bool $decode): Generator
    {
        $handle = fopen($this->files->owned($path, 'jsonl'), 'rb');
        if ($handle === false) {
            throw new RuntimeException('The attendance export snapshot could not be opened.');
        }
        try {
            $hash = hash_init('sha256');
            $header = $this->line($handle);
            $head = $header === null ? null : $this->decode($header);
            if (! is_array($head) || ! in_array($head['kind'] ?? null, ['daily', 'monthly', 'workbook'], true)
                || $head !== ['format' => self::FORMAT, 'version' => self::VERSION, 'kind' => $head['kind']]) {
                throw $this->invalid();
            }
            hash_update($hash, $header);
            $count = 0;
            $previous = $this->line($handle);
            while ($previous !== null && ($next = $this->line($handle)) !== null) {
                hash_update($hash, $previous);
                $row = $decode ? $this->decode($previous) : null;
                if ($decode && (! is_array($row) || array_keys($row) !== ['row'] || ! is_array($row['row']))) {
                    throw $this->invalid();
                }
                $count++;
                yield $decode ? $row['row'] : null;
                $previous = $next;
            }
            // The trailer is exactly {"end":<metadata>,"sha256":"<hex>"}; the hash covers the metadata bytes as written.
            if ($previous === null || preg_match('/\A\{"end":(\{.*\}),"sha256":"([0-9a-f]{64})"\}\n\z/s', $previous, $trailer) !== 1) {
                throw $this->invalid();
            }
            hash_update($hash, $trailer[1]);
            $meta = $this->decode($trailer[1]);
            if (! hash_equals(hash_final($hash), $trailer[2]) || ! is_array($meta) || ($meta['kind'] ?? null) !== $head['kind'] || ($meta['rows'] ?? null) !== $count) {
                throw $this->invalid();
            }

            return $meta + ['sha256' => $trailer[2]];
        } finally {
            fclose($handle);
        }
    }

    /** One complete line, or null at the end of the file. */
    private function line($handle): ?string
    {
        $line = fgets($handle, self::LINE_MAX + 1);
        if ($line === false) {
            if (! feof($handle)) {
                throw new RuntimeException('The attendance export snapshot could not be read.');
            }

            return null;
        }
        if (! str_ends_with($line, "\n")) {
            throw $this->invalid();
        }

        return $line;
    }

    private function put($handle, string $bytes): void
    {
        if (strlen($bytes) > self::LINE_MAX || fwrite($handle, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('The attendance export snapshot could not be written.');
        }
    }

    private function encode(array $value): string
    {
        return json_encode($value, self::JSON);
    }

    private function decode(string $line): mixed
    {
        try {
            return json_decode($line, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->invalid();
        }
    }

    private function invalid(): RuntimeException
    {
        return new RuntimeException('Not a complete attendance export snapshot.');
    }
}

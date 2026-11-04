<?php

namespace App\Attendance\Exports;

use App\Attendance\AttendanceAccess;
use App\Attendance\AttendanceIntervals;
use App\Notifications\AttendanceExportInbox;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * ATT6-INTEGRATION export work, for the bounded scheduled command and for a request small enough to finish inside its own
 * HTTP request. One attempt: a short request-only claim (token digest, a fresh file key recorded with a pending file row,
 * a lease); the capture, which authorizes the persisted requester and the claim (AttendanceAccess::asExportRequest); the
 * rendering, outside every transaction; then the publication, which authorizes both again before the file becomes the
 * request's. Files are only ever removed outside transactions and only by their recorded key, so a stale attempt never
 * publishes or removes another attempt's file. A failed attempt is retried at most MAX_ATTEMPTS times in total, then the
 * request fails visibly; a lost authority fails it at once. Nothing is reported ready before it is.
 */
final class AttendanceExportWorker
{
    public const LEASE_SECONDS = 900;

    public const MAX_ATTEMPTS = 3;

    /** Ready bytes are kept seven days; the request, file metadata and audit stay. */
    public const KEEP_SECONDS = 604800;

    /** Delay before the next automatic attempt, by attempts made. */
    private const RETRY_SECONDS = [1 => 60, 2 => 300];

    /**
     * mPDF holds the whole document until it is written: a conservative bytes-per-row estimate of the daily table plus a fixed
     * base must fit the memory still free, or the PDF is refused (Excel streams and has no such bound).
     */
    private const PDF_ROW_BYTES = 40960;

    private const PDF_BASE_BYTES = 33554432;

    private const UNLIMITED_MEMORY = 1073741824;

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceExportSnapshot $snapshots,
        private readonly AttendancePdfRenderer $pdf,
        private readonly AttendanceXlsxRenderer $xlsx,
        private readonly AttendanceExportFiles $files,
        private readonly AttendanceExportInbox $notices,
    ) {}

    /**
     * The scheduled run: removes the bytes of abandoned and expired files, expires due ready files, then works at most $limit
     * due requests (queued and available, or processing with an expired lease), each to its outcome. A failure outside an
     * attempt is counted under errors with one opaque reference; nothing about a request or the query reaches the log.
     *
     * @return array{ready: int, retrying: int, failed: int, lost: int, expired: int, swept: int, errors: int, reference: ?string}
     */
    public function work(int $limit = 5): array
    {
        if ($limit < 1 || $limit > 20) {
            throw new InvalidArgumentException('limit must be 1-20');
        }
        $this->outside();
        $counts = ['ready' => 0, 'retrying' => 0, 'failed' => 0, 'lost' => 0, 'expired' => 0, 'swept' => 0, 'errors' => 0, 'reference' => null];
        // Each step returns its own count; a failed step counts as an error and contributes nothing.
        $counts['swept'] = $this->guarded($counts, fn (): int => $this->sweep($limit * 4)) ?? 0;
        $counts['expired'] = $this->guarded($counts, fn (): int => $this->expire($limit * 4)) ?? 0;
        $database = DB::connection('mariadb');
        $now = $this->now();
        $due = $database->table('attendance_export_requests')
            ->where(fn ($due) => $due->where(fn ($queued) => $queued->where('state', 'queued')->where('available_at', '<=', $now))
                ->orWhere(fn ($stale) => $stale->where('state', 'processing')->where('lease_expires_at', '<=', $now)))
            ->orderBy('available_at')->orderBy('id')->limit($limit)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        foreach ($due as $id) {
            $this->guarded($counts, function () use ($id, &$counts): void {
                $claim = $this->claim($id, false);
                if ($claim === 'failed') {
                    $counts['failed']++;
                } elseif (is_array($claim)) {
                    // The process is stopped before the lease could run out under a stuck render; the next run recovers it.
                    set_time_limit(self::LEASE_SECONDS - 60);
                    $counts[$this->process($claim, null, $counts['reference'])]++;
                }
            });
        }

        return $counts;
    }

    /**
     * Works a fresh request inside the HTTP request that created it. When the capture alone outlasts $seconds the attempt is
     * handed back unspent to the scheduled worker, before anything is rendered.
     *
     * @return string ready, failed, queued (continues in the background), lost or the request's state when not claimable
     */
    public function runDirect(int $id, float $seconds): string
    {
        $this->outside();
        $claim = $this->claim($id, true);
        if (! is_array($claim)) {
            return $claim ?? (string) DB::connection('mariadb')->table('attendance_export_requests')->where('id', $id)->value('state');
        }
        $reference = null;
        $outcome = $this->process($claim, microtime(true) + $seconds, $reference);

        return $outcome === 'retrying' ? 'queued' : $outcome;
    }

    /**
     * The short claim, holding only the request row. A direct claim takes a fresh request regardless of its grace time; the
     * worker takes a due queued request or one whose lease ran out, whose pending file is then abandoned. A stale request
     * that already used every attempt fails instead.
     *
     * @return array{request: object, token: string, key: string}|'failed'|null
     */
    private function claim(int $id, bool $direct): array|string|null
    {
        $token = bin2hex(random_bytes(32));
        $key = bin2hex(random_bytes(16));

        return DB::connection('mariadb')->transaction(function () use ($id, $direct, $token, $key): array|string|null {
            $database = DB::connection('mariadb');
            $request = $database->table('attendance_export_requests')->where('id', $id)->lockForUpdate()->first();
            $now = $this->now();
            $claimable = $request !== null && ($direct ? $request->state === 'queued' && (int) $request->attempts === 0
                : ($request->state === 'queued' && $request->available_at <= $now) || ($request->state === 'processing' && $request->lease_expires_at <= $now));
            if (! $claimable) {
                return null;
            }
            $this->abandon($id);
            if ((int) $request->attempts >= self::MAX_ATTEMPTS) {
                $this->fail($request, 'export_failed', $now, null);

                return 'failed';
            }
            $claim = ['state' => 'processing', 'attempts' => (int) $request->attempts + 1, 'claim_token_hash' => hash('sha256', $token), 'claim_file_key' => $key,
                'lease_expires_at' => $this->later($now, self::LEASE_SECONDS), 'updated_at' => $now];
            $database->table('attendance_export_requests')->where('id', $id)->update($claim);
            $database->table('attendance_export_files')->insert(['request_id' => $id, 'file_key' => $key, 'format' => $request->format, 'state' => 'pending', 'created_at' => $now]);

            return ['request' => (object) ($claim + (array) $request), 'token' => $token, 'key' => $key];
        }, 1);
    }

    /** One claimed attempt to its outcome: ready, retrying, failed, queued (handed back) or lost. */
    private function process(array $claim, ?float $deadline, ?string &$reference): string
    {
        ['request' => $request, 'token' => $token, 'key' => $key] = $claim;
        $snapshot = null;
        $output = null;
        $published = false;
        try {
            $snapshot = $this->snapshots->forRequest($request, $token, $key);
            if ($deadline !== null && microtime(true) > $deadline) {
                return $this->release($request, $token, 'handoff') ?? 'lost';
            }
            $meta = $this->snapshots->meta($snapshot);
            if ($request->format === 'pdf' && ! $this->pdfFits($meta['rows'])) {
                return $this->release($request, $token, 'too_large_for_pdf') ?? 'lost';
            }
            $output = $request->format === 'pdf' ? $this->pdf->render($snapshot, $request->locale, $key) : $this->xlsx->render($snapshot, $request->locale, $key);
            $this->files->discard($snapshot);
            $snapshot = null;
            clearstatcache(true, $output);
            $bytes = filesize($output);
            $sha256 = hash_file('sha256', $output);
            if ($bytes === false || $bytes < 1 || $sha256 === false) {
                throw new RuntimeException('The attendance export file could not be measured.');
            }
            $this->publish($request, $token, $key, $meta, $bytes, $sha256);
            $published = true;

            return 'ready';
        } catch (AttendanceExportClaimLost) {
            return 'lost';
        } catch (AuthorizationException) {
            // The requester is no longer active, or its role or department is no longer the one the request was made under.
            return $this->release($request, $token, 'access_changed') ?? 'lost';
        } catch (Throwable $error) {
            $reference ??= bin2hex(random_bytes(8));
            Log::warning('attendance_export_failed', ['exception' => $error::class, 'reference' => $reference]);

            return $this->release($request, $token, $error instanceof ValidationException ? 'export_failed' : 'retry', $reference) ?? 'lost';
        } finally {
            if (! $published) {
                $this->files->discard($snapshot ?? $this->files->path($key, 'jsonl'));
                $this->files->discard($output ?? $this->files->path($key, $request->format));
                $this->forget($key);
            }
        }
    }

    /**
     * Publication under the requester's current authority and this claim: the file row becomes the request's published file,
     * the request ready for seven days, with its audit event and the staff requester's notice, in one transaction.
     */
    private function publish(object $request, string $token, string $key, array $meta, int $bytes, string $sha256): void
    {
        $this->access->asExportRequest((int) $request->id, $token, function (object $viewer, object $row) use ($key, $meta, $bytes, $sha256): void {
            $database = DB::connection('mariadb');
            $now = $this->now();
            $published = $database->table('attendance_export_files')->where('request_id', $row->id)->where('file_key', $key)->where('state', 'pending')
                ->update(['state' => 'published', 'published' => 1, 'bytes' => $bytes, 'sha256' => $sha256, 'published_at' => $now]);
            if ($published !== 1 || $row->claim_file_key !== $key) {
                throw new LogicException('The attendance export attempt does not own its file.');
            }
            $database->table('attendance_export_requests')->where('id', $row->id)->update([
                'state' => 'ready', 'claim_token_hash' => null, 'claim_file_key' => null, 'lease_expires_at' => null, 'read_at_utc' => $meta['read_at_utc'],
                'row_count' => $meta['rows'], 'ready_at' => $now, 'expires_at' => $this->later($now, self::KEEP_SECONDS), 'updated_at' => $now,
            ]);
            $this->audit($row, 'attendance.export_ready', 'success', $now, null, ['format' => $row->format, 'rows' => $meta['rows']]);
            $this->notices->deliver($row, 'attendance_export_ready', $now);
        });
    }

    /**
     * Ends this claim if it still holds it: handed back unspent, queued for a later attempt, or failed. Returns the outcome,
     * or null when another attempt holds the request now.
     */
    private function release(object $request, string $token, string $mode, ?string $reference = null): ?string
    {
        return DB::connection('mariadb')->transaction(function () use ($request, $token, $mode, $reference): ?string {
            $database = DB::connection('mariadb');
            $row = $database->table('attendance_export_requests')->where('id', $request->id)->lockForUpdate()->first();
            if ($row->state !== 'processing' || ! hash_equals((string) $row->claim_token_hash, hash('sha256', $token))) {
                return null;
            }
            $now = $this->now();
            $this->abandon((int) $row->id);
            $retry = $mode === 'retry' && (int) $row->attempts < self::MAX_ATTEMPTS;
            if ($mode === 'handoff' || $retry) {
                $database->table('attendance_export_requests')->where('id', $row->id)->update([
                    'state' => 'queued', 'attempts' => $mode === 'handoff' ? (int) $row->attempts - 1 : (int) $row->attempts,
                    'claim_token_hash' => null, 'claim_file_key' => null, 'lease_expires_at' => null,
                    'available_at' => $mode === 'handoff' ? $now : $this->later($now, self::RETRY_SECONDS[(int) $row->attempts]), 'updated_at' => $now,
                ]);

                return $mode === 'handoff' ? 'queued' : 'retrying';
            }
            $this->fail($row, in_array($mode, ['access_changed', 'too_large_for_pdf'], true) ? $mode : 'export_failed', $now, $reference);

            return 'failed';
        }, 1);
    }

    /** Inside the caller's transaction holding the request: the visible failure, its audit event and the staff notice. */
    private function fail(object $request, string $code, string $now, ?string $reference): void
    {
        DB::connection('mariadb')->table('attendance_export_requests')->where('id', $request->id)->update([
            'state' => 'failed', 'claim_token_hash' => null, 'claim_file_key' => null, 'lease_expires_at' => null,
            'failure_code' => $code, 'finished_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit($request, 'attendance.export_failed', 'failure', $now, $reference, ['failure' => $code]);
        $this->notices->deliver($request, 'attendance_export_failed', $now);
    }

    /** Inside the caller's transaction: the request's unpublished attempt files are no longer anyone's. */
    private function abandon(int $requestId): void
    {
        DB::connection('mariadb')->table('attendance_export_files')->where('request_id', $requestId)->where('state', 'pending')->update(['state' => 'abandoned']);
    }

    /** After an abandoned attempt's files were removed: its row records when. */
    private function forget(string $key): void
    {
        DB::connection('mariadb')->table('attendance_export_files')->where('file_key', $key)->where('state', 'abandoned')->whereNull('deleted_at')
            ->update(['deleted_at' => $this->now()]);
    }

    /** Ready requests past their seven days: the request expires in a transaction, its exact bytes are removed after it. */
    private function expire(int $limit): int
    {
        $database = DB::connection('mariadb');
        $due = $database->table('attendance_export_requests')->where('state', 'ready')->where('expires_at', '<=', $this->now())
            ->orderBy('expires_at')->orderBy('id')->limit($limit)->pluck('id');
        $expired = 0;
        foreach ($due as $id) {
            $file = $database->transaction(function () use ($id): ?object {
                $database = DB::connection('mariadb');
                $row = $database->table('attendance_export_requests')->where('id', $id)->lockForUpdate()->first();
                $now = $this->now();
                if ($row->state !== 'ready' || $row->expires_at > $now) {
                    return null;
                }
                $database->table('attendance_export_requests')->where('id', $id)->update(['state' => 'expired', 'finished_at' => $now, 'updated_at' => $now]);
                $database->table('attendance_export_files')->where('request_id', $id)->where('state', 'published')->update(['state' => 'expired']);
                $this->audit($row, 'attendance.export_expired', 'success', $now, null, null);

                return $database->table('attendance_export_files')->where('request_id', $id)->where('state', 'expired')->first(['id', 'file_key', 'format']);
            }, 1);
            if ($file !== null) {
                $this->remove($file);
                $expired++;
            }
        }

        return $expired;
    }

    /** Abandoned and expired files whose bytes are still recorded as present, by their exact keys only. */
    private function sweep(int $limit): int
    {
        $files = DB::connection('mariadb')->table('attendance_export_files')->whereIn('state', ['abandoned', 'expired'])->whereNull('deleted_at')
            ->orderBy('id')->limit($limit)->get(['id', 'file_key', 'format']);
        foreach ($files as $file) {
            $this->remove($file);
        }

        return $files->count();
    }

    private function remove(object $file): void
    {
        $this->files->discard($this->files->path($file->file_key, 'jsonl'));
        $this->files->discard($this->files->path($file->file_key, $file->format));
        DB::connection('mariadb')->table('attendance_export_files')->where('id', $file->id)->whereIn('state', ['abandoned', 'expired'])->whereNull('deleted_at')
            ->update(['deleted_at' => $this->now()]);
    }

    private function pdfFits(int $rows): bool
    {
        $limit = trim((string) ini_get('memory_limit'));
        $bytes = match (true) {
            $limit === '-1' || $limit === '' => self::UNLIMITED_MEMORY,
            preg_match('/\A([0-9]+)([KMG]?)\z/i', $limit, $match) === 1 => (int) $match[1] * match (strtoupper($match[2])) {
                'K' => 1024, 'M' => 1048576, 'G' => 1073741824, default => 1
            },
            default => throw new RuntimeException('The PHP memory limit is not readable.'),
        };

        return self::PDF_BASE_BYTES + $rows * self::PDF_ROW_BYTES <= $bytes - memory_get_usage(true);
    }

    private function audit(object $request, string $event, string $result, string $now, ?string $reference, ?array $after): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'subject_type' => 'attendance_export_request', 'subject_id' => $request->id, 'department_id' => $request->requester_department_id,
            'after_json' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR), 'result' => $result, 'error_reference' => $reference, 'occurred_at' => $now,
        ]);
    }

    /**
     * Runs one step and returns its result, or null after counting and logging its failure.
     *
     * @param  array<string, mixed>  $counts
     */
    private function guarded(array &$counts, callable $step): mixed
    {
        try {
            return $step();
        } catch (Throwable $error) {
            $counts['errors']++;
            $counts['reference'] ??= bin2hex(random_bytes(8));
            Log::warning('attendance_export_worker_failed', ['exception' => $error::class, 'reference' => $counts['reference']]);

            return null;
        }
    }

    private function outside(): void
    {
        if (DB::connection('mariadb')->transactionLevel() > 0) {
            throw new LogicException('Attendance export work runs outside any transaction.');
        }
    }

    private function now(): string
    {
        return DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function later(string $now, int $seconds): string
    {
        return AttendanceIntervals::format(AttendanceIntervals::instant($now)->modify('+'.$seconds.' seconds'));
    }
}

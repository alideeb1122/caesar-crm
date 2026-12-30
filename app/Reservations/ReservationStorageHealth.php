<?php

namespace App\Reservations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RES-B2-30 storage health on one row of reservation_storage_state:
 * - Circuit: a B2 outage, quota refusal or failed write opens it for CIRCUIT_MINUTES. While open, requests skip B2 (uploads stay
 *   local, B2 downloads say "try again shortly"); the background offload probes it again once it has expired.
 * - Capacity: the bucket's bytes including every version, measured only in the background against reservations.b2.capacity_bytes.
 *   Levels at 70% (log), 85% (Owner warning) and 95% (new files stay local), each left only HYSTERESIS points below its threshold.
 * - Owner alerts: an incident when the fallback engages (circuit open or bucket full) and a recovery once it is healthy and the
 *   local backlog has drained, plus the 85% warning. Flags on the locked state row send each transition once. Alerts go only to
 *   active Owners' existing inbox and say nothing about keys, buckets, endpoints, errors or files.
 * Requests only read the row; nothing here ever scans storage on a request.
 */
final class ReservationStorageHealth
{
    public const KINDS = ['reservation_storage_incident', 'reservation_storage_warning', 'reservation_storage_recovered'];

    public const THRESHOLDS = [70, 85, 95];

    public const HYSTERESIS = 5;

    public const CIRCUIT_MINUTES = 15;

    private const FULL = 3;

    private const WARN = 2;

    public function enabled(): bool
    {
        return config('reservations.b2.enabled') === true;
    }

    /** New files may be written to B2 now: enabled, circuit closed and the bucket below the full level. */
    public function writable(): bool
    {
        $state = $this->state();

        return $this->enabled() && ($state === null || ((int) $state->capacity_level < self::FULL && ! $this->open($state)));
    }

    /** Existing B2 files may be read now: the circuit is closed. A full bucket still serves its files. */
    public function readable(): bool
    {
        $state = $this->state();

        return $state === null || ! $this->open($state);
    }

    /**
     * Whether $bytes more fit the local fallback: under the spool cap (files waiting for offload) and leaving the configured free
     * space on the disk. The cap is soft under concurrency: parallel uploads may pass the same check, at most 100 MB each.
     */
    public function localHasRoom(int $bytes): bool
    {
        $root = (string) config('filesystems.disks.'.TicketPendingUploads::DISK.'.root');
        $free = @disk_free_space(is_dir($root) ? $root : dirname($root));
        if ($free === false || $free - $bytes < (int) config('reservations.b2.local_reserve_bytes', 2147483648)) {
            return false;
        }
        $cap = (int) config('reservations.b2.local_cap_bytes', 5368709120);

        return $cap <= 0 || $this->backlogBytes() + $bytes <= $cap;
    }

    /** Opens the circuit after a B2 failure. Never throws: the caller is already handling the failure. */
    public function recordFailure(): void
    {
        try {
            $this->ensure();
            DB::connection('mariadb')->table('reservation_storage_state')->where('id', 1)->update([
                'circuit_open_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.self::CIRCUIT_MINUTES.' MINUTE'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        } catch (Throwable $error) {
            Log::warning('reservation_storage_state_unavailable', ['exception' => $error::class]);
        }
    }

    public function recordSuccess(): void
    {
        DB::connection('mariadb')->table('reservation_storage_state')->where('id', 1)->whereNotNull('circuit_open_until')
            ->update(['circuit_open_until' => null, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    /** Background only: measures the bucket when capacity is configured and the last measurement is older than measure_minutes. */
    public function measure(ReservationAttachmentStore $store): void
    {
        $capacity = (int) config('reservations.b2.capacity_bytes', 0);
        $this->ensure();
        $state = $this->state();
        // A timeout expiring is not proof of recovery. Probe even when there are no pending files.
        if ($this->open($state)) {
            return;
        }
        if ($state->circuit_open_until !== null) {
            try {
                $store->probe();
                $this->recordSuccess();
            } catch (Throwable) {
                $this->recordFailure();

                return;
            }
        }
        if ($capacity <= 0 || ($state->measured_at !== null && $state->measured_at > $state->measure_due)) {
            return;
        }
        try {
            $bytes = $store->bucketBytes();
        } catch (Throwable $error) {
            Log::warning('reservation_storage_measure_failed', ['exception' => $error::class]);
            $this->recordFailure();

            return;
        }
        $level = self::level((int) $state->capacity_level, $bytes * 100 / $capacity);
        if ($level !== (int) $state->capacity_level) {
            // 70% is a log line only; 85% and 95% also reach the Owner through evaluate().
            Log::info('reservation_storage_capacity_level', ['level' => $level, 'percent' => (int) floor($bytes * 100 / $capacity)]);
        }
        DB::connection('mariadb')->table('reservation_storage_state')->where('id', 1)->update([
            'capacity_level' => $level, 'usage_bytes' => $bytes, 'measured_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    /** The level for $percent from $current: rises at each threshold, falls only HYSTERESIS points below it. */
    public static function level(int $current, float $percent): int
    {
        $raw = count(array_filter(self::THRESHOLDS, fn (int $threshold): bool => $percent >= $threshold));
        if ($raw >= $current) {
            return $raw;
        }
        $level = $current;
        while ($level > $raw && $percent < self::THRESHOLDS[$level - 1] - self::HYSTERESIS) {
            $level--;
        }

        return $level;
    }

    /**
     * Background only, after an offload batch: sends at most one alert per transition under the locked state row.
     *
     * @return array{state: string, backlog: int}
     */
    public function evaluate(): array
    {
        $this->ensure();
        $database = DB::connection('mariadb');

        return $database->transaction(function () use ($database): array {
            $state = $database->table('reservation_storage_state')->where('id', 1)->lockForUpdate()
                ->first(['capacity_level', 'circuit_open_until', 'incident_open', 'warned', DB::raw('UTC_TIMESTAMP(6) AS checked_at')]);
            $backlog = $database->table('reservation_attachments')->whereNotNull('offload_pending_at')->count();
            $degraded = (int) $state->capacity_level >= self::FULL || $this->open($state);
            $changes = [];
            if ($degraded && ! $state->incident_open) {
                $this->alert('reservation_storage_incident', 'critical');
                $changes['incident_open'] = 1;
            } elseif (! $degraded && $state->incident_open && $backlog === 0) {
                $this->alert('reservation_storage_recovered', 'normal');
                $changes['incident_open'] = 0;
            }
            if ((int) $state->capacity_level >= self::WARN && ! $state->warned) {
                $this->alert('reservation_storage_warning', 'normal');
                $changes['warned'] = 1;
            } elseif ((int) $state->capacity_level < self::WARN && $state->warned) {
                $changes['warned'] = 0;
            }
            if ($changes !== []) {
                $database->table('reservation_storage_state')->where('id', 1)->update($changes + ['updated_at' => $state->checked_at]);
            }

            return ['state' => $degraded ? 'fallback' : ($backlog > 0 ? 'draining' : 'healthy'), 'backlog' => $backlog];
        });
    }

    /** One shared event and one inbox row per active Owner, in the Owner's language; the link is the Owner inbox itself. */
    private function alert(string $kind, string $priority): void
    {
        $database = DB::connection('mariadb');
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $event = (int) $database->table('notification_events')->insertGetId([
            'event_key' => 'reservation_storage:'.$kind.':'.bin2hex(random_bytes(8)), 'kind' => $kind, 'source_module' => 'reservations',
            'department_id' => null, 'state' => 'open', 'occurred_at' => $now,
        ]);
        $owners = $database->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')->where('u.status', 'active')
            ->where('r.key', 'owner')->orderBy('u.id')->get(['u.id', 'u.preferred_locale']);
        $name = substr($kind, strlen('reservation_storage_'));
        foreach ($owners as $owner) {
            $database->table('user_notifications')->insert([
                'notification_event_id' => $event, 'recipient_user_id' => $owner->id, 'title_key' => 'reservation_storage.'.$name.'_title',
                'safe_summary' => mb_substr(__('reservation_storage.'.$name.'_summary', [], $owner->preferred_locale === 'en' ? 'en' : 'ar'), 0, 255),
                'target_path' => route('owner.notifications.index', [], false), 'priority' => $priority, 'read_at' => null, 'created_at' => $now,
            ]);
        }
    }

    private function open(object $state): bool
    {
        return $state->circuit_open_until !== null && $state->circuit_open_until > $state->checked_at;
    }

    private function backlogBytes(): int
    {
        return (int) DB::connection('mariadb')->table('reservation_attachments')->whereNotNull('offload_pending_at')->sum('size_bytes');
    }

    private function state(): ?object
    {
        $minutes = max(1, (int) config('reservations.b2.measure_minutes', 60));

        return DB::connection('mariadb')->table('reservation_storage_state')->where('id', 1)->first([
            'capacity_level', 'measured_at', 'circuit_open_until', 'incident_open', 'warned', DB::raw('UTC_TIMESTAMP(6) AS checked_at'),
            DB::raw('UTC_TIMESTAMP(6) - INTERVAL '.$minutes.' MINUTE AS measure_due'),
        ]);
    }

    private function ensure(): void
    {
        DB::connection('mariadb')->statement('INSERT IGNORE INTO reservation_storage_state (id, updated_at) VALUES (1, UTC_TIMESTAMP(6))');
    }
}

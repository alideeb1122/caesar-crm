<?php

namespace App\Calendar;

use App\Identity\UserSessionRows;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** CAL1 creates an appointment and its first immutable revision atomically; no attendance or mail side effect. */
final class CalendarEvents
{
    private const COMMAND = 'calendar_event.create';

    public function __construct(
        private readonly CalendarAccess $access,
        private readonly CalendarInput $input,
        private readonly UserSessionRows $digests,
    ) {}

    public function createForStaff(Session $session, string $key, array $input): array
    {
        return $this->access->asStaff($session, fn (object $viewer): array => $this->create($viewer, $key, $input));
    }

    public function createForOwner(Session $session, string $key, array $input): array
    {
        return $this->access->asOwner($session, fn (object $viewer): array => $this->create($viewer, $key, $input));
    }

    private function create(object $viewer, string $key, array $input): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('calendar.idempotency_invalid')]]);
        }
        $draft = $this->input->normalize($input);
        $this->access->publish($viewer, $draft);
        $hash = $this->digests->digest('caesar:command:'.self::COMMAND.':v1', json_encode($draft, JSON_THROW_ON_ERROR));
        $prior = $this->prior($viewer, $key, $hash);
        if ($prior !== null) {
            return $prior;
        }
        $this->requireAudience($viewer, $draft);

        return $this->save($viewer, $draft, ['key' => $key, 'hash' => $hash]);
    }

    private function prior(object $viewer, string $key, string $hash): ?array
    {
        $database = DB::connection('mariadb');
        $command = $database->table('command_attempts')->where('actor_user_id', $viewer->id)->where('command_type', self::COMMAND)
            ->where('scope_key', 'new')->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($command === null) {
            return null;
        }
        if (! hash_equals($command->payload_hash, $hash) || $command->state !== 'completed') {
            throw ValidationException::withMessages(['idempotency_key' => [__('calendar.idempotency_conflict')]]);
        }
        $event = $database->table('calendar_events')->where('creation_command_id', $command->id)->first(['id', 'creator_user_id']);
        if ($event === null || (int) $event->id !== (int) $command->result_id || (int) $event->creator_user_id !== $viewer->id
            || $command->result_kind !== 'calendar_event') {
            throw new RuntimeException('Calendar command result is inconsistent.');
        }

        return ['id' => (int) $event->id, 'version' => 1, 'replayed' => true];
    }

    private function requireAudience(object $viewer, array $draft): void
    {
        $database = DB::connection('mariadb');
        $departments = $database->table('departments')->whereIn('id', $draft['department_ids'])->where('status', 'active')
            ->orderBy('id')->sharedLock()->get(['id']);
        if ($departments->count() !== count($draft['department_ids'])) {
            throw ValidationException::withMessages(['department_ids' => [__('calendar.audience_unavailable')]]);
        }
        $users = $database->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')
            ->leftJoin('departments as d', 'd.id', '=', 'u.current_department_id')
            ->whereIn('u.id', $draft['user_ids'])->where('u.status', 'active')->where('r.is_system', 1)
            ->where(fn ($eligible) => $eligible->where('r.key', 'owner')->orWhere(fn ($staff) => $staff->where('d.status', 'active')
                ->whereIn('r.key', ['employee', 'department_head', 'hr'])))
            ->when($viewer->role === 'department_head', fn ($query) => $query->where('u.current_department_id', $viewer->department_id))
            ->orderBy('u.id')->sharedLock()->get(['u.id']);
        if ($users->count() !== count($draft['user_ids'])) {
            throw ValidationException::withMessages(['user_ids' => [__('calendar.audience_unavailable')]]);
        }
    }

    private function save(object $viewer, array $draft, array $identity): array
    {
        $database = DB::connection('mariadb');
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $commandId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $viewer->id, 'command_type' => self::COMMAND, 'scope_key' => 'new',
            'idempotency_key' => $identity['key'], 'payload_hash' => $identity['hash'], 'state' => 'processing', 'created_at' => $now,
        ]);
        $eventId = (int) $database->table('calendar_events')->insertGetId(array_diff_key($draft, ['department_ids' => true, 'user_ids' => true]) + [
            'creator_user_id' => $viewer->id, 'creator_role' => $viewer->role,
            'owner_department_id' => $viewer->role === 'department_head' ? $viewer->department_id : null,
            'status' => 'active', 'version' => 1, 'creation_command_id' => $commandId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->saveAudience($eventId, $draft);
        $database->table('calendar_event_revisions')->insert([
            'event_id' => $eventId, 'version' => 1, 'action' => 'created', 'actor_user_id' => $viewer->id,
            'command_attempt_id' => $commandId, 'snapshot_json' => json_encode($draft, JSON_THROW_ON_ERROR), 'occurred_at' => $now,
        ]);
        $database->table('audit_events')->insert([
            'event_type' => 'calendar_event.created', 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
            'actor_department_id' => $viewer->department_id, 'department_id' => $viewer->department_id,
            'subject_type' => 'calendar_event', 'subject_id' => $eventId,
            'after_json' => json_encode(['version' => 1, 'audience' => $draft['audience'], 'label' => $draft['label']], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
        $database->table('command_attempts')->where('id', $commandId)->update([
            'state' => 'completed', 'result_kind' => 'calendar_event', 'result_id' => $eventId, 'completed_at' => $now,
        ]);

        return ['id' => $eventId, 'version' => 1, 'replayed' => false];
    }

    private function saveAudience(int $eventId, array $draft): void
    {
        foreach (['department_ids' => ['calendar_event_departments', 'department_id'], 'user_ids' => ['calendar_event_users', 'user_id']] as $field => [$table, $column]) {
            if ($draft[$field] !== []) {
                DB::connection('mariadb')->table($table)->insert(array_map(fn (int $targetId): array => ['event_id' => $eventId, $column => $targetId], $draft[$field]));
            }
        }
    }
}

<?php

namespace App\Calendar;

use App\Calendar\GoogleMeet\GoogleMeetConnections;
use App\Calendar\GoogleMeet\GoogleMeetLinks;
use App\Identity\UserSessionRows;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** CAL1 creates an appointment, its first immutable revision and its CAL2a notices atomically; no attendance or mail side effect. */
final class CalendarEvents
{
    private const COMMAND = 'calendar_event.create';

    public function __construct(
        private readonly CalendarAccess $access,
        private readonly CalendarInput $input,
        private readonly CalendarAudience $audience,
        private readonly UserSessionRows $digests,
        private readonly CalendarNotifications $notifications,
        private readonly GoogleMeetLinks $meets,
        private readonly GoogleMeetConnections $meetConnection,
    ) {}

    public function createForStaff(Session $session, string $key, array $input): array
    {
        return $this->access->asStaff($session, fn (object $viewer): array => $this->create($viewer, $key, $input));
    }

    public function createForOwner(Session $session, string $key, array $input, bool $directJoin = false): array
    {
        return $this->access->asOwner($session, fn (object $viewer): array => $this->create($viewer, $key, $input, $directJoin));
    }

    private function create(object $viewer, string $key, array $input, bool $directJoin = false): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('calendar.idempotency_invalid')]]);
        }
        $draft = $this->input->normalize($input);
        $this->access->publish($viewer, $draft);
        if ($directJoin) {
            $draft['direct_join'] = true;
        }
        $hash = $this->digests->digest('caesar:command:'.self::COMMAND.':v1', json_encode($draft, JSON_THROW_ON_ERROR));
        $prior = $this->prior($viewer, $key, $hash);
        if ($prior !== null) {
            return $prior;
        }
        if ($directJoin && ($draft['label'] !== GoogleMeetLinks::LABEL || ! $this->meetConnection->supportsDirectJoin())) {
            throw ValidationException::withMessages(['direct_join' => [__('google_meet.direct_join_unavailable')]]);
        }
        $this->audience->requireAudience($viewer, $draft);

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

    private function save(object $viewer, array $draft, array $identity): array
    {
        $database = DB::connection('mariadb');
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $commandId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $viewer->id, 'command_type' => self::COMMAND, 'scope_key' => 'new',
            'idempotency_key' => $identity['key'], 'payload_hash' => $identity['hash'], 'state' => 'processing', 'created_at' => $now,
        ]);
        $eventId = (int) $database->table('calendar_events')->insertGetId(array_diff_key($draft, ['department_ids' => true, 'user_ids' => true, 'direct_join' => true]) + [
            'creator_user_id' => $viewer->id, 'creator_role' => $viewer->role,
            'owner_department_id' => $viewer->role === 'department_head' ? $viewer->department_id : null,
            'audience_department_id' => $viewer->role === 'department_head' ? $viewer->department_id : null,
            'status' => 'active', 'version' => 1, 'creation_command_id' => $commandId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audience->saveAudience($eventId, $draft);
        $revisionId = (int) $database->table('calendar_event_revisions')->insertGetId([
            'event_id' => $eventId, 'version' => 1, 'action' => 'created', 'actor_user_id' => $viewer->id,
            'command_attempt_id' => $commandId, 'snapshot_json' => json_encode($draft + [
                'audience_department_id' => $viewer->role === 'department_head' ? $viewer->department_id : null,
            ], JSON_THROW_ON_ERROR), 'occurred_at' => $now,
        ]);
        $database->table('audit_events')->insert([
            'event_type' => 'calendar_event.created', 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
            'actor_department_id' => $viewer->department_id, 'department_id' => $viewer->department_id,
            'subject_type' => 'calendar_event', 'subject_id' => $eventId,
            'after_json' => json_encode(['version' => 1, 'audience' => $draft['audience'], 'label' => $draft['label'],
                'audience_department_id' => $viewer->role === 'department_head' ? $viewer->department_id : null,
            ], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
        // A meeting only notes its pending Google link here; Google is called after the commit (GoogleMeetSync).
        $this->meets->record($eventId, $draft['label'], 1, $now, $draft['direct_join'] ?? false);
        $this->notifications->record($revisionId, 'created', $viewer->id, $this->audience->recipients($eventId), [], $now);
        $database->table('command_attempts')->where('id', $commandId)->update([
            'state' => 'completed', 'result_kind' => 'calendar_event', 'result_id' => $eventId, 'completed_at' => $now,
        ]);

        return ['id' => $eventId, 'version' => 1, 'replayed' => false];
    }
}

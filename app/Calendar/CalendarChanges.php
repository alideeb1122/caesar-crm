<?php

namespace App\Calendar;

use App\Calendar\GoogleMeet\GoogleMeetLinks;
use App\Identity\UserSessionRows;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * CAL1b (D-265/D-266) edits and cancellations under the current management rights of CalendarAccess::manage. Each accepted
 * change appends one immutable full-content revision, an audit record and its replay ledger row atomically. A cancelled
 * event keeps its content, recipients and boundary as history; it is never deleted or edited again. CAL2a notices for the
 * revision are written in the same transaction (CalendarNotifications); no mail, outbox or attendance effect.
 *
 * A prepared change is array{viewer: object, event: object (locked row), action: 'updated'|'cancelled', key: string,
 * hash: string, expected: int, reason: ?string (human, trimmed), draft: ?array (normalized CalendarInput, update only),
 * boundary: ?int (audience_department_id after the change; added once the change is accepted)}.
 */
final class CalendarChanges
{
    /** Stored when a publisher gives no reason: a server fact the revision CHECK requires, never a user-entered justification. */
    private const SYSTEM_REASONS = ['updated' => 'publisher_updated', 'cancelled' => 'publisher_cancelled'];

    private const COMMANDS = ['updated' => 'calendar_event.update', 'cancelled' => 'calendar_event.cancel'];

    private const REASON_MAX = 1000;

    /** One line of human text: joiners stay valid as in CalendarInput; other controls, bidi and separators are refused. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}]/u';

    public function __construct(
        private readonly CalendarAccess $access,
        private readonly CalendarInput $input,
        private readonly CalendarAudience $audience,
        private readonly UserSessionRows $digests,
        private readonly CalendarNotifications $notifications,
        private readonly GoogleMeetLinks $meets,
    ) {}

    /** $command: idempotency_key, expected_version, event (the full CalendarInput payload) and an optional reason. */
    public function updateForStaff(Session $session, int $id, array $command): array
    {
        return $this->access->asStaff($session, fn (object $viewer): array => $this->change($viewer, $id, 'updated', $command));
    }

    /** The Owner's reason is required, even for the Owner's own events. */
    public function updateForOwner(Session $session, int $id, array $command): array
    {
        return $this->access->asOwner($session, fn (object $viewer): array => $this->change($viewer, $id, 'updated', $command));
    }

    /** $command: idempotency_key, expected_version and an optional reason. */
    public function cancelForStaff(Session $session, int $id, array $command): array
    {
        return $this->access->asStaff($session, fn (object $viewer): array => $this->change($viewer, $id, 'cancelled', $command));
    }

    public function cancelForOwner(Session $session, int $id, array $command): array
    {
        return $this->access->asOwner($session, fn (object $viewer): array => $this->change($viewer, $id, 'cancelled', $command));
    }

    private function change(object $viewer, int $id, string $action, array $command): array
    {
        [$key, $expected, $reason, $draft] = $this->command($viewer, $action, $command);
        // Missing and out-of-scope events look the same; another author's hidden event is never revealed.
        $event = $this->access->visible(DB::connection('mariadb')->table('calendar_events'), $viewer)->where('id', $id)->lockForUpdate()->first();
        if ($event === null) {
            throw ValidationException::withMessages(['event' => [__('calendar.not_found')]]);
        }
        // Current rights first, so a replay never re-exposes a result to someone who lost control.
        $this->access->manage($viewer, $event);
        if ($draft !== null) {
            $this->access->publish($viewer, $draft);
        }
        $hash = $this->digests->digest('caesar:command:'.self::COMMANDS[$action].':v1', json_encode([
            'expected_version' => $expected, 'event' => $draft, 'reason' => $reason, 'reason_source' => $reason === null ? 'system' : 'human',
        ], JSON_THROW_ON_ERROR));
        $change = ['viewer' => $viewer, 'event' => $event, 'action' => $action, 'key' => $key, 'hash' => $hash, 'expected' => $expected,
            'reason' => $reason, 'draft' => $draft];
        $prior = $this->prior($change);
        if ($prior !== null) {
            return $prior;
        }
        if ($event->status !== 'active') {
            throw ValidationException::withMessages(['event' => [__('calendar.cancelled')]]);
        }
        if ((int) $event->version !== $expected) {
            throw ValidationException::withMessages(['expected_version' => [__('calendar.version_conflict')]]);
        }
        if ($draft !== null) {
            $this->audience->requireAudience($viewer, $draft);
        }
        $boundary = $draft === null ? $event->audience_department_id : $this->audience->boundary($event, $draft);

        return $this->save($change + ['boundary' => $boundary === null ? null : (int) $boundary]);
    }

    /** @return array{0: string, 1: int, 2: ?string, 3: ?array} key, expected version, human reason, normalized draft */
    private function command(object $viewer, string $action, array $command): array
    {
        $errors = [];
        $fields = $action === 'updated' ? ['idempotency_key', 'expected_version', 'reason', 'event'] : ['idempotency_key', 'expected_version', 'reason'];
        foreach (array_keys($command) as $field) {
            if (! in_array($field, $fields, true)) {
                $errors[(string) $field][] = __('calendar.unknown_field');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $key = $command['idempotency_key'] ?? null;
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            $errors['idempotency_key'][] = __('calendar.idempotency_invalid');
        }
        $expected = $this->version($command['expected_version'] ?? null);
        if ($expected === null) {
            $errors['expected_version'][] = __('calendar.version_invalid');
        }
        $reason = $this->reason($command['reason'] ?? null, $viewer->role === 'owner', $errors);
        if ($action === 'updated' && ! is_array($command['event'] ?? null)) {
            $errors['event'][] = __('calendar.required');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$key, $expected, $reason, $action === 'updated' ? $this->input->normalize($command['event']) : null];
    }

    /** A positive integer or canonical decimal string below PHP_INT_MAX, so the next version cannot overflow. */
    private function version(mixed $value): ?int
    {
        $last = (string) (PHP_INT_MAX - 1);
        if (is_int($value)) {
            return $value >= 1 && $value <= PHP_INT_MAX - 1 ? $value : null;
        }
        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1
            || (strlen($value) === strlen($last) && strcmp($value, $last) > 0)) {
            return null;
        }

        return (int) $value;
    }

    /** Trimmed human reason or null; the Owner must give one. Nothing is truncated. */
    private function reason(mixed $value, bool $required, array &$errors): ?string
    {
        if ($value !== null && (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match(self::UNSAFE, $value) !== 0)) {
            $errors['reason'][] = __('calendar.invalid');

            return null;
        }
        $clean = $value === null ? '' : trim(preg_replace('/\p{Zs}+/u', ' ', $value), ' ');
        if ($clean === '') {
            if ($required) {
                $errors['reason'][] = __('calendar.reason_required');
            }

            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > self::REASON_MAX) {
            $errors['reason'][] = __('calendar.too_long', ['max' => self::REASON_MAX]);

            return null;
        }

        return $clean;
    }

    /** The same key and payload return the original revision, even after later changes; only a consistent ledger row counts. */
    private function prior(array $change): ?array
    {
        $database = DB::connection('mariadb');
        $id = (int) $change['event']->id;
        $command = $database->table('command_attempts')->where('actor_user_id', $change['viewer']->id)->where('command_type', self::COMMANDS[$change['action']])
            ->where('scope_key', 'event:'.$id)->where('idempotency_key', $change['key'])->lockForUpdate()->first();
        if ($command === null) {
            return null;
        }
        if (! hash_equals($command->payload_hash, $change['hash']) || $command->state !== 'completed') {
            throw ValidationException::withMessages(['idempotency_key' => [__('calendar.idempotency_conflict')]]);
        }
        $revision = $command->result_kind === 'calendar_event_revision'
            ? $database->table('calendar_event_revisions')->where('id', $command->result_id)->first()
            : null;
        if ($revision === null || (int) $revision->command_attempt_id !== (int) $command->id || (int) $revision->actor_user_id !== $change['viewer']->id
            || $revision->action !== $change['action'] || (int) $revision->event_id !== $id || (int) $revision->version !== $change['expected'] + 1) {
            throw new RuntimeException('Calendar command result is inconsistent.');
        }

        return ['id' => $id, 'revision_id' => (int) $revision->id, 'version' => (int) $revision->version, 'replayed' => true];
    }

    private function save(array $change): array
    {
        $database = DB::connection('mariadb');
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $commandId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $change['viewer']->id, 'command_type' => self::COMMANDS[$change['action']], 'scope_key' => 'event:'.$change['event']->id,
            'idempotency_key' => $change['key'], 'payload_hash' => $change['hash'], 'state' => 'processing', 'created_at' => $now,
        ]);
        // The previous audience is read before writeCurrentEvent replaces it, so recipients who fall out can be told generically.
        $previous = $this->audience->recipients((int) $change['event']->id);
        $snapshot = $this->writeCurrentEvent($change, $now);
        $revisionId = $this->appendRevision($change, $commandId, $snapshot, $now);
        $this->recordAudit($change, $now);
        // The same Google event follows the new version (schedule, title or cancellation) after the commit.
        $this->meets->record((int) $change['event']->id, $change['draft']['label'] ?? $change['event']->label, $change['expected'] + 1, $now, $change['draft']['external_guests'] ?? null);
        $this->notifications->record($revisionId, $change['action'], $change['viewer']->id, $this->audience->recipients((int) $change['event']->id), $previous, $now);
        $database->table('command_attempts')->where('id', $commandId)->update([
            'state' => 'completed', 'result_kind' => 'calendar_event_revision', 'result_id' => $revisionId, 'completed_at' => $now,
        ]);

        return ['id' => (int) $change['event']->id, 'revision_id' => $revisionId, 'version' => $change['expected'] + 1, 'replayed' => false];
    }

    /** Applies the change to the current row and returns the full-content snapshot of the new version. */
    private function writeCurrentEvent(array $change, string $now): string
    {
        $database = DB::connection('mariadb');
        $id = (int) $change['event']->id;
        $version = $change['expected'] + 1;
        if ($change['draft'] === null) {
            // A cancellation keeps the content, recipients and boundary; its revision repeats the last full snapshot.
            $database->table('calendar_events')->where('id', $id)->update([
                'status' => 'cancelled', 'version' => $version, 'cancelled_by_user_id' => $change['viewer']->id, 'cancelled_at' => $now,
                'cancel_reason' => $this->storedReason($change), 'updated_at' => $now,
            ]);

            return $database->table('calendar_event_revisions')->where('event_id', $id)->where('version', $change['expected'])->value('snapshot_json')
                ?? throw new RuntimeException('Calendar revision history is inconsistent.');
        }
        $database->table('calendar_events')->where('id', $id)->update(array_diff_key($change['draft'], ['external_guests' => true, 'department_ids' => true, 'user_ids' => true])
            + ['audience_department_id' => $change['boundary'], 'version' => $version, 'updated_at' => $now]);
        $this->audience->saveAudience($id, $change['draft']);

        return json_encode(array_diff_key($change['draft'], ['external_guests' => true]) + ['audience_department_id' => $change['boundary']], JSON_THROW_ON_ERROR);
    }

    private function appendRevision(array $change, int $commandId, string $snapshot, string $now): int
    {
        return (int) DB::connection('mariadb')->table('calendar_event_revisions')->insertGetId([
            'event_id' => $change['event']->id, 'version' => $change['expected'] + 1, 'action' => $change['action'],
            'actor_user_id' => $change['viewer']->id, 'command_attempt_id' => $commandId, 'snapshot_json' => $snapshot,
            'reason' => $this->storedReason($change), 'occurred_at' => $now,
        ]);
    }

    /** Allowlisted metadata only: no title, description, link or recipient IDs. */
    private function recordAudit(array $change, string $now): void
    {
        $viewer = $change['viewer'];
        $event = $change['event'];
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => 'calendar_event.'.$change['action'], 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
            'actor_department_id' => $viewer->department_id, 'department_id' => $viewer->department_id,
            'subject_type' => 'calendar_event', 'subject_id' => $event->id, 'reason' => $this->storedReason($change),
            'before_json' => json_encode(['version' => (int) $event->version, 'audience' => $event->audience, 'label' => $event->label,
                'audience_department_id' => $event->audience_department_id === null ? null : (int) $event->audience_department_id], JSON_THROW_ON_ERROR),
            'after_json' => json_encode(['version' => $change['expected'] + 1, 'audience' => $change['draft']['audience'] ?? $event->audience,
                'label' => $change['draft']['label'] ?? $event->label, 'audience_department_id' => $change['boundary'],
                'reason_source' => $change['reason'] === null ? 'system' : 'human'], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function storedReason(array $change): string
    {
        return $change['reason'] ?? self::SYSTEM_REASONS[$change['action']];
    }
}

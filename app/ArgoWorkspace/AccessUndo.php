<?php

namespace App\ArgoWorkspace;

use App\Identity\OwnerSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ARGO-SPACE-1: the Owner's guarded undo of one recorded change. Only the latest change of its subject can be undone,
 * only once, and only while the subject is still exactly as that change left it; an undo is itself recorded and is not
 * undone in turn. Undoing a creation archives or revokes the subject; any other undo writes the earlier state back through
 * the same writer and rules as a normal save, so an undo can never restore something the rules now refuse.
 */
final class AccessUndo
{
    public function __construct(
        private readonly OwnerSessions $owners,
        private readonly AccessPlaces $places,
        private readonly AccessRoles $roles,
        private readonly AccessGrants $grants,
    ) {}

    /** Whether the change row (from AccessLog::page) shows an undo button; AccessUndo::undo checks again under locks. */
    public static function offered(object $change, array $latest): bool
    {
        return $change->action !== 'undone' && $change->undone_by_change_id === null && ($latest[$change->subject_type.':'.$change->subject_id] ?? null) === (int) $change->id;
    }

    /** @return array<string, int> the latest change id per "subject:id" among $changes' subjects */
    public static function latest(array $changes): array
    {
        $latest = [];
        foreach (collect($changes)->groupBy('subject_type') as $subject => $rows) {
            foreach (DB::connection('mariadb')->table('argo_access_changes')->where('subject_type', $subject)->whereIn('subject_id', $rows->pluck('subject_id')->unique())
                ->groupBy('subject_id')->selectRaw('subject_id, MAX(id) AS latest')->pluck('latest', 'subject_id') as $id => $max) {
                $latest[$subject.':'.$id] = (int) $max;
            }
        }

        return $latest;
    }

    public function undo(Session $session, int $changeId): void
    {
        $this->owners->transactionAsCurrent($session, function (object $owner) use ($changeId): void {
            $database = DB::connection('mariadb');
            $change = $database->table('argo_access_changes')->where('id', $changeId)->lockForUpdate()->first() ?? abort(404);
            $table = AccessLog::SUBJECTS[$change->subject_type];
            $row = AccessRows::lock($table, (int) $change->subject_id);
            $latest = (int) $database->table('argo_access_changes')->where('subject_type', $change->subject_type)->where('subject_id', $change->subject_id)->max('id');
            $after = json_decode($change->after_state, true);
            // A status override can be written first. Object key order has no meaning in the snapshot.
            $current = $this->state($change->subject_type, $row);
            if (! is_array($after)) {
                throw ValidationException::withMessages(['undo' => __('argo_workspace.history.undo_stale')]);
            }
            ksort($after);
            ksort($current);
            if ($change->action === 'undone' || $change->undone_by_change_id !== null || $latest !== (int) $change->id || $current !== $after) {
                throw ValidationException::withMessages(['undo' => __('argo_workspace.history.undo_stale')]);
            }
            $before = $change->before_state === null ? null : json_decode($change->before_state, true);
            $target = $before ?? ['status' => $change->subject_type === 'grant' ? 'revoked' : 'archived'] + $after;
            $id = (int) $change->subject_id;
            $actor = (int) $owner->id;
            match ($change->subject_type) {
                'branch', 'team' => $this->places->apply($actor, $change->subject_type, $id, $target, 'undone', $changeId),
                'role' => $this->roles->apply($actor, $id, $target, 'undone', null, $changeId),
                'grant' => $this->grants->apply($actor, $id, $target, 'undone', null, $changeId),
            };
        });
    }

    private function state(string $subject, object $row): array
    {
        return match ($subject) {
            'branch', 'team' => $this->places->state($subject, $row),
            'role' => $this->roles->state($row),
            'grant' => $this->grants->state($row),
        };
    }
}

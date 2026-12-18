<?php

namespace App\ArgoWorkspace;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * ARGO-SPACE-1: the Owner's Argo access history. Every write records who changed which subject, when, why, and its state
 * before and after, so that a guarded undo can tell whether anything changed since. Called inside the writer's transaction.
 */
final class AccessLog
{
    public const SUBJECTS = ['branch' => 'argo_branches', 'team' => 'argo_teams', 'role' => 'argo_roles', 'grant' => 'argo_grants'];

    /** @param array<string, mixed>|null $before */
    public function record(int $actorId, string $subject, int $subjectId, string $action, ?array $before, array $after, ?string $reason, ?int $undoes = null): int
    {
        $database = $this->database();
        $id = (int) $database->table('argo_access_changes')->insertGetId([
            'actor_user_id' => $actorId, 'subject_type' => $subject, 'subject_id' => $subjectId, 'action' => $action,
            'before_state' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => $reason, 'undoes_change_id' => $undoes, 'created_at' => self::now(),
        ]);
        if ($undoes !== null) {
            $database->table('argo_access_changes')->where('id', $undoes)->update(['undone_by_change_id' => $id]);
        }

        return $id;
    }

    /**
     * Newest first, with the actor's names and each subject's current label for display.
     *
     * @return array{rows: list<object>, page: int, more: bool}
     */
    public function page(int $page, int $perPage = 30, ?string $subject = null, ?int $subjectId = null): array
    {
        $query = $this->database()->table('argo_access_changes as c')->join('users as u', 'u.id', '=', 'c.actor_user_id')
            ->when($subject !== null, fn ($q) => $q->where('c.subject_type', $subject)->where('c.subject_id', $subjectId))
            ->orderByDesc('c.id')->offset(($page - 1) * $perPage)->limit($perPage + 1)
            ->get(['c.*', 'u.display_name_ar as actor_name_ar', 'u.display_name_en as actor_name_en']);

        return ['rows' => $query->take($perPage)->map(function (object $row): object {
            $row->before = $row->before_state === null ? null : json_decode($row->before_state, true);
            $row->after = json_decode($row->after_state, true);

            return $row;
        })->all(), 'page' => $page, 'more' => $query->count() > $perPage];
    }

    public static function now(): string
    {
        return DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}

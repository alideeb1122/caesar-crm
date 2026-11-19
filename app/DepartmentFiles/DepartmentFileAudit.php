<?php

namespace App\DepartmentFiles;

use Illuminate\Support\Facades\DB;

/** One audit_events row per administrative file action, inside the caller's transaction. Never stores keys, paths or bytes. */
final class DepartmentFileAudit
{
    public const SUBJECT = 'department_file';

    public static function record(?object $actor, string $event, int $fileId, int $departmentId, array $after, string $now): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => 'department_file.'.$event, 'actor_user_id' => $actor?->id, 'actor_role_id' => $actor?->role_id,
            'actor_department_id' => $actor?->department_id, 'subject_type' => self::SUBJECT, 'subject_id' => $fileId, 'department_id' => $departmentId,
            'after_json' => json_encode($after === [] ? (object) [] : $after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}

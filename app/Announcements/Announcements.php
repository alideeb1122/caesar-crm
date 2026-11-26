<?php

namespace App\Announcements;

use App\Identity\UserSessionRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ADMIN-ANNOUNCEMENTS first slice: publish, read and withdraw. Every read and command runs through AnnouncementAccess in the
 * locked session transaction of its area ('staff' or 'owner'). Publication saves the announcement, its recipient snapshot,
 * one inbox notice per recipient, the audit row and the idempotent command together. Opening the announcement itself is
 * the only thing that sets opened_at (once, first time kept); reading or bulk-reading the notice never does. Withdrawal is
 * a state change with actor, time and reason, never a delete: recipients lose the list entry and the detail at once, and
 * get one withdrawal notice. Corrections, attachments, persistent audiences and Push are not part of this slice.
 */
final class Announcements
{
    public const PER_PAGE = 25;

    public const RECIPIENTS_PER_PAGE = 50;

    public const KINDS = ['announcement_published', 'announcement_withdrawn'];

    private const COMMAND = 'announcement.publish';

    private const CHUNK = 500;

    public function __construct(
        private readonly AnnouncementAccess $access,
        private readonly UserSessionRows $digests,
    ) {}

    /**
     * The received list (every staff role) or the managed list (publishers; always for the Owner), newest first.
     *
     * @return array{viewer: object, view: string, items: LengthAwarePaginator, departments: list<object>}
     */
    public function index(string $area, Session $session, string $view, int $page): array
    {
        return $this->as($area, $session, function (object $viewer) use ($view, $page): array {
            $view = $viewer->role === 'owner' ? 'published' : ($view === 'published' && AnnouncementAccess::publishes($viewer) ? 'published' : 'received');
            $items = $view === 'received'
                ? $this->access->received($this->database()->table('announcements as a'), $viewer)
                    ->join('users as c', 'c.id', '=', 'a.creator_user_id')
                    ->orderByDesc('a.published_at')->orderByDesc('a.id')
                    ->paginate(self::PER_PAGE, ['a.id', 'a.title', 'a.audience', 'a.creator_role', 'a.published_at', 'r.opened_at',
                        'c.display_name_ar as creator_name_ar', 'c.display_name_en as creator_name_en'], 'page', $page)
                : $this->withCounts($this->access->managed($this->database()->table('announcements as a'), $viewer)
                    ->join('users as c', 'c.id', '=', 'a.creator_user_id')->leftJoin('departments as d', 'd.id', '=', 'a.audience_department_id'))
                    ->orderByDesc('a.published_at')->orderByDesc('a.id')
                    ->paginate(self::PER_PAGE, ['*'], 'page', $page);

            return ['viewer' => $viewer, 'view' => $view, 'items' => $items, 'departments' => $this->departments($viewer)];
        });
    }

    /** Publishes one announcement; a repeated submission of the same form returns the first announcement's id. */
    public function publish(string $area, Session $session, mixed $key, array $input): int
    {
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['form' => __('announcements.resubmit')]);
        }
        $data = Validator::make($input, [
            'title' => ['required', 'string', 'max:190'], 'body' => ['required', 'string', 'max:5000'],
            'audience' => ['nullable', 'string', 'in:company,department'], 'department_id' => ['nullable', 'integer', 'min:1'],
        ], [], [
            'title' => __('announcements.field_title'), 'body' => __('announcements.field_body'),
            'audience' => __('announcements.field_audience'), 'department_id' => __('announcements.field_department'),
        ])->validate();
        $title = $this->clean($data['title'], 'title', 'announcements.field_title', false);
        $body = $this->clean($data['body'], 'body', 'announcements.field_body', true);

        return $this->as($area, $session, function (object $viewer) use ($key, $data, $title, $body): int {
            if (! AnnouncementAccess::publishes($viewer)) {
                throw new AuthorizationException(__('announcements.forbidden'));
            }
            [$audience, $departmentId] = $this->access->audience($viewer, $data['audience'] ?? null,
                isset($data['department_id']) ? (int) $data['department_id'] : null);
            $hash = $this->digests->digest('caesar:command:'.self::COMMAND.':v1', json_encode([$title, $body, $audience, $departmentId], JSON_THROW_ON_ERROR));
            $database = $this->database();
            $prior = $database->table('command_attempts')->where('actor_user_id', $viewer->id)->where('command_type', self::COMMAND)
                ->where('scope_key', 'new')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $hash) || $prior->state !== 'completed' || $prior->result_kind !== 'announcement') {
                    throw ValidationException::withMessages(['form' => __('announcements.resubmit')]);
                }

                return (int) $prior->result_id;
            }
            $recipients = $this->audienceMembers($departmentId, $viewer->id);
            if ($recipients->isEmpty()) {
                throw ValidationException::withMessages(['audience' => __('announcements.no_recipients')]);
            }
            $now = $this->now();
            $commandId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $viewer->id, 'command_type' => self::COMMAND, 'scope_key' => 'new',
                'idempotency_key' => $key, 'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            $id = (int) $database->table('announcements')->insertGetId([
                'creator_user_id' => $viewer->id, 'creator_role' => $viewer->role, 'creator_department_id' => $viewer->department_id,
                'audience' => $audience, 'audience_department_id' => $departmentId, 'title' => $title, 'body' => $body, 'status' => 'active',
                'creation_command_id' => $commandId, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($recipients->chunk(self::CHUNK) as $chunk) {
                $database->table('announcement_recipients')->insert($chunk->map(fn (object $member): array => [
                    'announcement_id' => $id, 'recipient_user_id' => (int) $member->id, 'recipient_department_id' => (int) $member->current_department_id,
                    'opened_at' => null, 'created_at' => $now,
                ])->values()->all());
            }
            $this->notify($id, 'published', $recipients->pluck('preferred_locale', 'id')->all(), $now);
            $this->audit($viewer, 'published', $id, $departmentId, null, ['audience' => $audience, 'audience_department_id' => $departmentId,
                'recipients' => $recipients->count()], $now);
            $database->table('command_attempts')->where('id', $commandId)->update([
                'state' => 'completed', 'result_kind' => 'announcement', 'result_id' => $id, 'completed_at' => $now,
            ]);

            return $id;
        });
    }

    /**
     * A recipient opens their own active announcement: the first opening is recorded once and the publication notice is
     * marked read for them only. A withdrawn, foreign or unknown announcement is null, alike.
     */
    public function open(Session $session, int $id): ?object
    {
        return $this->access->asStaff($session, function (object $viewer) use ($id): ?object {
            $database = $this->database();
            $row = $this->access->received($database->table('announcements as a'), $viewer)->where('a.id', $id)->lockForUpdate()
                ->first(['a.id', 'a.title', 'a.body', 'a.audience', 'a.audience_department_id', 'a.creator_user_id', 'a.creator_role', 'a.published_at',
                    'r.id as recipient_id', 'r.opened_at']);
            if ($row === null) {
                return null;
            }
            if ($row->opened_at === null) {
                $database->table('announcement_recipients')->where('id', $row->recipient_id)->whereNull('opened_at')
                    ->update(['opened_at' => DB::raw('GREATEST(created_at, UTC_TIMESTAMP(6))')]);
                $row->opened_at = $database->table('announcement_recipients')->where('id', $row->recipient_id)->value('opened_at');
            }
            $database->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
                ->where('e.announcement_id', $row->id)->where('e.kind', 'announcement_published')->where('n.recipient_user_id', $viewer->id)
                ->whereNull('n.read_at')->update(['n.read_at' => DB::raw('GREATEST(n.created_at, UTC_TIMESTAMP(6))')]);

            return $this->named($row);
        });
    }

    /**
     * The administrative view of one managed announcement, withdrawn ones included: content, audience, who published or
     * withdrew it and why, and each recipient's opening. Null when the viewer does not manage it.
     *
     * @return array{viewer: object, announcement: object, recipients: LengthAwarePaginator, canWithdraw: bool}|null
     */
    public function manage(string $area, Session $session, int $id, int $page): ?array
    {
        return $this->as($area, $session, function (object $viewer) use ($id, $page): ?array {
            $announcement = $this->withCounts($this->access->managed($this->database()->table('announcements as a'), $viewer)
                ->join('users as c', 'c.id', '=', 'a.creator_user_id')->leftJoin('departments as d', 'd.id', '=', 'a.audience_department_id')
                ->leftJoin('users as w', 'w.id', '=', 'a.withdrawn_by_user_id'))
                ->addSelect(['a.body', 'a.withdrawal_reason', 'a.withdrawn_by_role', 'w.display_name_ar as withdrawn_by_name_ar', 'w.display_name_en as withdrawn_by_name_en'])
                ->where('a.id', $id)->first();
            if ($announcement === null) {
                return null;
            }
            $recipients = $this->database()->table('announcement_recipients as r')->join('users as u', 'u.id', '=', 'r.recipient_user_id')
                ->join('departments as d', 'd.id', '=', 'r.recipient_department_id')->where('r.announcement_id', $id)
                ->orderBy('d.display_order')->orderBy('r.recipient_user_id')
                ->paginate(self::RECIPIENTS_PER_PAGE, ['r.recipient_user_id', 'r.opened_at', 'u.display_name_ar', 'u.display_name_en', 'u.account_code',
                    'd.name_ar as department_name_ar', 'd.name_en as department_name_en'], 'page', $page);

            return ['viewer' => $viewer, 'announcement' => $announcement, 'recipients' => $recipients,
                'canWithdraw' => $announcement->status === 'active' && $this->access->canManage($viewer, $announcement)];
        });
    }

    /**
     * Withdraws a managed active announcement with a reason. Repeating it on a withdrawn one changes nothing and sends no
     * second notice.
     *
     * @return string withdrawn or already
     */
    public function withdraw(string $area, Session $session, int $id, array $input): string
    {
        $data = Validator::make($input, ['reason' => ['required', 'string', 'max:1000']], [], ['reason' => __('announcements.field_reason')])->validate();
        $reason = $this->clean($data['reason'], 'reason', 'announcements.field_reason', true);

        return $this->as($area, $session, function (object $viewer) use ($id, $reason): string {
            $database = $this->database();
            $announcement = $this->access->managed($database->table('announcements as a'), $viewer)->where('a.id', $id)->lockForUpdate()
                ->first(['a.id', 'a.status', 'a.creator_user_id', 'a.creator_role', 'a.creator_department_id', 'a.audience_department_id']);
            if ($announcement === null) {
                throw new NotFoundHttpException;
            }
            if ($announcement->status !== 'active') {
                return 'already';
            }
            $now = $this->now();
            $database->table('announcements')->where('id', $id)->where('status', 'active')->update([
                'status' => 'withdrawn', 'withdrawn_at' => $now, 'withdrawn_by_user_id' => $viewer->id, 'withdrawn_by_role' => $viewer->role,
                'withdrawal_reason' => $reason, 'updated_at' => $now,
            ]);
            $recipients = $database->table('announcement_recipients as r')->join('users as u', 'u.id', '=', 'r.recipient_user_id')
                ->where('r.announcement_id', $id)->where('r.recipient_user_id', '<>', $viewer->id)->orderBy('r.recipient_user_id')
                ->pluck('u.preferred_locale', 'r.recipient_user_id')->all();
            $this->notify($id, 'withdrawn', $recipients, $now);
            $this->audit($viewer, 'withdrawn', $id, $announcement->audience_department_id === null ? null : (int) $announcement->audience_department_id,
                $reason, ['status' => 'withdrawn'], $now);

            return 'withdrawn';
        });
    }

    private function as(string $area, Session $session, callable $action): mixed
    {
        return match ($area) {
            'owner' => $this->access->asOwner($session, $action),
            'staff' => $this->access->asStaff($session, $action),
            default => throw new RuntimeException('Unknown announcement area.'),
        };
    }

    /** Active staff accounts in the audience at this moment, the publisher excluded; the Owner is never a recipient. */
    private function audienceMembers(?int $departmentId, int $publisherId): Collection
    {
        return $this->database()->table('users as u')->join('roles as ro', 'ro.id', '=', 'u.current_role_id')
            ->join('departments as d', 'd.id', '=', 'u.current_department_id')
            ->where('u.status', 'active')->where('ro.is_system', 1)->where('d.status', 'active')
            ->where(fn (Builder $role) => $role->whereIn('ro.key', ['employee', 'department_head'])
                ->orWhere(fn (Builder $hr) => $hr->where('ro.key', 'hr')->whereRaw("BINARY d.code = 'HR'")))
            ->when($departmentId !== null, fn (Builder $query) => $query->where('u.current_department_id', $departmentId))
            ->where('u.id', '<>', $publisherId)->orderBy('u.id')
            ->get(['u.id', 'u.current_department_id', 'u.preferred_locale']);
    }

    /** One shared event and one generic inbox row per recipient; the summary never carries the title, body or reason. */
    private function notify(int $id, string $notice, array $recipients, string $now): void
    {
        if ($recipients === []) {
            return;
        }
        $database = $this->database();
        $eventId = (int) $database->table('notification_events')->insertGetId([
            'event_key' => 'announcement:'.$id.':'.$notice, 'kind' => 'announcement_'.$notice, 'source_module' => 'announcements',
            'department_id' => null, 'announcement_id' => $id, 'state' => 'open', 'occurred_at' => $now,
        ]);
        $rows = [];
        foreach ($recipients as $userId => $locale) {
            $rows[] = [
                'notification_event_id' => $eventId, 'recipient_user_id' => (int) $userId, 'title_key' => 'announcements.notice_'.$notice,
                'safe_summary' => __('announcements.notice_'.$notice.'_summary', [], $locale === 'en' ? 'en' : 'ar'),
                'target_path' => $notice === 'published' ? '/staff/announcements/'.$id : '/staff/announcements',
                'priority' => 'normal', 'read_at' => null, 'created_at' => $now,
            ];
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $database->table('user_notifications')->insert($chunk);
        }
    }

    private function audit(object $viewer, string $event, int $id, ?int $departmentId, ?string $reason, array $after, string $now): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => 'announcement.'.$event, 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
            'actor_department_id' => $viewer->department_id, 'subject_type' => 'announcement', 'subject_id' => $id, 'department_id' => $departmentId,
            'reason' => $reason, 'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    /** Selects the list columns with the recipient and opening counts of each announcement (aliases a, c and d). */
    private function withCounts(Builder $announcements): Builder
    {
        return $announcements->select(['a.id', 'a.title', 'a.status', 'a.audience', 'a.audience_department_id', 'a.creator_user_id', 'a.creator_role',
            'a.creator_department_id', 'a.published_at', 'a.withdrawn_at', 'c.display_name_ar as creator_name_ar', 'c.display_name_en as creator_name_en',
            'd.name_ar as department_name_ar', 'd.name_en as department_name_en'])
            ->selectSub(fn (Builder $count) => $count->from('announcement_recipients as rc')->selectRaw('COUNT(*)')->whereColumn('rc.announcement_id', 'a.id'), 'recipient_count')
            ->selectSub(fn (Builder $count) => $count->from('announcement_recipients as ro')->selectRaw('COUNT(*)')->whereColumn('ro.announcement_id', 'a.id')
                ->whereNotNull('ro.opened_at'), 'opened_count');
    }

    /** The publisher's names and the audience department's names for a recipient's view. */
    private function named(object $row): object
    {
        $database = $this->database();
        $creator = $database->table('users')->where('id', $row->creator_user_id)->first(['display_name_ar', 'display_name_en']);
        $department = $row->audience_department_id === null ? null : $database->table('departments')->where('id', $row->audience_department_id)->first(['name_ar', 'name_en']);

        return (object) ((array) $row + ['creator_name_ar' => $creator->display_name_ar, 'creator_name_en' => $creator->display_name_en,
            'department_name_ar' => $department?->name_ar, 'department_name_en' => $department?->name_en]);
    }

    /** Active departments, for the Owner's single-department choice only. */
    private function departments(object $viewer): array
    {
        return $viewer->role !== 'owner' ? [] : $this->database()->table('departments')->where('status', 'active')
            ->orderBy('display_order')->orderBy('id')->get(['id', 'name_ar', 'name_en'])->all();
    }

    /** Text without control characters; the body keeps its line breaks. */
    private function clean(string $value, string $field, string $label, bool $multiline): string
    {
        if ($multiline) {
            $value = preg_replace(['/\r\n?/u', '/[^\P{C}\n]+/u'], ["\n", ' '], $value);
            $value = is_string($value) ? trim(preg_replace('/[ \t]+\n/u', "\n", $value)) : '';
        } else {
            $value = preg_replace('/[\p{C}]+/u', ' ', $value);
            $value = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value)) : '';
        }
        if ($value === '') {
            throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => __($label)])]);
        }

        return $value;
    }

    private function now(): string
    {
        return $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}

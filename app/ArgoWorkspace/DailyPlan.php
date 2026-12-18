<?php

namespace App\ArgoWorkspace;

use App\Identity\AccountName;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ARGO-SPACE-2: the original "My day" daily plan of operations and reservations (erpDaily and operations()). A plan is the
 * department's template items for one day, assignee and branch; making it again adds nothing. Reading needs "ops",
 * making a plan "new" (for someone else also "dispatch"), recording an outcome "update", each within the grant's
 * department, branch and, for team supervisors, the team's members (Reach::daily). The receiver must hold "ops" there.
 *
 * Issued tickets have no Argo source in the CRM yet, so the recorded tickets figure and the production list stay missing
 * ("—") rather than zero.
 */
final class DailyPlan
{
    /** The original default templates (DAILY_TEMPLATES), key => Arabic title. Editing templates is not part of this phase. */
    public const TEMPLATES = [
        'sales' => ['leads' => 'مراجعة العملاء الجدد وتحديد الخطوة التالية', 'activation' => 'متابعة التعاقد والتدريب وأول إصدار',
            'retention' => 'متابعة العملاء المتعثرين وإعادة التنشيط', 'handoff' => 'تسليم الطلبات للعمليات والحجوزات وتوثيق النتيجة'],
        'operations' => ['suppliers' => 'مراجعة الموردين والتأخر والأخطاء المفتوحة', 'after' => 'متابعة التعديل والإلغاء والاسترداد وVoid',
            'escalations' => 'تصعيد الطلبات المتأخرة وتوثيق المسؤول والموعد', 'reconcile' => 'مطابقة نتائج المعالجة وتسليم التحديث للفريق',
            'holds' => 'مراجعة حجوزات On Hold ومهلها', 'pending' => 'متابعة طلبات الإصدار المتأخرة', 'failed' => 'مراجعة الحجوزات الفاشلة وتوثيق السبب',
            'prices' => 'فحص مشكلات البحث والأسعار', 'assignment' => 'توزيع العمل ومتابعة الطلبات غير المنجزة', 'quality' => 'مراجعة جودة توثيق الحجوزات والتقرير اليومي'],
        'reservations' => ['holds' => 'مراجعة الحجوزات المعلقة ومهل الإصدار', 'verify' => 'التحقق من بيانات المسافر والسعر والموافقة المالية',
            'issue' => 'توثيق الإصدار والتذاكر وتسليم المستندات', 'production' => 'مراجعة إنتاج اليوم والطلبات المتبقية وتسليم الوردية'],
    ];

    public function __construct(private readonly ArgoStaff $staff) {}

    /** Limits a query on argo_daily_tasks (as $alias) to the conditions of one permission. */
    public static function scope(Builder $query, ?array $conditions, int $userId, string $alias = 'd'): Builder
    {
        if ($conditions === null) {
            return $query;
        }
        if ($conditions === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $any) use ($conditions, $userId, $alias): void {
            foreach ($conditions as $condition) {
                $any->orWhere(function (Builder $one) use ($condition, $userId, $alias): void {
                    $one->where($alias.'.department', $condition['department']);
                    if ($condition['branch'] !== null) {
                        $one->where($alias.'.branch_id', $condition['branch']);
                    }
                    if ($condition['own']) {
                        $one->where($alias.'.assignee_user_id', $userId);
                    } elseif ($condition['team'] !== null) {
                        $one->whereIn($alias.'.assignee_user_id', DB::connection('mariadb')->table('argo_grants')
                            ->where('team_id', $condition['team'])->where('status', 'active')->select('user_id'));
                    }
                });
            }
        });
    }

    /**
     * The original day screen inside the reader's scope. Unknown or out-of-scope filters fall back to all allowed.
     *
     * @return array<string, mixed>
     */
    public function day(Reach $reach, string $date, ?string $department, ?int $branch): array
    {
        $locale = app()->getLocale();
        $query = DB::connection('mariadb')->table('argo_daily_tasks as d')->join('users as u', 'u.id', '=', 'd.assignee_user_id')
            ->join('argo_branches as b', 'b.id', '=', 'd.branch_id')->where('d.work_date', $date)
            ->when($department !== null, fn (Builder $q) => $q->where('d.department', $department))->when($branch !== null, fn (Builder $q) => $q->where('d.branch_id', $branch))
            ->select(['d.*', 'u.display_name_ar', 'u.display_name_en', 'b.name_'.($locale === 'en' ? 'en' : 'ar').' as branch']);
        $updates = $this->matcher($reach, 'update');
        $tasks = self::scope($query, $reach->daily('ops'), $reach->userId)->orderBy('d.department')->orderBy('d.branch_id')->orderBy('d.assignee_user_id')->orderBy('d.id')
            ->get()->map(function (object $task) use ($locale, $updates): object {
                $task->assignee = AccountName::display($task->display_name_ar, $task->display_name_en, $locale);
                // Stored titles are the original Arabic template items; English shows the item's translation when there is one.
                $label = $locale === 'en' ? __('argo_home.daily.templates.'.$task->department.'.'.$task->template_key) : null;
                $task->label = is_string($label) && ! str_starts_with($label, 'argo_home.') ? $label : $task->title;
                $task->can_update = $updates($task->department, (int) $task->branch_id, (int) $task->assignee_user_id);

                return $task;
            })->all();
        $done = count(array_filter($tasks, fn (object $task): bool => $task->status === 'resolved'));
        $team = [];
        if ($reach->seesTeamProgress()) {
            foreach ($tasks as $task) {
                $row = $team[$task->assignee_user_id] ?? ['name' => $task->assignee, 'tasks' => 0, 'resolved' => 0, 'blocked' => 0];
                $row['tasks']++;
                $row[$task->status] = ($row[$task->status] ?? 0) + 1;
                $team[$task->assignee_user_id] = $row;
            }
        }

        return ['tasks' => $tasks, 'total' => count($tasks), 'done' => $done, 'blocked' => count(array_filter($tasks, fn (object $task): bool => $task->status === 'blocked')),
            'completion' => $tasks === [] ? null : (int) round($done / count($tasks) * 100), 'tickets' => null, 'team' => $reach->seesTeamProgress() ? array_values($team) : null];
    }

    /** Makes the template plan of one day, department, branch and assignee; returns how many tasks were added. */
    public function create(Reach $reach, int $actorId, array $input): int
    {
        $day = is_string($input['day'] ?? null) && ClientFields::date($input['day']) ? $input['day'] : null;
        $cutoff = is_string($input['cutoff'] ?? null) && $input['cutoff'] !== '' ? $input['cutoff'] : '13:00';
        $department = is_string($input['department'] ?? null) && isset(self::TEMPLATES[$input['department']]) ? $input['department'] : null;
        $branch = AccessRows::id($input['branch_id'] ?? null);
        $assignee = AccessRows::id($input['assignee_user_id'] ?? null) ?? ($reach->owner ? null : $reach->userId);
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cutoff) !== 1) {
            throw ValidationException::withMessages(['cutoff' => __('argo_home.daily.errors.cutoff')]);
        }
        $database = DB::connection('mariadb');
        if ($day === null || $department === null || $branch === null || ! $database->table('argo_branches')->where('id', $branch)->where('status', 'active')->sharedLock()->exists()) {
            throw ValidationException::withMessages(['day' => __('argo_home.daily.errors.place')]);
        }
        if ($assignee === null) {
            throw ValidationException::withMessages(['assignee_user_id' => __('argo_home.daily.errors.receiver')]);
        }
        if (! ($this->matcher($reach, 'new'))($department, $branch, $assignee)) {
            throw new AccessDeniedHttpException;
        }
        $receiver = $assignee === $reach->userId && ! $reach->owner ? $reach : $this->staff->reach($assignee);
        $branches = $receiver->owner ? [] : $receiver->branches($department);
        if ($receiver->owner || ($branches !== null && ! in_array($branch, $branches, true))) {
            throw ValidationException::withMessages(['assignee_user_id' => __('argo_home.daily.errors.receiver')]);
        }
        $now = AccessLog::now();
        $added = 0;
        foreach (self::TEMPLATES[$department] as $key => $title) {
            $plan = ['work_date' => $day, 'department' => $department, 'branch_id' => $branch, 'assignee_user_id' => $assignee, 'template_key' => $key];
            if ($database->table('argo_daily_tasks')->where($plan)->lockForUpdate()->exists()) {
                continue;
            }
            try {
                $database->table('argo_daily_tasks')->insert($plan + ['title' => $title, 'due_at' => $day.' '.$cutoff.':00', 'status' => 'open', 'notes' => null,
                    'created_by_user_id' => $actorId, 'updated_by_user_id' => $actorId, 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
                $added++;
            } catch (UniqueConstraintViolationException) {
                // The same plan item was made concurrently; making a plan twice adds nothing.
            }
        }

        return $added;
    }

    /** Records "resolved" or "blocked" with what was done or why it could not be; a blocked task needs the reason. */
    public function outcome(Reach $reach, int $actorId, int $id, ?int $version, mixed $status, mixed $notes): void
    {
        $database = DB::connection('mariadb');
        $task = $database->table('argo_daily_tasks')->where('id', $id)->lockForUpdate()->first();
        if ($task === null || ! self::scope($database->table('argo_daily_tasks as d')->where('d.id', $id), $reach->daily('ops'), $reach->userId)->exists()) {
            throw new NotFoundHttpException;
        }
        if (! ($this->matcher($reach, 'update'))($task->department, (int) $task->branch_id, (int) $task->assignee_user_id)) {
            throw new AccessDeniedHttpException;
        }
        if ((int) $task->version !== $version) {
            throw AccessRows::stale();
        }
        $status = in_array($status, ['resolved', 'blocked'], true) ? $status : null;
        $text = ClientFields::text($notes, true, 'notes');
        if ($status === null) {
            throw ValidationException::withMessages(['status' => __('argo_home.daily.errors.status')]);
        }
        if (($status === 'blocked' && $text === null) || ($text !== null && mb_strlen($text) > 4000)) {
            throw ValidationException::withMessages(['notes' => __('argo_home.daily.errors.notes')]);
        }
        $database->table('argo_daily_tasks')->where('id', $id)->update(['status' => $status, 'notes' => $text, 'version' => (int) $task->version + 1,
            'updated_by_user_id' => $actorId, 'updated_at' => AccessLog::now()]);
    }

    /** @return array<int, string> who a plan in this department and branch may be made for by the reader */
    public function assignees(Reach $reach, string $department, ?int $branch): array
    {
        $allowed = $this->matcher($reach, 'new');

        return $this->staff->candidates(function (Reach $person) use ($department, $branch, $allowed): bool {
            $branches = $person->branches($department);

            return $person->departments() !== [] && in_array($department, $person->departments(), true)
                && ($branch === null || $branches === null || in_array($branch, $branches, true))
                && ($branch === null || $allowed($department, $branch, $person->userId));
        });
    }

    /**
     * Whether a task of a department, branch and assignee falls inside one of the reader's conditions for $permission.
     *
     * @return callable(string, int, int): bool
     */
    private function matcher(Reach $reach, string $permission): callable
    {
        $conditions = $reach->daily($permission);
        $teams = [];
        foreach ($conditions ?? [] as $condition) {
            if (! $condition['own'] && $condition['team'] !== null) {
                $teams[$condition['team']] ??= array_flip(DB::connection('mariadb')->table('argo_grants')->where('team_id', $condition['team'])
                    ->where('status', 'active')->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
            }
        }

        return fn (string $department, int $branch, int $assignee): bool => $conditions === null || collect($conditions)->contains(
            fn (array $condition): bool => $condition['department'] === $department && ($condition['branch'] === null || $condition['branch'] === $branch)
                && ($condition['own'] ? $assignee === $reach->userId : ($condition['team'] === null || isset($teams[$condition['team']][$assignee]))));
    }
}

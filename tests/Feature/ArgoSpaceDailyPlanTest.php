<?php

namespace Tests\Feature;

use App\ArgoWorkspace\AccessGrants;
use App\ArgoWorkspace\AccessPlaces;
use App\ArgoWorkspace\AccessRoles;
use App\ArgoWorkspace\DailyPlan;
use App\ArgoWorkspace\WorkspaceAccess;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\AttendanceTestCase;

/**
 * ARGO-SPACE-2 "My day" over real accounts and MariaDB with synthetic data: the original template plan made once, own tasks
 * without dispatch, a team supervisor's team, department and branch isolation, receivers holding operations there, outcomes
 * with a required blockage reason and the original routing. "booker" is a reservations employee and "lead" the reservations
 * supervisor of team A in Homs, "ops" an operations employee of the same team, "staff" a reservations employee in Erbil.
 */
class ArgoSpaceDailyPlanTest extends AttendanceTestCase
{
    private const DAY = '2026-12-18';

    private array $places = [];

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('argo_daily_tasks')->delete();
            $this->database->table('argo_access_changes')->update(['undone_by_change_id' => null]);
            $this->database->table('argo_access_changes')->whereNotNull('undoes_change_id')->delete();
            foreach (['argo_access_changes', 'argo_grants', 'argo_roles', 'argo_teams', 'argo_branches'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    private function company(): void
    {
        $this->recorder('department_head');
        $sales = $this->department('SALES');
        foreach (['booker', 'lead', 'ops'] as $name) {
            $this->member($name, 'employee', $sales);
        }
        $places = app(AccessPlaces::class);
        $this->places['homs'] = $places->createBranch($this->session, ['name_ar' => 'حمص', 'name_en' => 'Homs']);
        $this->places['erbil'] = $places->createBranch($this->session, ['name_ar' => 'أربيل', 'name_en' => 'Erbil']);
        $this->places['a'] = $places->createTeam($this->session, ['branch_id' => $this->places['homs'], 'name_ar' => 'فريق أ', 'name_en' => 'Team A']);
        $this->grant('booker', 'reservations_employee', $this->places['homs'], $this->places['a']);
        $this->grant('lead', 'reservations_supervisor', $this->places['homs'], $this->places['a']);
        $this->grant('ops', 'operations_employee', $this->places['homs'], $this->places['a']);
        $erbilTeam = $places->createTeam($this->session, ['branch_id' => $this->places['erbil'], 'name_ar' => 'فريق أربيل', 'name_en' => 'Erbil team']);
        $this->grant('staff', 'reservations_employee', $this->places['erbil'], $erbilTeam);
    }

    private function grant(string $actor, string $template, int $branch, ?int $team): void
    {
        $roles = app(AccessRoles::class);
        $role = $roles->blank($template);
        $role['name_ar'] .= ' '.$actor;
        $role['name_en'] .= ' '.$actor;
        $roleId = $roles->save($this->session, $role + ['preview_token' => $roles->preview($this->session, $role, null)['token']], null);
        $input = ['role_id' => $roleId, 'branch_id' => $branch, 'team_id' => $team, 'reason' => 'تكليف'];
        $grants = app(AccessGrants::class);
        $grants->save($this->session, $this->actors[$actor]['id'], $input + ['preview_token' => $grants->preview($this->session, $this->actors[$actor]['id'], $input, null)['token']], null);
    }

    private function plan(string $actor, string $assignee, string $department = 'reservations', string $branch = 'homs'): int
    {
        $reach = app(WorkspaceAccess::class)->reach($this->actors[$actor]['id']);

        return $this->database->transaction(fn (): int => app(DailyPlan::class)->create($reach, $this->actors[$actor]['id'], ['day' => self::DAY, 'cutoff' => '13:00',
            'department' => $department, 'branch_id' => (string) $this->places[$branch], 'assignee_user_id' => (string) $this->actors[$assignee]['id']]));
    }

    private function day(string $actor, ?string $department = null): array
    {
        return app(DailyPlan::class)->day(app(WorkspaceAccess::class)->reach($this->actors[$actor]['id']), self::DAY, $department, null);
    }

    private function fails(callable $action, ?int $status = null, ?string $field = null): void
    {
        try {
            $this->database->transaction($action);
            $this->fail('Accepted a refused daily plan action');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        } catch (ValidationException $error) {
            $this->assertNotNull($field);
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    public function test_a_plan_is_made_once_from_the_template_and_only_dispatchers_plan_for_others(): void
    {
        $this->company();
        $this->assertSame(4, $this->plan('booker', 'booker'));
        $this->assertSame(0, $this->plan('booker', 'booker'), 'making the same plan again adds nothing');
        $this->assertSame(0, $this->plan('lead', 'booker'), 'the supervisor\'s plan for the same day and person is the same plan');
        $this->assertSame(['holds', 'verify', 'issue', 'production'], $this->database->table('argo_daily_tasks')->orderBy('id')->pluck('template_key')->all());
        $this->fails(fn () => $this->plan('booker', 'lead'), 403);
        $this->fails(fn () => $this->plan('lead', 'staff', 'reservations', 'erbil'), 403);
        $this->fails(fn () => $this->plan('lead', 'ops'), null, 'assignee_user_id');
        $this->fails(fn () => $this->plan('ops', 'ops', 'reservations'), 403);
        $this->assertSame(10, $this->plan('ops', 'ops', 'operations'));
        $this->assertSame(4, $this->plan('lead', 'lead'));
    }

    public function test_each_reader_sees_only_their_department_branch_and_team_reach(): void
    {
        $this->company();
        $this->plan('booker', 'booker');
        $this->plan('lead', 'lead');
        $this->plan('ops', 'ops', 'operations');
        $this->plan('staff', 'staff', 'reservations', 'erbil');

        $this->assertSame(4, $this->day('booker')['total'], 'own tasks only');
        $this->assertNull($this->day('booker')['team']);
        $lead = $this->day('lead');
        $this->assertSame(8, $lead['total'], 'the team\'s reservations tasks, not operations or Erbil');
        $this->assertCount(2, $lead['team']);
        $this->assertSame(10, $this->day('ops')['total']);
        $this->assertSame(0, $this->day('ops', 'reservations')['total']);
        $this->assertSame(4, $this->day('staff')['total']);
        $this->assertNull($this->day('booker')['tickets'], 'no issuance source: missing, not zero');
        $this->assertSame(0, $this->day('booker')['completion']);
        $this->assertSame(['reservations'], app(WorkspaceAccess::class)->reach($this->actors['booker']['id'])->departments());
        $this->assertSame('daily', app(WorkspaceAccess::class)->reach($this->actors['booker']['id'])->landing());
    }

    public function test_outcomes_need_update_in_reach_a_current_version_and_a_blockage_reason(): void
    {
        $this->company();
        $this->plan('booker', 'booker');
        $task = $this->database->table('argo_daily_tasks')->orderBy('id')->first();
        $outcome = fn (string $actor, string $status, ?string $notes, int $version = 1) => app(DailyPlan::class)->outcome(app(WorkspaceAccess::class)->reach($this->actors[$actor]['id']),
            $this->actors[$actor]['id'], (int) $task->id, $version, $status, $notes);
        $this->fails(fn () => $outcome('ops', 'resolved', 'x'), 404);
        $this->fails(fn () => $outcome('staff', 'resolved', 'x'), 404);
        $this->fails(fn () => $outcome('booker', 'blocked', ' '), null, 'notes');
        $this->fails(fn () => $outcome('booker', 'closed', 'x'), null, 'status');
        $this->database->transaction(fn () => $outcome('booker', 'resolved', 'تم التحقق'));
        $this->fails(fn () => $outcome('lead', 'blocked', 'late', 1), null, 'version');
        $this->database->transaction(fn () => $outcome('lead', 'blocked', 'المورد لا يرد', 2));
        $this->assertSame(['blocked', 'المورد لا يرد'], array_values((array) $this->database->table('argo_daily_tasks')->where('id', $task->id)->first(['status', 'notes'])));
        $this->assertSame(1, $this->day('lead')['blocked']);
    }

    public function test_reservations_readers_open_my_day_over_http(): void
    {
        $this->company();
        $this->plan('booker', 'booker');
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->actors['booker']['code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/staff/argo-space?lang=ar')->assertRedirect(route('staff.argo-space.daily', ['lang' => 'ar']));
        $this->httpRequest('/staff/argo-space/daily?lang=en&day='.self::DAY)->assertOk()->assertSee('Review held bookings and issuance deadlines')
            ->assertDontSee(route('staff.argo-space.clients', ['lang' => 'en']));
        $this->httpRequest('/staff/argo-space/clients?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/argo-space/sales?lang=ar')->assertForbidden();
    }
}

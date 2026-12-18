<?php

namespace Tests\Unit;

use App\ArgoWorkspace\ArgoPermissions;
use App\ArgoWorkspace\Reach;
use PHPUnit\Framework\TestCase;

/**
 * ARGO-SPACE-2 scope rules without a database: the original department taken from the role template, client reach per grant
 * (company, branch, team, assigned only), no client permissions in operations and reservations, the daily plan's own,
 * team and branch reach, and the original first screen. Query application and receivers are ArgoSpaceClientsTest's.
 */
class ArgoSpaceReachTest extends TestCase
{
    private static function grant(string $template, string $scope, ?int $branch = null, ?int $team = null, ?array $permissions = null): array
    {
        $permissions ??= ArgoPermissions::TEMPLATES[$template]['base'] ?? [];

        return ['scope' => $scope, 'branch_id' => $branch, 'team_id' => $team, 'template_key' => $template, 'permissions' => $permissions];
    }

    public function test_the_department_follows_the_original_role_names(): void
    {
        foreach (['sales_employee' => 'sales', 'sales_manager' => 'sales', 'operations_supervisor' => 'operations', 'reservations_head' => 'reservations',
            'branch_manager' => null, 'executive_director' => null, 'finance_officer' => null] as $template => $department) {
            $this->assertSame($department, Reach::department($template), $template);
        }
        $this->assertNull(Reach::department(null), 'a role made without a template has no department');
    }

    public function test_the_owner_reaches_every_client_and_every_daily_plan(): void
    {
        $owner = Reach::owner(1);
        $this->assertNull($owner->clients('see'));
        $this->assertNull($owner->clients('money'));
        $this->assertTrue(Reach::matches($owner->clients('assign'), null, null, null), 'the Owner also sees unplaced clients');
        $this->assertNull($owner->daily('ops'));
        $this->assertSame(Reach::DEPARTMENTS, $owner->departments());
        $this->assertSame('sales', $owner->landing());
    }

    public function test_a_team_employee_reaches_only_their_assigned_clients_in_that_team(): void
    {
        $reach = Reach::staff(7, [self::grant('sales_employee', 'team', 3, 30)]);
        $this->assertSame([['branch' => 3, 'team' => 30, 'assignee' => 7]], $reach->clients('see'));
        $this->assertTrue(Reach::matches($reach->clients('see'), 3, 30, 7));
        $this->assertFalse(Reach::matches($reach->clients('see'), 3, 30, 8), 'a colleague\'s client in the same team');
        $this->assertFalse(Reach::matches($reach->clients('see'), 3, 31, 7), 'assigned but placed in another team');
        $this->assertFalse(Reach::matches($reach->clients('see'), 4, 30, 7), 'another branch');
        $this->assertSame([], $reach->clients('assign'));
        $this->assertSame([], $reach->clients('money'), 'no profits without the permission');
    }

    public function test_a_team_supervisor_reaches_the_team_and_a_branch_manager_the_branch(): void
    {
        $supervisor = Reach::staff(7, [self::grant('sales_supervisor', 'team', 3, 30)]);
        $this->assertTrue(Reach::matches($supervisor->clients('see'), 3, 30, 99));
        $this->assertFalse(Reach::matches($supervisor->clients('see'), 3, null, 99), 'the branch\'s unteamed clients are not the team\'s');
        $this->assertTrue(Reach::matches($supervisor->clients('assign'), 3, 30, null));
        $manager = Reach::staff(8, [self::grant('branch_manager', 'branch', 3)]);
        $this->assertTrue(Reach::matches($manager->clients('see'), 3, 31, 99));
        $this->assertTrue(Reach::matches($manager->clients('see'), 3, null, null));
        $this->assertFalse(Reach::matches($manager->clients('see'), 4, null, null));
        $this->assertFalse(Reach::matches($manager->clients('see'), null, null, null), 'only the company reaches unplaced clients');
        $this->assertNull(Reach::staff(9, [self::grant('executive_director', 'company')])->clients('see'));
    }

    public function test_grants_are_never_merged_and_a_permission_applies_only_with_see_in_the_same_grant(): void
    {
        $reach = Reach::staff(7, [
            self::grant('sales_manager', 'branch', 3, null, ['see', 'add', 'money']),
            self::grant('sales_manager', 'branch', 4, null, ['see', 'add', 'edit']),
            self::grant('sales_manager', 'branch', 5, null, ['add']),
        ]);
        $this->assertTrue(Reach::matches($reach->clients('money'), 3, null, null));
        $this->assertFalse(Reach::matches($reach->clients('money'), 4, null, null), 'profits stay with the Homs grant');
        $this->assertFalse(Reach::matches($reach->clients('edit'), 3, null, null));
        $this->assertFalse(Reach::matches($reach->clients('add'), 5, null, null), 'add without see does nothing');
        $this->assertSame([['branch' => 3, 'team' => null, 'assignee' => null], ['branch' => 4, 'team' => null, 'assignee' => null]], $reach->clients('see'));
    }

    public function test_operations_and_reservations_grants_carry_no_client_permissions(): void
    {
        $reach = Reach::staff(7, [self::grant('operations_manager', 'branch', 3, null, ['ops', 'see', 'money', 'new'])]);
        $this->assertSame([], $reach->clients('see'));
        $this->assertFalse($reach->mayClients('see'));
        $this->assertSame('daily', $reach->landing());
    }

    public function test_the_daily_plan_reaches_own_tasks_without_dispatch_and_the_team_or_branch_with_it(): void
    {
        $employee = Reach::staff(7, [self::grant('reservations_employee', 'team', 3, 30)]);
        $this->assertSame([['department' => 'reservations', 'branch' => 3, 'team' => null, 'own' => true]], $employee->daily('ops'));
        $this->assertSame([], $employee->daily('dispatch'));
        $this->assertFalse($employee->dispatches('reservations', 3));
        $this->assertFalse($employee->seesTeamProgress());
        $supervisor = Reach::staff(8, [self::grant('operations_supervisor', 'team', 3, 30)]);
        $this->assertSame([['department' => 'operations', 'branch' => 3, 'team' => 30, 'own' => false]], $supervisor->daily('ops'));
        $this->assertTrue($supervisor->dispatches('operations', 3));
        $this->assertFalse($supervisor->dispatches('operations', 4));
        $this->assertFalse($supervisor->dispatches('reservations', 3), 'another department');
        $this->assertTrue($supervisor->seesTeamProgress());
        $head = Reach::staff(9, [self::grant('reservations_head', 'branch', 3)]);
        $this->assertSame([['department' => 'reservations', 'branch' => 3, 'team' => null, 'own' => false]], $head->daily('update'));
        $this->assertSame([3], $head->branches('reservations'));
        $this->assertSame([], $head->branches('operations'));
        $this->assertSame([], Reach::staff(10, [self::grant('branch_manager', 'branch', 3)])->departments(), 'no department, no daily plan');
    }

    public function test_the_first_screen_follows_the_original_routing(): void
    {
        $this->assertSame('sales', Reach::staff(1, [self::grant('sales_employee', 'team', 3, 30)])->landing());
        $this->assertSame('daily', Reach::staff(1, [self::grant('operations_employee', 'team', 3, 30)])->landing());
        $this->assertSame('daily', Reach::staff(1, [self::grant('sales_manager', 'branch', 3), self::grant('reservations_employee', 'team', 3, 30)])->landing(),
            'a non-sales department opens My day, with the sales screens still in reach');
        $this->assertSame('access', Reach::staff(1, [self::grant('finance_officer', 'branch', 3)])->landing());
        $this->assertSame('access', Reach::staff(1, [self::grant('it_engineer', 'company')])->landing());
        $this->assertFalse(Reach::staff(1, [])->entered());
    }
}

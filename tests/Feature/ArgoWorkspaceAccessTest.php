<?php

namespace Tests\Feature;

use App\ArgoWorkspace\AccessGrants;
use App\ArgoWorkspace\AccessPlaces;
use App\ArgoWorkspace\AccessRoles;
use App\ArgoWorkspace\AccessUndo;
use App\ArgoWorkspace\ArgoPermissions;
use App\ArgoWorkspace\WorkspaceAccess;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

/**
 * ARGO-SPACE-1 over real Owner and staff logins and MariaDB with synthetic accounts only: Owner-only role, place and grant
 * management with previews, stale-write and mixing guards, recorded history with guarded undo, and the WorkspaceAccess
 * contract the workspace shell relies on. "staff" is a VISA head, "seller" and "cashier" employees of SALES.
 */
class ArgoWorkspaceAccessTest extends AttendanceTestCase
{
    private ?string $httpUser = null;

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            // Undo rows reference the change they reversed and are referenced back; unlink, then delete referencing rows first.
            $this->database->table('argo_access_changes')->update(['undone_by_change_id' => null]);
            $this->database->table('argo_access_changes')->whereNotNull('undoes_change_id')->delete();
            foreach (['argo_access_changes', 'argo_grants', 'argo_roles', 'argo_teams', 'argo_branches'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    /** VISA's head plus two SALES employees, Homs with a sales team and Erbil, and the Owner signed in. */
    private function company(): array
    {
        $this->recorder('department_head');
        $sales = $this->department('SALES');
        $this->member('seller', 'employee', $sales);
        $this->member('cashier', 'employee', $sales);
        $places = app(AccessPlaces::class);
        $homs = $places->createBranch($this->session, ['name_ar' => 'حمص', 'name_en' => 'Homs']);
        $erbil = $places->createBranch($this->session, ['name_ar' => 'أربيل', 'name_en' => 'Erbil']);
        $team = $places->createTeam($this->session, ['branch_id' => $homs, 'name_ar' => 'مبيعات أ', 'name_en' => 'Sales A']);

        return ['homs' => $homs, 'erbil' => $erbil, 'team' => $team];
    }

    private function role(string $template, array $permissions = []): int
    {
        $roles = app(AccessRoles::class);
        $input = $roles->blank($template);
        $input['permissions'] = $permissions === [] ? $input['permissions'] : $permissions;
        $preview = $roles->preview($this->session, $input, null);
        $this->assertSame([], $preview['problems']);

        return $roles->save($this->session, $input + ['preview_token' => $preview['token']], null);
    }

    private function grant(string $actor, int $role, array $scope, array $extra = [], ?int $grantId = null): int
    {
        $grants = app(AccessGrants::class);
        $input = ['role_id' => $role, 'branch_id' => $scope['branch'] ?? null, 'team_id' => $scope['team'] ?? null, 'reason' => 'تكليف'] + $extra;
        $preview = $grants->preview($this->session, $this->actors[$actor]['id'], $input, $grantId);
        $this->assertSame([], $preview['problems']);

        return $grants->save($this->session, $this->actors[$actor]['id'], $input + ['preview_token' => $preview['token'], 'version' => $preview['version']], $grantId);
    }

    private function refusedWith(string $key, callable $action, array $replace = []): void
    {
        try {
            $action();
            $this->fail('The Argo access change must be refused.');
        } catch (ValidationException $error) {
            $this->assertContains(__($key, $replace), array_merge(...array_values($error->errors())));
        }
    }

    public function test_explicit_scoped_grants_drive_the_workspace_contract(): void
    {
        $places = $this->company();
        $access = app(WorkspaceAccess::class);
        foreach (['staff', 'seller', 'cashier'] as $actor) {
            $this->assertFalse($access->canEnter($this->actors[$actor]['id']), 'no grant, no Argo: a Caesar role or department gives nothing');
            $this->assertSame([], $access->summary($this->actors[$actor]['id']));
        }
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $this->assertFalse($access->canEnter($owner), 'the Owner is never answered by the staff contract');

        $seller = $this->role('sales_employee');
        $manager = $this->role('sales_manager');
        $this->grant('seller', $seller, ['team' => $places['team']], ['allow' => ['export'], 'deny' => ['add']]);
        $this->grant('seller', $manager, ['branch' => $places['erbil']]);

        app()->setLocale('en');
        $this->assertTrue($access->canEnter($this->actors['seller']['id']));
        $this->assertSame([
            ['role' => 'Sales employee', 'branch' => 'Homs', 'team' => 'Sales A', 'permissions' => ['see', 'edit', 'task', 'export', 'ask', 'report']],
            ['role' => 'Sales manager', 'branch' => 'Erbil', 'team' => '', 'permissions' => ArgoPermissions::ordered(ArgoPermissions::TEMPLATES['sales_manager']['base'])],
        ], $access->summary($this->actors['seller']['id']), 'grants stay separate, each with its own scope and permissions');
        app()->setLocale('ar');
        $this->assertSame('حمص', $access->summary($this->actors['seller']['id'])[0]['branch']);
        $this->assertFalse($access->allows($this->actors['seller']['id'], 'export', $places['erbil']), 'a Homs allow does not travel to Erbil');
        $this->assertTrue($access->allows($this->actors['seller']['id'], 'export', $places['homs'], $places['team']));

        // A suspended account loses access at once, with its grants untouched.
        $this->database->table('users')->where('id', $this->actors['seller']['id'])->update(['status' => 'suspended']);
        $this->assertFalse($access->canEnter($this->actors['seller']['id']));
        $this->assertSame([], $access->summary($this->actors['seller']['id']));
        $this->assertSame(2, $this->database->table('argo_grants')->where('status', 'active')->count());
    }

    public function test_owner_powers_scope_preview_and_stale_writes_are_refused(): void
    {
        $places = $this->company();
        $roles = app(AccessRoles::class);
        $grants = app(AccessGrants::class);
        $input = ['name_ar' => 'مدير الوصول', 'name_en' => 'Access manager', 'scope' => 'company', 'permissions' => ['see', 'access']];
        $this->assertContains(__('argo_workspace.rules.owner_only'), $roles->preview($this->session, $input, null)['problems']);
        $this->refusedWith('argo_workspace.preview_required', fn () => $roles->save($this->session, $input + ['preview_token' => 'x'], null));
        $preview = $roles->preview($this->session, $input, null);
        $this->refusedWith('argo_workspace.rules.owner_only', fn () => $roles->save($this->session, $input + ['preview_token' => $preview['token']], null));
        $this->assertSame(0, $this->database->table('argo_roles')->count());

        $seller = $this->role('sales_employee');
        $this->assertContains(__('argo_workspace.rules.owner_only'), $grants->preview($this->session, $this->actors['seller']['id'], ['role_id' => $seller, 'team_id' => $places['team'], 'allow' => ['access']], null)['problems']);
        $this->assertContains(__('argo_workspace.grants.scope_team'), $grants->preview($this->session, $this->actors['seller']['id'], ['role_id' => $seller, 'branch_id' => $places['homs']], null)['problems']);
        $this->assertContains(__('argo_workspace.grants.place_inactive'), $grants->preview($this->session, $this->actors['seller']['id'], ['role_id' => $seller, 'branch_id' => $places['erbil'], 'team_id' => $places['team']], null)['problems']);

        // A change after the preview needs a new preview; an edit based on an older version is stale.
        $input = ['role_id' => $seller, 'team_id' => $places['team'], 'reason' => 'تكليف'];
        $preview = $grants->preview($this->session, $this->actors['seller']['id'], $input, null);
        $this->refusedWith('argo_workspace.preview_required', fn () => $grants->save($this->session, $this->actors['seller']['id'], ['allow' => ['export']] + $input + ['preview_token' => $preview['token']], null));
        $id = $this->grant('seller', $seller, ['team' => $places['team']]);
        $edit = ['allow' => ['export'], 'reason' => 'تصدير'];
        $first = $grants->preview($this->session, $this->actors['seller']['id'], $edit, $id);
        $this->grant('seller', $seller, [], ['deny' => ['add'], 'reason' => 'سبب آخر'], $id);
        $this->refusedWith('argo_workspace.stale', fn () => $grants->save($this->session, $this->actors['seller']['id'], $edit + ['preview_token' => $first['token'], 'version' => $first['version']], $id));
        $this->refusedWith('argo_workspace.invalid_reason', fn () => $grants->revoke($this->session, $this->actors['seller']['id'], $id, 2, ' '));
    }

    public function test_privileges_never_mix_across_one_persons_grants(): void
    {
        $places = $this->company();
        $reservations = $this->role('reservations_employee');
        $finance = $this->role('finance_officer');
        $grants = app(AccessGrants::class);
        $this->grant('cashier', $reservations, ['team' => $places['team']]);
        // Viewing finance requests elsewhere is fine; approving them while raising them is not, in any scope.
        $this->grant('cashier', $finance, ['branch' => $places['erbil']]);
        $problems = $grants->preview($this->session, $this->actors['cashier']['id'], ['role_id' => $finance, 'branch_id' => $places['homs'], 'allow' => ['approve']], null)['problems'];
        $this->assertContains(__('argo_workspace.rules.mixing', ['permission' => __('argo_workspace.permissions.request'), 'other' => __('argo_workspace.permissions.approve')]), $problems);
        $this->assertContains(__('argo_workspace.rules.exclusive', ['permission' => __('argo_workspace.permissions.tech')]),
            $grants->preview($this->session, $this->actors['cashier']['id'], ['role_id' => $finance, 'branch_id' => $places['homs'], 'allow' => ['tech']], null)['problems']);

        // A role edit that would hand an existing holder a mixed set is refused, naming the affected grant.
        $roles = app(AccessRoles::class);
        $state = $roles->state($roles->find($finance));
        $state['permissions'] = ['finance', 'approve'];
        $preview = $roles->preview($this->session, $state, $finance);
        $this->assertNotSame([], $preview['problems']);
        $this->assertSame(1, (int) $this->database->table('argo_roles')->where('id', $finance)->value('version'));
    }

    public function test_history_records_actor_and_reason_and_undo_is_guarded(): void
    {
        $places = $this->company();
        $access = app(WorkspaceAccess::class);
        $undo = app(AccessUndo::class);
        $grants = app(AccessGrants::class);
        $role = $this->role('sales_employee');
        $id = $this->grant('seller', $role, ['team' => $places['team']]);
        $grants->revoke($this->session, $this->actors['seller']['id'], $id, 1, 'انتقل إلى فرع آخر');
        $this->assertFalse($access->canEnter($this->actors['seller']['id']));

        $revoked = $this->database->table('argo_access_changes')->where('subject_type', 'grant')->where('action', 'revoked')->sole();
        $this->assertSame('انتقل إلى فرع آخر', $revoked->reason);
        $this->assertSame((int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id'), (int) $revoked->actor_user_id);
        $created = $this->database->table('argo_access_changes')->where('subject_type', 'grant')->where('action', 'created')->sole();
        $this->refusedWith('argo_workspace.history.undo_stale', fn () => $undo->undo($this->session, (int) $created->id));

        $undo->undo($this->session, (int) $revoked->id);
        $this->assertTrue($access->canEnter($this->actors['seller']['id']), 'undoing the revoke restores the grant through the same rules');
        $this->refusedWith('argo_workspace.history.undo_stale', fn () => $undo->undo($this->session, (int) $revoked->id));
        $last = $this->database->table('argo_access_changes')->orderByDesc('id')->first();
        $this->assertSame(['undone', (int) $revoked->id], [$last->action, (int) $last->undoes_change_id]);
        $this->refusedWith('argo_workspace.history.undo_stale', fn () => $undo->undo($this->session, (int) $last->id));

        // An undo that the rules now refuse is refused: the account is no longer active staff.
        $grants->revoke($this->session, $this->actors['seller']['id'], $id, 3, 'إيقاف');
        $again = (int) $this->database->table('argo_access_changes')->max('id');
        $this->database->table('users')->where('id', $this->actors['seller']['id'])->update(['status' => 'suspended']);
        $this->refusedWith('argo_workspace.grants.not_staff', fn () => $undo->undo($this->session, $again));

        // Archiving is refused while in use, and allowed once nothing depends on it.
        $this->refusedWith('argo_workspace.places.in_use', fn () => app(AccessPlaces::class)->setStatus($this->session, 'branch', $places['homs'], 1, false), ['grants' => 0, 'teams' => 1]);
        app(AccessRoles::class)->setStatus($this->session, $role, 1, false, null);
        $this->assertSame('archived', $this->database->table('argo_roles')->where('id', $role)->value('status'));
    }

    public function test_only_the_owner_reaches_the_screens_and_saves_after_a_preview(): void
    {
        $places = $this->company();
        $role = $this->role('sales_employee');
        $seller = $this->actors['seller']['id'];

        $this->http('seller');
        $this->httpRequest('/owner/argo-access?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner/argo-access/staff/'.$seller.'/grants', ['lang' => 'ar', 'intent' => 'save', 'role_id' => $role])->assertRedirect(route('login', ['lang' => 'ar']));

        $this->http('owner');
        $this->httpRequest('/owner/argo-access?lang=ar')->assertOk()->assertSee('data-argo-access-staff', false)->assertSee('data-argo-staff="'.$this->actors['seller']['code'].'"', false)
            ->assertSee(__('argo_workspace.templates.sales_manager'))->assertSee('data-argo-branch="'.$places['homs'].'"', false);
        $this->httpRequest('/owner/argo-access/roles/new?lang=en&template=finance_officer')->assertOk()->assertSee('value="Finance officer"', false);

        $form = ['lang' => 'ar', 'role_id' => $role, 'team_id' => $places['team'], 'allow' => ['export'], 'reason' => 'بداية العمل'];
        $preview = $this->httpRequest('/owner/argo-access/staff/'.$seller.'/grants?lang=ar', $form + ['intent' => 'preview'])->assertOk()
            ->assertSee('data-argo-grant-preview', false)->assertSee('data-argo-grant-save', false)->assertSee(__('argo_workspace.permissions.export'))
            ->assertSee('data-argo-preview-summary', false)->assertSee($this->actors['seller']['code'])->assertSee(__('argo_workspace.grants.scope'));
        $this->assertSame(0, $this->database->table('argo_grants')->count(), 'a preview never saves');
        preg_match('/name="preview_token" value="([0-9a-f]{64})"/', $preview->getContent(), $token);
        $this->httpRequest('/owner/argo-access/staff/'.$seller.'/grants?lang=ar', $form + ['intent' => 'save', 'preview_token' => $token[1]])
            ->assertRedirect(route('owner.argo-access.staff', ['user' => $seller, 'lang' => 'ar']));
        $this->assertTrue(app(WorkspaceAccess::class)->canEnter($seller));
        $saved = $this->httpRequest('/owner/argo-access/staff/'.$seller.'?lang=ar')->assertOk()->assertSee('data-argo-grants="1"', false)->getContent();
        $this->assertSame(1, substr_count($saved, e(__('argo_workspace.grants.saved'))), 'ARGO-CLOSE-20: the saved status shows once');
        $this->httpRequest('/owner/argo-access/branches?lang=ar', ['name_ar' => '', 'name_en' => ''])->assertRedirect();
        $refused = $this->httpRequest('/owner/argo-access?lang=ar')->assertOk()->getContent();
        $this->assertSame(1, substr_count($refused, 'role="alert" tabindex="-1" data-error-summary'), 'ARGO-CLOSE-20: one error summary');
        $this->httpRequest('/owner/argo-access/history?lang=en')->assertOk()->assertSee('data-argo-change-action="created"', false)->assertSee('بداية العمل');
        $this->httpRequest('/owner/argo-access/staff/999999?lang=ar')->assertNotFound();
    }

    private function http(string $actor): void
    {
        if ($this->httpUser === $actor) {
            return;
        }
        $this->enableHttp();
        if ($this->httpUser !== null) {
            $area = $this->httpUser === 'owner' ? 'owner' : 'staff';
            $this->httpRequest('/login?lang=ar')->assertRedirect(route($area.'.home', ['lang' => 'ar']));
            $this->httpRequest('/'.$area.'/logout', ['lang' => 'ar'])->assertRedirect(route('login', ['lang' => 'ar']));
        }
        $this->httpUser = $actor;
        $this->httpRequest('/login?lang=ar')->assertOk();
        if ($actor === 'owner') {
            $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => '0'])
                ->assertRedirect(route('owner.home', ['lang' => 'ar']));

            return;
        }
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->actors[$actor]['code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }
}

<?php

namespace Tests\Feature;

use App\ArgoWorkspace\AccessGrants;
use App\ArgoWorkspace\AccessPlaces;
use App\ArgoWorkspace\AccessRoles;
use App\ArgoWorkspace\WorkspaceAccess;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

final class ArgoSpaceScopeTest extends AttendanceTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->database)) {
            foreach (['argo_access_changes', 'argo_grants', 'argo_roles', 'argo_teams', 'argo_branches'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    public function test_permissions_and_preview_versions_are_bound_to_the_actual_grant(): void
    {
        $this->recorder();
        $user = $this->staff['id'];
        $places = app(AccessPlaces::class);
        $roles = app(AccessRoles::class);
        $grants = app(AccessGrants::class);
        $access = app(WorkspaceAccess::class);
        $session = $this->session;
        $branches = [];
        foreach (['Homs', 'Erbil'] as $name) {
            $branches[] = $places->createBranch($session, ['name_ar' => $name, 'name_en' => $name]);
        }
        $role = ['name_ar' => 'متابعة', 'name_en' => 'Sales', 'permissions' => ['see'], 'scope' => 'branch'];
        $id = $roles->save($session, $role + ['preview_token' => $roles->preview($session, $role, null)['token']], null);
        $change = ['permissions' => ['see', 'kpi'], 'version' => 1] + $role;
        $roleToken = $roles->preview($session, $change, $id)['token'];
        foreach ($branches as $index => $branch) {
            $input = ['role_id' => $id, 'branch_id' => $branch, 'allow' => $index ? [] : ['export'], 'reason' => 'Scoped access'];
            $token = $grants->preview($session, $user, $input, null)['token'];
            if ($index === 0) {
                $grants->save($session, $user, $input + ['preview_token' => $token], null);
                try {
                    $roles->save($session, $change + ['preview_token' => $roleToken], $id);
                    self::fail('A new grant changed the preview audience.');
                } catch (ValidationException $e) {
                    self::assertArrayHasKey('preview_token', $e->errors());
                }
            } else {
                $roles->save($session, $change + ['preview_token' => $roles->preview($session, $change, $id)['token']], $id);
                try {
                    $grants->save($session, $user, $input + ['preview_token' => $token], null);
                    self::fail('The role changed after grant preview.');
                } catch (ValidationException $e) {
                    self::assertArrayHasKey('preview_token', $e->errors());
                }
                $grants->save($session, $user, $input + ['preview_token' => $grants->preview($session, $user, $input, null)['token']], null);
            }
        }
        self::assertTrue($access->allows($user, 'export', $branches[0]));
        self::assertTrue($access->allows($user, 'see', $branches[1]));
        self::assertFalse($access->allows($user, 'export', $branches[1]));
        self::assertFalse($access->allows($user, 'export'));
        self::assertFalse($access->allows($user, 'access', $branches[0]));
    }
}

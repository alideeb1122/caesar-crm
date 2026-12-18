<?php

namespace Tests\Feature;

use Tests\Support\AttendanceTestCase;

final class ArgoSpaceSwitchTest extends AttendanceTestCase
{
    public function test_owner_can_switch_and_return_without_another_login(): void
    {
        $this->signInHttp();
        $this->httpRequest('/owner?lang=ar')->assertOk()->assertSee('تبديل مساحة العمل');
        $this->httpRequest('/owner/argo-space?lang=en')->assertOk()
            ->assertSee('Manage access')->assertSee(route('owner.argo-access.index', ['lang' => 'en']))
            ->assertSee('Return to Caesar')->assertSee('dir="ltr"', false);
        foreach (['ar', 'en'] as $lang) {
            $this->httpRequest('/owner/argo-access?lang='.$lang)->assertOk()
                ->assertSee('workspace-theme-argo')->assertSee('data-argo-access-staff')
                ->assertSee(route('owner.argo-space', ['lang' => $lang]))->assertDontSee('argo_workspace.');
        }
        $this->httpRequest('/owner?lang=en')->assertOk();
    }

    public function test_staff_only_see_their_granted_space_and_lose_access_in_the_same_session(): void
    {
        $this->recorder();
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->actors['staff']['code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/staff')->assertOk()->assertDontSee('space-choice');
        $this->httpRequest('/staff/argo-space')->assertForbidden();

        $now = now();
        $common = ['status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now];
        $role = $this->database->table('argo_roles')->insertGetId($common + [
            'name_ar' => 'متابعة العملاء', 'name_en' => 'Client follow up', 'scope' => 'company', 'permissions' => '["see"]',
        ]);
        try {
            $id = $this->database->table('argo_grants')->insertGetId($common + [
                'user_id' => $this->actors['staff']['id'], 'role_id' => $role,
                'allow_permissions' => '[]', 'deny_permissions' => '[]',
            ]);
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('الانتقال إلى أرغو');
            $this->httpRequest('/staff/argo-space?lang=ar')->assertOk()
                ->assertSee('متابعة العملاء')->assertSee('dir="rtl"', false)->assertDontSee('إدارة الصلاحيات')
                ->assertDontSee('argo_workspace.permissions.');
            $this->httpRequest('/staff/argo-space?lang=en')->assertOk()->assertSee('Client follow up');
            $this->httpRequest('/owner/argo-space')->assertRedirect();
            $this->database->table('argo_grants')->where('id', $id)->update(['status' => 'revoked', 'revoked_at' => now()]);
            $this->httpRequest('/staff/argo-space')->assertForbidden();
            $this->httpRequest('/staff')->assertOk()->assertDontSee('space-choice');
        } finally {
            $this->database->table('argo_grants')->where('role_id', $role)->delete();
            $this->database->table('argo_roles')->where('id', $role)->delete();
        }
    }
}

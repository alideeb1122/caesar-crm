<?php

namespace Tests\Feature;

use App\Identity\OwnerSessions;
use App\Organization\Departments;
use Illuminate\Database\QueryException;
use Tests\Support\ActiveOwnerTestCase;

class OwnerDepartmentsTest extends ActiveOwnerTestCase
{
    private function departmentInput(): array
    {
        return ['code' => 'VISA', 'name_ar' => 'الفيزا', 'name_en' => 'Visa', 'display_order' => 10];
    }

    public function test_owner_creates_inactive_department_with_atomic_actor_audit_and_duplicate_is_not_recreated(): void
    {
        $this->login($this->session, 1790800030);
        $departments = app(Departments::class);
        $id = $departments->createForOwner($this->session, $this->departmentInput() + ['status' => 'active']);
        $department = $this->database->table('departments')->find($id);
        $this->assertSame('inactive', $department->status);
        $audit = $this->database->table('audit_events')->where('event_type', 'department.created')->first();
        $this->assertSame((int) $this->database->table('users')->value('id'), (int) $audit->actor_user_id);
        $this->assertSame($id, (int) $audit->subject_id);
        $this->assertSame('inactive', json_decode($audit->after_json, true)['status']);
        $this->reject(fn () => $departments->createForOwner($this->session, $this->departmentInput()));
        $this->assertSame(1, $this->database->table('departments')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'department.created')->count());
        $this->assertSame($id, (int) $departments->listForOwner($this->session)->items()[0]->id);
    }

    public function test_revoked_owner_session_cannot_create_or_list_departments(): void
    {
        $this->login($this->session, 1790800030);
        app(OwnerSessions::class)->logout($this->session);
        $this->reject(fn () => app(Departments::class)->createForOwner($this->session, $this->departmentInput()));
        $this->reject(fn () => app(Departments::class)->listForOwner($this->session));
        $this->assertSame(0, $this->database->table('departments')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'department.created')->count());
    }

    public function test_department_insert_rolls_back_when_audit_cannot_be_written(): void
    {
        $this->login($this->session, 1790800030);
        // A real MariaDB failure at the audit boundary must roll back the preceding department insert.
        $this->database->unprepared("CREATE TRIGGER crm_department_audit_failure BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'department.created' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test audit failure'; END IF; END");
        try {
            try {
                app(Departments::class)->createForOwner($this->session, $this->departmentInput());
                $this->fail('Audit failure must not report department creation as successful.');
            } catch (QueryException) {
                $this->assertSame(0, $this->database->table('departments')->count());
            }
        } finally {
            $this->database->unprepared('DROP TRIGGER crm_department_audit_failure');
        }
    }

    public function test_http_creation_and_validation_keep_locale_and_entered_names(): void
    {
        $this->signInHttp();
        $this->httpRequest('/owner/departments?lang=en')->assertOk()->assertSee('Manage departments');
        $this->httpRequest('/owner/departments?lang=en', $this->departmentInput())->assertRedirect(route('owner.departments', ['lang' => 'en']));
        $this->httpRequest('/owner/departments?lang=en')->assertOk()->assertSee('Visa')->assertHeader('Cache-Control', 'no-store, private');
        $this->httpRequest('/owner/departments?lang=en', array_replace($this->departmentInput(), ['code' => 'visa']))->assertSessionHasErrors('code')->assertSessionHasInput('name_en', 'Visa');
        $this->assertSame(1, $this->database->table('departments')->count());
    }
}

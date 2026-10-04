<?php

namespace Tests\Feature;

use App\Identity\OwnerSessions;
use App\Organization\Departments;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('pollScenarios')]
    public function test_duplicate_after_session_poll_returns_to_form_without_referer_and_keeps_only_safe_input(string $locale, bool $ajax): void
    {
        $this->signInHttp();
        $path = '/owner/departments?lang='.$locale;
        $this->httpRequest($path, $this->departmentInput())->assertRedirect();
        $this->httpRequest($path)->assertOk();
        if ($ajax) {
            $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        }
        $this->httpRequest('/owner/session-status')->assertOk();
        $this->flushHeaders();
        $input = array_replace($this->departmentInput(), ['name_en' => 'Retained name', 'password' => 'test-only-not-flashed']);
        $this->httpRequest($path, $input)->assertRedirect(route('owner.departments', ['lang' => $locale]))
            ->assertSessionHasErrors('code')->assertSessionHasInput('name_en', 'Retained name')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input._token');
        $this->httpRequest($path)->assertOk()->assertSee(__('owner_departments.duplicate'))->assertSee('Retained name');
        $this->assertSame(1, $this->database->table('departments')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'department.created')->count());
    }

    public static function pollScenarios(): array
    {
        return [['ar', false], ['en', false], ['ar', true], ['en', true]];
    }
}

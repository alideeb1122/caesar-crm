<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/** Real HTTP finance recipient screens over MariaDB: real staff/Owner login, session, CSRF and the real FinanceRoutes service. */
class FinanceRoutesHttpTest extends StaffSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, $this->database->table('finance_routes')->count());
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
    }

    private function signInStaff(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_routes')->delete();
            $this->database->table('command_attempts')->delete();
        }
        parent::tearDown();
    }

    private function page(string $query = ''): string
    {
        return $this->httpRequest('/staff/finance/recipients?lang=ar'.$query)->assertOk()->assertHeader('Cache-Control')->getContent();
    }

    private function addKey(string $html): string
    {
        $this->assertSame(1, preg_match('~/staff/finance/recipients\?lang=ar"[^>]*>.*?name="idempotency_key" value="([0-9a-f]{32})"~s', $html, $match));

        return $match[1];
    }

    private function assertSessionsFreeOf(string ...$values): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }
    }

    public function test_head_adds_replays_and_ends_with_native_forms_and_the_page_never_claims_sending(): void
    {
        $this->signInStaff();
        $this->assertStringContainsString('/staff/finance/recipients?lang=ar', $this->httpRequest('/staff?lang=ar')->getContent());
        $html = $this->page();
        $this->assertStringContainsString(e(trans('finance_recipients.not_sending', [], 'ar')), $html);
        $this->assertSame(4, substr_count($html, e(trans('finance_recipients.empty_warning', [], 'ar'))));
        $key = $this->addKey($html);
        $data = ['idempotency_key' => $key, 'event_type' => 'request', 'email' => 'Finance@Example.test'];
        $this->httpRequest('/staff/finance/recipients?lang=ar', $data)->assertStatus(303)->assertRedirect(route('staff.finance-recipients.index', ['lang' => 'ar']));
        $this->httpRequest('/staff/finance/recipients?lang=ar', $data)->assertStatus(303);
        $this->assertSame(1, $this->database->table('finance_routes')->count());
        $html = $this->httpRequest('/staff/finance/recipients?lang=ar')->assertOk()
            ->assertSee(trans('finance_recipients.done.replayed', [], 'ar'))->assertSee('finance@example.test')->getContent();
        $id = (int) $this->database->table('finance_routes')->value('id');
        $this->assertSame(1, preg_match('~/staff/finance/recipients/'.$id.'/end\?lang=ar"[^>]*>.*?name="idempotency_key" value="([0-9a-f]{32})"~s', $html, $match));
        $this->httpRequest('/staff/finance/recipients/'.$id.'/end?lang=ar', ['idempotency_key' => $match[1]])->assertStatus(303);
        $this->assertNotNull($this->database->table('finance_routes')->value('effective_until'));
        $this->httpRequest('/staff/finance/recipients/'.$id.'/end?lang=ar', ['idempotency_key' => str_repeat('b', 32)])->assertStatus(422)
            ->assertSee(e(trans('finance_recipients.already_ended', [], 'ar')), false);
        $this->httpRequest('/staff/finance/recipients/999999999/end?lang=ar', ['idempotency_key' => str_repeat('c', 32)])->assertNotFound();
        $this->assertSame(0, $this->database->table('outbox_events')->count());
        $this->assertSessionsFreeOf('finance@example.test', 'Finance@Example.test');
    }

    public function test_422_and_uncertain_503_keep_key_event_and_typed_email_without_session_storage(): void
    {
        $this->signInStaff();
        $key = $this->addKey($this->page());
        // An empty email reaches the controller as null through the middleware and is a validation error, not a crash.
        $html = $this->httpRequest('/staff/finance/recipients?lang=ar', ['idempotency_key' => $key, 'event_type' => 'void', 'email' => ''])->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('finance_recipients.email_required', [], 'ar')), $html);
        $html = $this->httpRequest('/staff/finance/recipients?lang=ar', ['idempotency_key' => $key, 'event_type' => 'void', 'email' => 'typed bad@example'])->assertStatus(422)->getContent();
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('value="typed bad@example"', $html);
        $this->assertMatchesRegularExpression('/<option value="void"\s+selected/', $html);
        $this->assertSame(0, $this->database->table('finance_routes')->count());

        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        $data = ['idempotency_key' => $key, 'event_type' => 'void', 'email' => 'typed@example.test'];
        $html = $this->httpRequest('/staff/finance/recipients?lang=ar', $data)->assertStatus(503)->getContent();
        $this->assertStringContainsString(e(trans('finance_recipients.uncertain', [], 'ar')), $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringNotContainsString('Injected', $html);
        $this->httpRequest('/staff/finance/recipients?lang=ar', $data)->assertStatus(303);
        $this->assertSame(1, $this->database->table('finance_routes')->count());
        $this->assertSessionsFreeOf('typed@example.test', 'typed bad@example');
    }

    private function seedRoute(): void
    {
        $this->database->table('finance_routes')->insert(['department_id' => $this->staff['department'], 'event_type' => 'void', 'email_address' => 'owner-sees@example.test',
            'effective_from' => '2026-10-21 10:00:00', 'created_by_user_id' => $this->staff['id']]);
    }

    public function test_a_changed_role_is_refused_without_reading_any_address(): void
    {
        // Roles are created by account creation, not seeded globally; prepare the actual employee role first.
        app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف اختبار', 'display_name_en' => 'Test employee', 'recovery_email' => 'employee@example.test',
            'department_id' => $this->staff['department'], 'role' => 'employee', 'preferred_locale' => 'ar',
        ]);
        $this->signInStaff();
        $this->seedRoute();
        // A changed role invalidates the old session; a fresh employee session is refused without any address.
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $this->httpRequest('/staff/finance/recipients?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/staff/finance/recipients?lang=ar')->assertForbidden()->assertDontSee('owner-sees@example.test');
        $this->httpRequest('/staff/finance/recipients?lang=ar', ['idempotency_key' => str_repeat('d', 32), 'event_type' => 'void', 'email' => 'x@example.test'])->assertForbidden();
        $this->assertStringNotContainsString('/staff/finance/recipients', $this->httpRequest('/staff?lang=ar')->getContent());
        $this->assertSame(1, $this->database->table('finance_routes')->count());
    }

    public function test_the_owner_only_reads_through_a_direct_menu_link(): void
    {
        $this->seedRoute();
        $this->signInHttp();
        $html = $this->httpRequest('/owner/finance-recipients?lang=ar')->assertOk()->assertSee('owner-sees@example.test')->getContent();
        $this->assertStringContainsString('href="'.e(route('owner.finance-recipients', ['lang' => 'ar'])).'"', $html);
        $this->assertStringNotContainsString('/staff/finance/recipients', $html);
        $this->assertStringNotContainsString('/end', $html);
    }
}

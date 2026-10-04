<?php

namespace Tests\Feature;

use App\Identity\OwnerSessions;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveOwnerTestCase;

class OwnerAccountsTest extends ActiveOwnerTestCase
{
    private function department(string $code = 'VISA'): int
    {
        return app(Departments::class)->createForOwner($this->session, [
            'code' => $code, 'name_ar' => 'القسم', 'name_en' => 'Department', 'display_order' => 1,
        ]);
    }

    private function accountInput(int $department): array
    {
        return ['display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'recovery_email' => 'STAFF@Example.test',
            'department_id' => $department, 'role' => 'department_head', 'preferred_locale' => 'ar'];
    }

    public function test_owner_creates_pending_head_with_permanent_code_hashed_24_hour_secret_and_safe_audit(): void
    {
        $this->login($this->session, 1790800030);
        $input = $this->accountInput($this->department());
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, $input);
        $staff = $this->database->table('users')->where('account_code', $handoff['account_code'])->first();
        $this->assertMatchesRegularExpression('/\ACR-\d{4,}\z/', $staff->account_code);
        $this->assertSame('pending_first_login', $staff->status);
        $this->assertSame(1, (int) $staff->must_change_password);
        $this->assertSame('staff@example.test', $staff->recovery_email);
        $this->assertNull($staff->recovery_email_verified_at);
        $this->assertTrue(Hash::check($handoff['temporary_password'], $staff->password_hash));
        $this->assertSame(86400, strtotime($staff->temporary_password_expires_at) - 1790800030);
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $staff->id)->count());
        $this->assertSame(0, $this->database->table('user_totp_credentials')->where('user_id', $staff->id)->count());
        $audit = $this->database->table('audit_events')->where('event_type', 'user.created')->first();
        $this->assertSame((int) $staff->id, (int) $audit->subject_id);
        $this->assertStringNotContainsString($handoff['temporary_password'], $audit->after_json);
        $this->assertStringNotContainsString($staff->password_hash, $audit->after_json);
        $this->assertStringNotContainsString($staff->recovery_email, $audit->after_json);
        $this->assertSame($staff->account_code, app(StaffAccountCreation::class)->listForOwner($this->session)->items()[0]->account_code);
    }

    public function test_duplicate_canonical_email_does_not_create_second_account_or_reuse_reserved_code(): void
    {
        $this->login($this->session, 1790800030);
        $accounts = app(StaffAccountCreation::class);
        $input = $this->accountInput($this->department());
        $accounts->createForOwner($this->session, $input);
        $before = (int) $this->database->table('account_code_sequences')->where('namespace', 'CR')->value('next_value');
        $this->reject(fn () => $accounts->createForOwner($this->session, array_replace($input, ['recovery_email' => 'staff@example.test'])));
        $this->assertSame(2, $this->database->table('users')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.created')->count());
        $this->assertSame($before + 1, (int) $this->database->table('account_code_sequences')->where('namespace', 'CR')->value('next_value'));
    }

    #[DataProvider('tampering')]
    public function test_tampered_role_scope_or_account_state_is_rejected_without_creating_user(array $changes): void
    {
        $this->login($this->session, 1790800030);
        $input = array_replace($this->accountInput($this->department()), $changes);
        $this->reject(fn () => app(StaffAccountCreation::class)->createForOwner($this->session, $input));
        $this->assertSame(1, $this->database->table('users')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.created')->count());
    }

    public static function tampering(): array
    {
        return [[['role' => 'owner']], [['role' => 'hr']], [['role' => 'admin']], [['role' => 'employee']], [['department_id' => 999999999]], [['status' => 'active']], [['current_role_id' => 1]]];
    }

    public function test_revoked_actor_cannot_create_staff_account(): void
    {
        $this->login($this->session, 1790800030);
        $input = $this->accountInput($this->department());
        app(OwnerSessions::class)->logout($this->session);
        $this->reject(fn () => app(StaffAccountCreation::class)->createForOwner($this->session, $input));
        $this->assertSame(1, $this->database->table('users')->count());
    }

    public function test_account_and_new_role_roll_back_if_audit_fails(): void
    {
        $this->login($this->session, 1790800030);
        $input = $this->accountInput($this->department());
        $this->database->unprepared("CREATE TRIGGER crm_staff_audit_failure BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'user.created' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test audit failure'; END IF; END");
        try {
            try {
                app(StaffAccountCreation::class)->createForOwner($this->session, $input);
                $this->fail('Account creation must fail if audit cannot be saved.');
            } catch (QueryException) {
                $this->assertSame(1, $this->database->table('users')->count());
                $this->assertSame(0, $this->database->table('roles')->where('key', 'department_head')->count());
            }
        } finally {
            $this->database->unprepared('DROP TRIGGER crm_staff_audit_failure');
        }
    }

    public function test_http_handoff_is_direct_post_only_and_secret_not_retained_in_session_or_list(): void
    {
        $this->signInHttp();
        // The service session is separate from the signed-in HTTP cookie session.
        $this->login($this->session, 1790800060);
        $input = $this->accountInput($this->department());
        $this->httpRequest('/owner/accounts?lang=en')->assertOk();
        $response = $this->httpRequest('/owner/accounts?lang=en', $input)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        preg_match('/<code dir="ltr">([^<]+)<\/code>.*?<code dir="ltr">([^<]+)<\/code>/s', $response->getContent(), $credentials);
        $this->assertCount(3, $credentials);
        $this->assertTrue(Hash::check($credentials[2], $this->database->table('users')->where('account_code', $credentials[1])->value('password_hash')));
        $sessionFiles = (new Filesystem)->files($this->sessionDirectory);
        $this->assertNotEmpty($sessionFiles);
        foreach ($sessionFiles as $file) {
            $this->assertStringNotContainsString($credentials[2], file_get_contents($file->getPathname()));
        }
        $this->httpRequest('/owner/accounts?lang=en')->assertOk()->assertDontSee($credentials[2]);
        $this->httpRequest('/owner/accounts?lang=en', $input)->assertSessionHasErrors('recovery_email');
        $this->assertSame(2, $this->database->table('users')->count());
    }

    public function test_owner_can_create_hr_only_in_hr_department_with_hr_namespace(): void
    {
        $this->login($this->session, 1790800030);
        $input = array_replace($this->accountInput($this->department('HR')), ['role' => 'hr']);
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, $input);
        $this->assertMatchesRegularExpression('/\AHR-\d{4,}\z/', $handoff['account_code']);
    }

    public function test_saved_handoff_survives_database_read_outage_after_creation_audit(): void
    {
        $this->signInHttp();
        $this->login($this->session, 1790800060);
        $input = $this->accountInput($this->department());
        $auditSaved = false;
        $simulateOutage = true;
        // Real persistence remains in use; inject an I/O outage only after the creation audit succeeds.
        DB::listen(function (QueryExecuted $query) use (&$auditSaved, &$simulateOutage): void {
            if (! $simulateOutage || $query->connectionName !== 'mariadb') {
                return;
            }
            if ($auditSaved && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                throw new \RuntimeException('Injected database read outage after account creation.');
            }
            if (str_contains($query->sql, 'audit_events') && in_array('user.created', $query->bindings, true)) {
                $auditSaved = true;
            }
        });
        try {
            $this->httpRequest('/owner/accounts?lang=en', $input)->assertOk()->assertSee('Temporary password');
        } finally {
            $simulateOutage = false;
        }
        $this->assertTrue($auditSaved);
        $this->assertSame(2, $this->database->table('users')->count());
    }

    #[DataProvider('locales')]
    public function test_account_validation_after_poll_returns_to_localized_form_and_does_not_flash_secrets(string $locale, bool $tamperedPassword): void
    {
        $this->signInHttp();
        $this->login($this->session, 1790800060);
        $input = array_replace($this->accountInput($this->department()), ['role' => 'employee']);
        if ($tamperedPassword) {
            $input['password'] = 'test-only-not-flashed';
        }
        $path = '/owner/accounts?lang='.$locale;
        $this->httpRequest($path)->assertOk();
        // Even a stale cached polling script must not divert validation to a JSON endpoint.
        $this->httpRequest('/owner/session-status')->assertOk();
        $this->httpRequest($path, $input)->assertRedirect(route('owner.accounts', ['lang' => $locale]))
            ->assertSessionHasErrors($tamperedPassword ? 'password' : 'department_id')->assertSessionHasInput('display_name_en', 'Employee')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input._token');
        $page = $this->httpRequest($path)->assertOk()->assertSee('Employee');
        if (! $tamperedPassword) {
            $page->assertSee(__('owner_accounts.inactive_department'));
        }
        $this->assertSame(1, $this->database->table('users')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.created')->count());
    }

    public static function locales(): array
    {
        return [['ar', false], ['en', false], ['ar', true], ['en', true]];
    }
}

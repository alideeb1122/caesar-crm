<?php

namespace Tests\Feature;

use App\Identity\OwnerSessions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveOwnerTestCase;

class OwnerSessionHttpTest extends ActiveOwnerTestCase
{
    #[DataProvider('creationForms')]
    public function test_session_revoked_after_middleware_redirects_creation_to_login_without_copying_input(string $path, string $locale): void
    {
        $this->signInHttp();
        $armed = true;
        $revoked = false;
        // A real revocation after middleware reads its active row, before controller revalidation.
        DB::listen(function (QueryExecuted $query) use (&$armed, &$revoked): void {
            if ($armed && $query->connectionName === 'mariadb'
                && str_starts_with($query->sql, 'select') && str_contains($query->sql, '`user_sessions` where `user_id`')) {
                $armed = false;
                $this->database->table('user_sessions')->update([
                    'revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revocation_reason' => 'user_revoked',
                    'revoked_by_user_id' => DB::raw('user_id'),
                ]);
                $revoked = true;
            }
        });
        try {
            $this->httpRequest($path.'?lang='.$locale, ['code' => 'TEST', 'name_en' => 'Private draft', 'recovery_email' => 'draft@example.test'])
                ->assertRedirect(route('login', ['lang' => $locale]))->assertSessionMissing('_old_input')->assertSessionMissing('errors');
        } finally {
            $armed = false;
        }
        $this->assertTrue($revoked);
        $this->assertSame(0, $this->database->table('departments')->count());
        $this->assertSame(1, $this->database->table('users')->count());
        $this->assertSame(0, $this->database->table('audit_events')->whereIn('event_type', ['department.created', 'user.created'])->count());
    }

    public static function creationForms(): array
    {
        return [['/owner/departments', 'ar'], ['/owner/departments', 'en'], ['/owner/accounts', 'ar'], ['/owner/accounts', 'en']];
    }

    public function test_status_does_not_touch_warning_and_expiry_require_new_login(): void
    {
        $this->signInHttp();
        $before = $this->database->table('user_sessions')->sole();
        $this->clock(1790803330);
        $this->withHeaders(['Accept' => 'application/json']);
        $this->httpRequest('/owner/session-status')->assertOk()->assertJson(['idle_seconds' => 300, 'warning' => true]);
        $this->assertEquals($before, $this->database->table('user_sessions')->sole());
        $this->clock(1790803630);
        $this->httpRequest('/owner/session-status')->assertStatus(401);
        $this->assertNull($this->database->table('user_sessions')->value('revoked_at'));
    }

    public function test_explicit_touch_at_same_timestamp_is_valid_and_absolute_limit_is_not_extended(): void
    {
        $this->signInHttp();
        $this->withHeaders(['Accept' => 'application/json']);
        $this->httpRequest('/owner/activity', [])->assertOk();
        $this->httpRequest('/owner/activity', [])->assertOk();
        $absolute = $this->database->table('user_sessions')->value('absolute_expires_at');
        $this->database->table('user_sessions')->update(['idle_expires_at' => $absolute,
            'last_activity_at' => CarbonImmutable::parse($absolute, 'UTC')->subHour()->format('Y-m-d H:i:s.u')]);
        $this->clock(1790843229);
        $this->httpRequest('/owner/activity', [])->assertOk();
        $this->assertSame($absolute, $this->database->table('user_sessions')->value('idle_expires_at'));
        $this->clock(1790843230);
        $this->httpRequest('/owner/activity', [])->assertStatus(401);
    }

    public function test_session_management_revoke_one_and_all_are_real_audited_writes(): void
    {
        $this->signInHttp();
        $other = $this->store();
        $this->login($other, 1790800060);
        $otherId = $other->get('owner_session')['user_session_id'];
        $this->httpRequest('/owner/sessions?lang=en')->assertOk()->assertSee('127.0.0.1')->assertSee('This session');
        $this->httpRequest('/owner/sessions/'.$otherId.'/revoke', [])->assertRedirect();
        $this->reject(fn () => app(OwnerSessions::class)->current($other));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'session.revoked')->count());
        $this->httpRequest('/owner/sessions/revoke-all', [])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertFalse(session()->has('owner_session'));
        $this->assertSame(0, $this->database->table('user_sessions')->whereNull('revoked_at')->count());
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'session.revoked')->count());
    }

    public function test_logout_is_idempotent_and_does_not_touch_or_revive_session(): void
    {
        $this->signInHttp();
        $before = $this->database->table('user_sessions')->sole();
        $this->clock(1790800300);
        $this->httpRequest('/owner/logout', [])->assertRedirect();
        $this->httpRequest('/owner/logout', [])->assertRedirect();
        $row = $this->database->table('user_sessions')->sole();
        $this->assertSame($before->last_activity_at, $row->last_activity_at);
        $this->assertSame('logout', $row->revocation_reason);
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.logged_out')->count());
    }

    public function test_revoked_session_cannot_be_touched_back_to_life(): void
    {
        $this->signInHttp();
        $this->database->table('user_sessions')->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revoked_by_user_id' => $this->database->table('users')->value('id'), 'revocation_reason' => 'user_revoked']);
        $before = $this->database->table('user_sessions')->sole();
        $this->withHeaders(['Accept' => 'application/json']);
        $this->httpRequest('/owner/activity', [])->assertStatus(401);
        $this->assertEquals($before, $this->database->table('user_sessions')->sole());
    }
}

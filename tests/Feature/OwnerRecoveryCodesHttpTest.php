<?php

namespace Tests\Feature;

use App\Identity\OwnerRecoveryCodes;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\StaffSetupTestCase;

/** Owner backup codes over real HTTP: same-owner session plus current password; raw codes only in the issuing response. */
class OwnerRecoveryCodesHttpTest extends StaffSetupTestCase
{
    private function persisted(): string
    {
        $saved = '';
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            $saved .= file_get_contents($file);
        }

        return $saved.json_encode([$this->database->table('recovery_codes')->get(), $this->database->table('audit_events')->get()]);
    }

    public function test_requires_an_owner_session(): void
    {
        $this->enableHttp();
        $this->httpRequest('/owner/recovery-codes?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/owner/recovery-codes', ['current_password' => $this->password])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
        $this->httpRequest('/owner/recovery-codes/confirm', ['set_version' => '1', 'saved' => '1'])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_saved')->count());
    }

    public function test_issue_shows_codes_once_and_never_replays_them(): void
    {
        $this->signInHttp();
        // First-setup guidance data for the Owner home: no set yet.
        $this->assertSame(0, $this->httpRequest('/owner')->assertOk()->viewData('recoveryCodesRemaining'));
        $page = $this->httpRequest('/owner/recovery-codes')->assertOk();
        $this->assertSame([0, [], 0], [$page->viewData('remaining'), $page->viewData('issuedCodes'), $page->viewData('issuedVersion')]);
        $this->assertSame(['ar', 'rtl'], [$page->viewData('locale'), $page->viewData('direction')]);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        $wrong = 'Not the owner password 2026!';
        $rejected = $this->httpRequest('/owner/recovery-codes', ['current_password' => $wrong])->assertStatus(422)
            ->assertSee(__('credentials.rejected', [], 'ar'))->assertDontSee($wrong);
        $this->assertSame([0, []], [$rejected->viewData('remaining'), $rejected->viewData('issuedCodes')]);
        $this->assertSame(0, $this->database->table('recovery_codes')->count());

        $issued = $this->httpRequest('/owner/recovery-codes?lang=en', ['current_password' => $this->password])->assertOk();
        $codes = $issued->viewData('issuedCodes');
        $this->assertCount(10, $codes);
        $this->assertSame([10, 1, 'en', 'ltr'], [$issued->viewData('remaining'), $issued->viewData('issuedVersion'), $issued->viewData('locale'), $issued->viewData('direction')]);
        $this->assertStringContainsString('no-store', (string) $issued->headers->get('Cache-Control'));
        foreach ($codes as $code) {
            $issued->assertSee($code);
            $this->assertStringNotContainsString($code, $this->persisted());
        }
        $this->assertStringNotContainsString($this->password, $this->persisted());

        // Reloads and language switches show the count only.
        foreach (['/owner/recovery-codes', '/owner/recovery-codes?lang=en'] as $path) {
            $again = $this->httpRequest($path)->assertOk();
            $this->assertSame([10, []], [$again->viewData('remaining'), $again->viewData('issuedCodes')]);
            foreach ($codes as $code) {
                $again->assertDontSee($code);
            }
        }
        $this->assertSame(10, $this->httpRequest('/owner')->assertOk()->viewData('recoveryCodesRemaining'));

        $rotated = $this->httpRequest('/owner/recovery-codes', ['current_password' => $this->password])->assertOk();
        $this->assertSame(2, $rotated->viewData('issuedVersion'));
        $this->assertSame([], array_intersect($codes, $rotated->viewData('issuedCodes')));
        $this->assertSame(10, $this->database->table('recovery_codes')->whereNotNull('revoked_at')->count());
    }

    public function test_malformed_password_input_is_bounded(): void
    {
        $this->signInHttp();
        foreach ([[], ['current_password' => ['x']], ['current_password' => str_repeat('a', 1025)], ['current_password' => "\xC3\x28"]] as $input) {
            $this->httpRequest('/owner/recovery-codes', $input)->assertStatus(422)->assertSee(__('credentials.rejected', [], 'ar'));
        }
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
        // Malformed input never reaches the credential check, so it cannot lock the account.
        $this->assertSame(0, (int) $this->database->table('users')->value('failed_login_attempts'));
    }

    private function saved(): Builder
    {
        return $this->database->table('audit_events')->where('event_type', 'user.recovery_codes_saved');
    }

    private function confirm(array $input): TestResponse
    {
        $response = $this->httpRequest('/owner/recovery-codes/confirm', $input);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        return $response->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_saved_confirmation_carries_only_the_version_and_is_audited_once_per_current_set(): void
    {
        $this->signInHttp();
        $issued = $this->httpRequest('/owner/recovery-codes', ['current_password' => $this->password])->assertOk();
        $codes = $issued->viewData('issuedCodes');
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$issued->getContent());
        $form = (new DOMXPath($document))->query('//form[@action="'.route('owner.recovery-codes.confirm', ['lang' => 'ar']).'"]');
        $this->assertSame(1, $form->length);
        $fields = [];
        foreach ((new DOMXPath($document))->query('.//input', $form->item(0)) as $field) {
            $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        }
        ksort($fields);
        $this->assertSame(['_token', 'saved', 'set_version'], array_keys($fields));
        $this->assertSame(['1', '1'], [$fields['saved'], $fields['set_version']]);
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $form->item(0)->C14N());
        }
        // GET never acknowledges.
        $this->httpRequest('/owner/recovery-codes')->assertOk();
        $this->assertSame(0, $this->saved()->count());

        foreach ([['set_version' => '1'], ['set_version' => '1', 'saved' => 'on'], ['set_version' => '0', 'saved' => '1'], ['set_version' => 'abc', 'saved' => '1'],
            ['set_version' => '1.0', 'saved' => '1'], ['set_version' => ['1'], 'saved' => '1'], ['set_version' => str_repeat('9', 12), 'saved' => '1'], ['set_version' => '7', 'saved' => '1']] as $input) {
            $rejected = $this->confirm($input)->assertStatus(422)->assertSee(__('password_recovery.codes_saved_rejected', [], 'ar'));
            $this->assertSame([10, []], [$rejected->viewData('remaining'), $rejected->viewData('issuedCodes')]);
        }
        $this->assertSame(0, $this->saved()->count());

        foreach ([1, 2] as $repeat) {
            $this->confirm(['set_version' => '1', 'saved' => '1'])->assertRedirect(route('owner.sessions', ['lang' => 'ar']));
        }
        $this->httpRequest('/owner/sessions')->assertOk()->assertSee(__('password_recovery.codes_saved', [], 'ar'));
        $audit = $this->saved()->sole();
        $owner = $this->database->table('users')->first();
        $this->assertSame([(int) $owner->id, 'user', (int) $owner->id], [(int) $audit->actor_user_id, $audit->subject_type, (int) $audit->subject_id]);
        $this->assertNull($audit->before_json);
        $this->assertSame(['set_version' => 1, 'codes' => 10], json_decode($audit->after_json, true));
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $this->persisted());
        }

        // After rotation the old version is stale; a fully spent newest set cannot be confirmed either.
        $this->httpRequest('/owner/recovery-codes', ['current_password' => $this->password])->assertOk();
        $this->confirm(['set_version' => '1', 'saved' => '1'])->assertStatus(422);
        $this->assertSame(1, $this->saved()->count());
        $this->database->table('recovery_codes')->where('set_version', 2)->update(['used_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->confirm(['set_version' => '2', 'saved' => '1'])->assertStatus(422);
        $this->assertSame(1, $this->saved()->count());
        $this->database->table('recovery_codes')->where('set_version', 2)->limit(1)->update(['used_at' => null]);
        $this->confirm(['set_version' => '2', 'saved' => '1'])->assertRedirect(route('owner.sessions', ['lang' => 'ar']));
        $this->assertSame(['set_version' => 2, 'codes' => 1], json_decode($this->saved()->orderByDesc('id')->value('after_json'), true));

        // A stale browser session is sent to login, not acknowledged.
        $this->database->table('user_sessions')->update([
            'revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revoked_by_user_id' => DB::raw('user_id'), 'revocation_reason' => 'user_revoked',
        ]);
        $this->confirm(['set_version' => '2', 'saved' => '1'])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(2, $this->saved()->count());
    }

    public function test_a_staff_session_cannot_confirm_the_owner_set(): void
    {
        $this->activeStaff();
        app(OwnerRecoveryCodes::class)->issue($this->session, $this->password);
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/owner/recovery-codes/confirm', ['set_version' => '1', 'saved' => '1'])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(0, $this->saved()->count());
    }
}

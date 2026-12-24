<?php

namespace Tests\Feature;

use App\Identity\OwnerLogin;
use App\Identity\OwnerSessions;
use App\Identity\OwnPasswordChange;
use App\Identity\PasswordResetConsumption;
use App\Identity\PasswordResetDelivery;
use App\Identity\PasswordResetNoticeDelivery;
use App\Identity\PasswordResetRequests;
use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\StaffVerificationTransport;

/** CRM-PASSWORD-24 on MariaDB: a signed-in user changes only their own password and every session ends (D-133). */
class OwnPasswordChangeTest extends StaffSetupTestCase
{
    private const NEW_PASSWORD = 'A self chosen passphrase 2026!';

    private string $space;

    private string $code;

    private string $current;

    private int $userId;

    private Store $other;

    public static function roles(): array
    {
        return ['owner' => ['owner'], 'employee' => ['employee'], 'head' => ['department_head'], 'hr' => ['hr']];
    }

    /** The account under test, already signed in on another device. */
    private function account(string $role): void
    {
        $this->activeStaff($role === 'owner' ? 'department_head' : $role);
        $this->space = $role === 'owner' ? 'owner' : 'staff';
        if ($role === 'owner') {
            [$this->code, $this->current, $this->other] = [$this->credentials['account_code'], $this->password, $this->session];
        } else {
            [$this->code, $this->current, $this->other] = [$this->staff['account_code'], self::PASSWORD, $this->store()];
            $this->start($this->other, $this->current);
        }
        $this->userId = (int) $this->database->table('users')->where('account_code', $this->code)->value('id');
    }

    private function start(Store $session, string $password): void
    {
        $login = $this->space === 'owner' ? app(OwnerLogin::class) : app(StaffLogin::class);
        $this->assertSame('authenticated', $login->start($session, $this->code, $password, $this->device()));
    }

    private function sessions(): OwnerSessions|StaffSessions
    {
        return $this->space === 'owner' ? app(OwnerSessions::class) : app(StaffSessions::class);
    }

    private function signInBrowser(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk();
        $this->httpRequest('/login?lang=en', ['account_code' => $this->code, 'password' => $this->current])
            ->assertRedirect(route($this->space.'.home', ['lang' => 'en']));
    }

    private function submit(array $data = []): TestResponse
    {
        return $this->httpRequest('/'.$this->space.'/password?lang=en', $data + [
            'current_password' => $this->current, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    private function hash(): string
    {
        return $this->database->table('users')->where('id', $this->userId)->value('password_hash');
    }

    private function live(): int
    {
        return $this->database->table('user_sessions')->where('user_id', $this->userId)->whereNull('revoked_at')->count();
    }

    private function changes(): int
    {
        return $this->database->table('audit_events')->where('event_type', 'user.password_changed')->count()
            + $this->database->table('outbox_events')->where('event_type', OwnPasswordChange::NOTICE_EVENT)->count();
    }

    private function transport(): StaffVerificationTransport
    {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($transport);

        return $transport;
    }

    #[DataProvider('roles')]
    public function test_every_role_changes_only_its_own_password_and_all_sessions_end(string $role): void
    {
        $this->account($role);
        $this->signInBrowser();
        $this->httpRequest('/'.$this->space.'/password?lang=en')->assertOk()->assertSee('data-password-sessions-notice', false);
        $this->assertSame(2, $this->live());
        $others = fn (): array => $this->database->table('users')->where('id', '<>', $this->userId)->orderBy('id')->pluck('password_hash', 'id')->all();
        $before = $others();

        // An account named in the input is ignored.
        $this->submit(['user_id' => array_key_first($before), 'account_code' => 'CR-000000'])
            ->assertRedirect(route('login', ['lang' => 'en']))->assertSessionHas('status', __('account_password.changed', [], 'en'));

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->hash()));
        $this->assertSame($before, $others());
        $this->assertSame(0, $this->live());
        $this->assertSame(2, $this->database->table('user_sessions')->where('user_id', $this->userId)->where('revocation_reason', 'password_changed')->count());
        $this->reject(fn () => $this->sessions()->current($this->other));
        $this->httpRequest('/'.$this->space.'/password?lang=en')->assertRedirect();

        $audit = $this->database->table('audit_events')->where('event_type', 'user.password_changed')->sole();
        $this->assertSame([$this->userId, $this->userId], [(int) $audit->actor_user_id, (int) $audit->subject_id]);
        $this->assertEquals(['password_changed' => true, 'sessions_revoked' => 2, 'reset_tokens_revoked' => 0], json_decode($audit->after_json, true));
        $this->assertSame('audit_events:'.$audit->id, $this->database->table('outbox_events')->where('event_type', OwnPasswordChange::NOTICE_EVENT)->sole()->payload_ref);
        $stored = json_encode([$this->database->table('audit_events')->get(), $this->database->table('outbox_events')->get(), session()->all()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([self::NEW_PASSWORD, $this->current, $this->hash()] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }

        $this->reject(fn () => $this->start($this->store(), $this->current));
        $this->start($this->store(), self::NEW_PASSWORD);
    }

    public function test_invalid_input_changes_nothing_and_is_never_echoed_or_flashed(): void
    {
        $this->account('employee');
        $this->signInBrowser();
        $hash = $this->hash();
        $cases = [
            'current_password' => [['current_password' => ''], ['current_password' => ['array']], ['current_password' => 'A wrong current passphrase!']],
            'password' => [['password' => 'too short', 'password_confirmation' => 'too short'], ['password' => $this->current, 'password_confirmation' => $this->current], ['password' => null]],
            'password_confirmation' => [['password_confirmation' => 'A different passphrase 2026!'], ['password_confirmation' => null]],
        ];
        foreach ($cases as $field => $inputs) {
            foreach ($inputs as $input) {
                $response = $this->submit($input)->assertStatus(422)->assertSee('href="#'.$field.'"', false);
                $session = json_encode(session()->all(), JSON_THROW_ON_ERROR);
                foreach ([self::NEW_PASSWORD, $this->current, 'A wrong current passphrase!', 'A different passphrase 2026!'] as $secret) {
                    $response->assertDontSee($secret);
                    $this->assertStringNotContainsString($secret, $session);
                }
            }
        }
        $this->assertSame([$hash, 2, 0], [$this->hash(), $this->live(), $this->changes()]);
    }

    #[DataProvider('roles')]
    public function test_repeated_wrong_current_passwords_lock_the_check_without_ending_sessions(string $role): void
    {
        $this->account($role);
        $this->signInBrowser();
        $hash = $this->hash();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->submit(['current_password' => 'A wrong current passphrase!'])->assertStatus(422);
        }
        $this->submit()->assertStatus(422)->assertSee(__('account_password.current_rejected', [], 'en'));
        $this->assertSame([$hash, 2, 0], [$this->hash(), $this->live(), $this->changes()]);
    }

    public function test_attempts_are_rate_limited_per_account(): void
    {
        $this->account('employee');
        $this->signInBrowser();
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->submit(['password_confirmation' => 'mismatch'])->assertStatus(422);
        }
        $this->submit()->assertStatus(429);
        $this->assertSame(0, $this->changes());
    }

    public function test_guests_foreign_spaces_and_forged_requests_are_refused(): void
    {
        $this->account('employee');
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk();
        $this->submit()->assertRedirect();
        $this->signInBrowser();
        $this->submit(['_token' => 'invalid'])->assertStatus(419);
        $this->assertNotSame(200, $this->httpRequest('/owner/password?lang=en')->getStatusCode());
        $this->assertSame([2, 0], [$this->live(), $this->changes()]);
    }

    public function test_a_failure_while_saving_rolls_everything_back(): void
    {
        $this->account('employee');
        $this->signInBrowser();
        $hash = $this->hash();
        $failed = false;
        DB::listen(function ($query) use (&$failed): void {
            if (! $failed && str_starts_with($query->sql, 'insert into `outbox_events`')) {
                $failed = true;
                throw new RuntimeException('Synthetic failure');
            }
        });
        $this->submit()->assertStatus(503)->assertSee(__('account_password.unavailable', [], 'en'))->assertDontSee('Synthetic failure');
        $this->assertTrue($failed);
        $this->assertSame([$hash, 2, 0], [$this->hash(), $this->live(), $this->changes()]);
    }

    public function test_a_change_committed_meanwhile_wins_over_the_waiting_request(): void
    {
        $this->account('employee');
        $winner = Hash::make('A concurrent passphrase 2026!');
        // The breach check runs after the current password was accepted and before the user lock.
        Event::listen(RequestSending::class, fn () => $this->database->table('users')->where('id', $this->userId)->update(['password_hash' => $winner]));
        try {
            app(OwnPasswordChange::class)->change($this->other, OwnPasswordChange::STAFF, $this->current, self::NEW_PASSWORD);
            $this->fail('A stale session must not overwrite the committed password.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('login', $error->errors());
        }
        $this->assertSame([$winner, 0], [$this->hash(), $this->changes()]);
    }

    public function test_an_unused_reset_link_stops_working(): void
    {
        $this->account('employee');
        $transport = $this->transport();
        app(PasswordResetRequests::class)->request($this->code);
        app(PasswordResetDelivery::class)->deliverDue();
        $this->assertSame(1, preg_match('/#token=([^\s]+)/', $transport->messages[0]->getTextBody(), $matches));
        app(OwnPasswordChange::class)->change($this->other, OwnPasswordChange::STAFF, $this->current, self::NEW_PASSWORD);
        $this->assertNotNull($this->database->table('password_reset_tokens')->sole()->revoked_at);
        $this->reject(fn () => app(PasswordResetConsumption::class)->consume(rawurldecode($matches[1]), 'Another recovered passphrase 2026!'));
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->hash()));
    }

    public static function notices(): array
    {
        return ['owner-ar' => ['owner', 'ar'], 'owner-en' => ['owner', 'en'], 'staff-ar' => ['employee', 'ar'], 'staff-en' => ['employee', 'en']];
    }

    #[DataProvider('notices')]
    public function test_the_verified_address_gets_one_notice_without_secrets_after_success_only(string $role, string $locale): void
    {
        $this->account($role);
        $this->database->table('users')->where('id', $this->userId)->update(['preferred_locale' => $locale]);
        $transport = $this->transport();
        $deliver = fn (): array => app(PasswordResetNoticeDelivery::class)->deliverDue();
        $this->reject(fn () => app(OwnPasswordChange::class)->change($this->other, $this->space, 'A wrong current passphrase!', self::NEW_PASSWORD));
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $deliver());

        app(OwnPasswordChange::class)->change($this->other, $this->space, $this->current, self::NEW_PASSWORD);
        $this->assertCount(0, $transport->messages);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], $deliver());
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $deliver());
        $this->assertCount(1, $transport->messages);
        $message = $transport->messages[0];
        $this->assertSame($role === 'owner' ? 'owner@example.test' : 'staff@example.test', $message->getTo()[0]->getAddress());
        $this->assertSame(trans('account_password.notice_message', [], $locale), $message->getTextBody());
        $this->assertStringContainsString(trans('identity_mail.change_notice.title', [], $locale), $message->getHtmlBody());
        $this->assertStringNotContainsString('href=', $message->getHtmlBody());
        foreach ([self::NEW_PASSWORD, $this->current, $this->hash()] as $secret) {
            $this->assertStringNotContainsString($secret, $message->getTextBody().$message->getHtmlBody());
        }
    }

    public function test_a_failed_or_ineligible_notice_never_undoes_the_change(): void
    {
        $this->account('employee');
        $transport = $this->transport();
        $transport->duringSend = fn () => throw new RuntimeException('Secret staff@example.test');
        app(OwnPasswordChange::class)->change($this->other, OwnPasswordChange::STAFF, $this->current, self::NEW_PASSWORD);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], app(PasswordResetNoticeDelivery::class)->deliverDue());
        $event = $this->database->table('outbox_events')->where('event_type', OwnPasswordChange::NOTICE_EVENT)->sole();
        $this->assertSame(['unknown', 'smtp_outcome_unknown'], [$event->state, $event->last_safe_error_code]);
        $this->assertStringNotContainsString('staff@example.test', json_encode($event));

        $session = $this->store();
        $this->start($session, self::NEW_PASSWORD);
        app(OwnPasswordChange::class)->change($session, OwnPasswordChange::STAFF, self::NEW_PASSWORD, 'Another chosen passphrase 2026!');
        // An address that is no longer verified when the notice is due gets nothing.
        $this->database->table('users')->where('id', $this->userId)->update(['recovery_email_verified_at' => null]);
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], app(PasswordResetNoticeDelivery::class)->deliverDue());
        $this->assertCount(1, $transport->messages);
        $this->assertTrue(Hash::check('Another chosen passphrase 2026!', $this->hash()));
    }
}

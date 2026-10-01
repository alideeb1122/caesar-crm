<?php

namespace Tests\Feature;

use App\Identity\PermanentPassword;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermanentPasswordPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function errors(mixed $password): array
    {
        $errors = [];
        (new PermanentPassword)->validate('password', $password, function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        return $errors;
    }

    #[DataProvider('invalidPasswords')]
    public function test_local_rejection_never_contacts_the_breach_service(mixed $password, string $error): void
    {
        Http::fake();
        $this->assertSame([__('password_policy.'.$error)], $this->errors($password));
        Http::assertNothingSent();
    }

    public static function invalidPasswords(): array
    {
        return [
            'empty' => ['', 'invalid'],
            'whitespace' => [str_repeat(' ', 15), 'invalid'],
            'invalid utf8' => ["\xFF".str_repeat('a', 15), 'invalid'],
            'non string' => [null, 'invalid'],
            'latin 14' => [str_repeat('a', 14), 'too_short'],
            'arabic 14' => [str_repeat('ق', 14), 'too_short'],
            'byte cap' => [str_repeat('a', 1025), 'too_long'],
        ];
    }

    #[DataProvider('allowedPasswords')]
    public function test_valid_length_and_spaces_have_no_composition_requirement(string $password): void
    {
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(str_repeat('0', 35).':0', 200)]);
        $this->assertSame([], $this->errors($password));
        Http::assertSentCount(1);
    }

    public static function allowedPasswords(): array
    {
        return [
            'latin 15' => [str_repeat('a', 15)],
            'arabic 15' => [str_repeat('ق', 15)],
            'spaces significant' => ['  رحلة القيصر بأمان  '],
            'byte cap inclusive' => [str_repeat('ق', 512)],
        ];
    }

    public function test_only_the_prefix_is_sent_without_identity_or_password(): void
    {
        $password = bin2hex(random_bytes(18));
        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        Http::fake(['api.pwnedpasswords.com/range/'.$prefix => Http::response(str_repeat('0', 35).':0', 200)]);
        $this->assertSame([], $this->errors($password));
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($password, $hash, $prefix): bool {
            $this->assertSame('GET', $request->method());
            $this->assertSame('https://api.pwnedpasswords.com/range/'.$prefix, $request->url());
            $this->assertSame('', $request->body());
            $this->assertTrue($request->hasHeader('Add-Padding', 'true'));
            $wire = $request->url().json_encode($request->headers()).$request->body();
            $this->assertStringNotContainsString($password, $wire);
            $this->assertStringNotContainsString($hash, $wire);

            return true;
        });
    }

    #[DataProvider('breachCounts')]
    public function test_matching_suffix_rejects_a_breach_but_not_zero_padding(string $count, ?string $error): void
    {
        $password = str_repeat('a', 15);
        $suffix = substr(strtoupper(sha1($password)), 5);
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response($suffix.':'.$count."\r\n".str_repeat('0', 35).':0', 200)]);
        $this->assertSame($error === null ? [] : [__('password_policy.'.$error)], $this->errors($password));
    }

    public static function breachCounts(): array
    {
        return ['breached' => ['12', 'breached'], 'padding' => ['0', null]];
    }

    #[DataProvider('unavailableResponses')]
    public function test_untrustworthy_response_never_accepts_a_new_password(string $body, int $status): void
    {
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response($body, $status)]);
        $this->assertSame([__('password_policy.unavailable')], $this->errors(str_repeat('a', 15)));
    }

    public static function unavailableResponses(): array
    {
        return [
            'server error' => ['', 500],
            'not found' => ['', 404],
            'empty success' => ['', 200],
            'bad format' => ['garbage', 200],
            'valid then malformed' => [str_repeat('0', 35).":0\ninvalid", 200],
            'negative count' => [str_repeat('0', 35).':-1', 200],
            'duplicated suffix' => [str_repeat('0', 35).":0\n".str_repeat('0', 35).':1', 200],
        ];
    }

    public function test_connection_failure_is_unavailable_not_breached_or_accepted(): void
    {
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::failedConnection()]);
        $this->assertSame([__('password_policy.unavailable')], $this->errors(str_repeat('a', 15)));
    }

    public function test_redirect_cannot_forward_a_password_prefix_to_another_host(): void
    {
        Http::fake(function ($request, array $options) {
            $this->assertFalse($options['allow_redirects']);

            return Http::response('', 302, ['Location' => 'https://other.example.test/range']);
        });
        $this->assertSame([__('password_policy.unavailable')], $this->errors(str_repeat('a', 15)));
        Http::assertSentCount(1);
    }

    public function test_the_rule_integrates_with_laravel_validation_in_both_languages(): void
    {
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response('', 500)]);
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $validator = Validator::make(['password' => str_repeat('a', 15)], ['password' => ['required', new PermanentPassword]]);
            $this->assertTrue($validator->fails());
            $this->assertSame(__('password_policy.unavailable'), $validator->errors()->first('password'));
            $this->assertNotSame('password_policy.unavailable', $validator->errors()->first('password'));
        }
    }
}

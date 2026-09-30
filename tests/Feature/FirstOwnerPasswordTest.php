<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerPassword;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FirstOwnerPasswordTest extends TestCase
{
    private ConnectionInterface $database;

    private array $credentials;

    private int $counterBefore;

    private string $newPassword;

    private string|false $previousExceptionArgs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousExceptionArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        Http::preventStrayRequests();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('First password persistence requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        config()->set('hashing.argon.memory', 1024);
        config()->set('hashing.argon.time', 1);
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        $this->assertSame(0, $this->database->table('users')->count());
        $this->assertSame(0, $this->database->table('roles')->count());
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->newPassword = ' عبارة عربية '.bin2hex(random_bytes(12)).' ';
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('owner_bootstrap')->where('id', 1)->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $this->counterBefore]);
        }
        ini_set('zend.exception_ignore_args', $this->previousExceptionArgs);
        parent::tearDown();
    }

    private function replacePassword(): void
    {
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $this->newPassword);
    }

    private function rejected(callable $attempt, string $field = 'credentials'): void
    {
        try {
            $attempt();
            $this->fail('Unsafe password transition must be rejected.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            if ($field === 'credentials') {
                $this->assertSame([__('first_password.rejected')], $error->errors()[$field]);
            }
            $this->assertSame([], $error->validator->getData());
            foreach ([$this->credentials['temporary_password'], $this->newPassword] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $error);
                $this->assertStringNotContainsString($secret, $error->getTraceAsString());
                foreach ($error->getTrace() as $frame) {
                    foreach ($frame['args'] ?? [] as $argument) {
                        $this->assertNotSame($secret, $argument);
                    }
                }
            }
            $serviceFrames = array_filter($error->getTrace(), fn ($frame) => ($frame['class'] ?? '') === FirstOwnerPassword::class && $frame['function'] === 'replace');
            $this->assertNotEmpty($serviceFrames, 'Secret test must inspect actual service arguments, not a truncated trace string.');
            foreach ($serviceFrames as $frame) {
                $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][1]);
                $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][2]);
            }
        }
    }

    public function test_password_step_consumes_temporary_credential_without_activating_account(): void
    {
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        $before = $this->database->table('users')->first();
        $this->replacePassword();
        $after = $this->database->table('users')->first();
        $this->assertTrue(Hash::check($this->newPassword, $after->password_hash));
        $this->assertFalse(Hash::check($this->credentials['temporary_password'], $after->password_hash));
        $this->assertSame('argon2id', password_get_info($after->password_hash)['algoName']);
        $this->assertSame(0, (int) $after->must_change_password);
        $this->assertNull($after->temporary_password_expires_at);
        $this->assertNotNull($after->password_changed_at);
        foreach (['status', 'recovery_email_verified_at', 'failed_login_attempts', 'current_role_id', 'current_department_id'] as $field) {
            $this->assertSame($before->$field, $after->$field);
        }
        $this->rejected(fn () => $this->replacePassword());
        $this->rejected(fn () => app(FirstOwnerPassword::class)->replace($after->account_code, $this->newPassword, bin2hex(random_bytes(16))));
        $this->assertEquals($after, $this->database->table('users')->first());
        Http::assertSentCount(1);
    }

    #[DataProvider('ineligibleCredentials')]
    public function test_ineligible_credentials_cannot_change_row_or_call_breach_service(string $variant): void
    {
        switch ($variant) {
            case 'unknown': $this->credentials['account_code'] = 'OWN-999999';
                break;
            case 'wrong_password': $this->credentials['temporary_password'] = bin2hex(random_bytes(24));
                break;
            case 'expired': $this->database->table('users')->update(['temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                break;
            case 'locked': $this->database->table('users')->update(['locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]);
                break;
            case 'suspended': case 'active': $this->database->table('users')->update(['status' => $variant]);
                break;
            case 'terminated': $this->database->table('users')->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null]);
                break;
            case 'wrong_role': $this->database->table('roles')->update(['key' => 'employee']);
                break;
            case 'non_system': $this->database->table('roles')->update(['is_system' => 0]);
                break;
            case 'unlinked': $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
                break;
            case 'consumed': $this->database->table('users')->update(['must_change_password' => 0]);
                break;
        }
        $before = $this->database->table('users')->first();
        $this->rejected(fn () => $this->replacePassword());
        $this->assertEquals($before, $this->database->table('users')->first());
        Http::assertNothingSent();
    }

    public static function ineligibleCredentials(): array
    {
        return array_map(fn ($variant) => [$variant], ['unknown', 'wrong_password', 'expired', 'locked', 'suspended', 'active', 'terminated', 'wrong_role', 'non_system', 'unlinked', 'consumed']);
    }

    #[DataProvider('unsafeNewPasswords')]
    public function test_rejected_new_password_preserves_temporary_credential(string $variant): void
    {
        if ($variant === 'same') {
            $this->newPassword = $this->credentials['temporary_password'];
        } elseif ($variant === 'short') {
            $this->newPassword = bin2hex(random_bytes(4));
        } elseif ($variant === 'whitespace') {
            $this->newPassword = str_repeat(' ', 20);
        } elseif ($variant === 'long') {
            $this->newPassword = str_repeat('x', 1025);
        }
        Http::fake(['api.pwnedpasswords.com/*' => match ($variant) {
            'breached' => Http::response(substr(strtoupper(sha1($this->newPassword)), 5).':1'),
            'timeout' => Http::failedConnection(),
            'http_error' => Http::response('', 503),
            default => Http::response('invalid range'),
        }]);
        $before = $this->database->table('users')->first();
        $this->rejected(fn () => $this->replacePassword(), 'password');
        $this->assertEquals($before, $this->database->table('users')->first());
        if (in_array($variant, ['same', 'short', 'whitespace', 'long'], true)) {
            Http::assertNothingSent();
        } else {
            Http::assertSentCount(1);
        }
    }

    public static function unsafeNewPasswords(): array
    {
        return array_map(fn ($variant) => [$variant], ['same', 'short', 'whitespace', 'long', 'breached', 'timeout', 'http_error', 'malformed']);
    }

    #[DataProvider('securityRaces')]
    public function test_security_change_during_breach_check_cannot_be_overwritten(string $variant): void
    {
        $racingRow = null;
        $raced = false;
        Http::fake(function () use ($variant, &$racingRow, &$raced) {
            if (! $raced) {
                $raced = true;
                if ($variant === 'winner') {
                    app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], bin2hex(random_bytes(16)));
                } else {
                    match ($variant) {
                        'hash' => $this->database->table('users')->update(['password_hash' => Hash::make(bin2hex(random_bytes(16)))]),
                        'status' => $this->database->table('users')->update(['status' => 'suspended']),
                        'lock' => $this->database->table('users')->update(['locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]),
                        'expiry' => $this->database->table('users')->update(['temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6)')]),
                        'role' => $this->database->table('roles')->update(['key' => 'employee']),
                        'guard' => $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]),
                    };
                }
                $racingRow = $this->database->table('users')->first();
            }

            return Http::response(str_repeat('A', 35).':0');
        });
        $this->rejected(fn () => $this->replacePassword());
        $this->assertNotNull($racingRow);
        $this->assertEquals($racingRow, $this->database->table('users')->first());
        Http::assertSentCount($variant === 'winner' ? 2 : 1);
    }

    public static function securityRaces(): array
    {
        return array_map(fn ($variant) => [$variant], ['hash', 'status', 'lock', 'expiry', 'role', 'guard', 'winner']);
    }

    public function test_surrounding_transaction_rejects_before_external_request(): void
    {
        $before = $this->database->table('users')->first();
        $this->database->beginTransaction();
        try {
            $this->expectException(\RuntimeException::class);
            $this->replacePassword();
        } finally {
            $this->database->rollBack();
            $this->assertEquals($before, $this->database->table('users')->first());
            Http::assertNothingSent();
        }
    }
}

<?php

namespace Tests\Support;

use App\Identity\FirstOwnerActivation;
use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerOnboarding;
use App\Identity\FirstOwnerPassword;
use App\Identity\FirstOwnerTotp;
use App\Identity\LoginDevice;
use App\Identity\OwnerLogin;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

abstract class ActiveOwnerTestCase extends TestCase
{
    protected ConnectionInterface $database;

    protected array $credentials;

    protected string $password;

    protected string $secret;

    protected array $recoveryCodes;

    private ?string $httpSessionCookie = null;

    protected Store $session;

    protected string $sessionDirectory;

    private array $countersBefore;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Owner login/session persistence requires isolated MariaDB CI.');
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
        config()->set('session.driver', 'file');
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        foreach (['users', 'roles', 'departments', 'audit_events', 'user_status_changes', 'user_sessions'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
        $this->countersBefore = $this->database->table('account_code_sequences')->pluck('next_value', 'namespace')->all();
        $this->clock(1790800000);
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->password = ' عبارة عربية '.bin2hex(random_bytes(12));
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $this->password);
        $this->database->table('users')->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->sessionDirectory = sys_get_temp_dir().'/crm-owner-login-'.bin2hex(random_bytes(12));
        mkdir($this->sessionDirectory, 0700);
        $this->session = $this->store();
        app(FirstOwnerOnboarding::class)->start($this->session, $this->credentials['account_code'], $this->password);
        $totp = app(FirstOwnerTotp::class);
        $this->secret = $totp->begin($this->session)['secret'];
        $recovery = $totp->confirm($this->session, $this->code(1790800000));
        $this->recoveryCodes = $recovery['codes'];
        $totp->acknowledgeRecoveryCodes($this->session, $recovery['set_version']);
        app(FirstOwnerActivation::class)->activate($this->session);
        $this->clock(1790800030);
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (['audit_events', 'user_status_changes', 'user_sessions', 'recovery_codes', 'user_totp_credentials'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('users')->update(['created_by_user_id' => null, 'previous_user_id' => null]);
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('departments')->delete();
            foreach ($this->countersBefore as $namespace => $counter) {
                $this->database->table('account_code_sequences')->where('namespace', $namespace)->update(['next_value' => $counter]);
            }
            $this->database->statement('SET timestamp = 0');
        }
        if (isset($this->sessionDirectory)) {
            (new Filesystem)->deleteDirectory($this->sessionDirectory);
        }
        Date::setTestNow();
        parent::tearDown();
    }

    protected function store(): Store
    {
        $session = new Store('owner', new FileSessionHandler(new Filesystem, $this->sessionDirectory, 120));
        $session->start();

        return $session;
    }

    protected function clock(int $seconds): void
    {
        $this->database->statement('SET timestamp = '.$seconds);
        Date::setTestNow(Date::createFromTimestampUTC($seconds));
    }

    protected function code(int $seconds): string
    {
        return (new Google2FA)->oathTotp($this->secret, intdiv($seconds, 30));
    }

    protected function device(): LoginDevice
    {
        return new LoginDevice(bin2hex(random_bytes(32)), 'متصفح تجريبي', 'Test browser', '127.0.0.1');
    }

    protected function login(Store $session, int $seconds): string
    {
        $this->clock($seconds);
        app(OwnerLogin::class)->start($session, $this->credentials['account_code'], $this->password);

        return app(OwnerLogin::class)->complete($session, $this->code($seconds), $this->device());
    }

    protected function reject(callable $action): void
    {
        try {
            $action();
            $this->fail('Invalid login or session must be rejected.');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
    }

    protected function enableHttp(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        config()->set('session.encrypt', false);
        config()->set('session.files', $this->sessionDirectory);
        $this->app->instance('env', 'local');
    }

    protected function httpRequest(string $path, ?array $data = null): TestResponse
    {
        $id = $this->httpSessionCookie ?? session()->getId();
        $token = session()->token();
        $this->withCookie(config('session.cookie'), $id);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        app('redirect')->setSession(app('session.store'));
        $response = $data === null ? $this->get($path) : $this->post($path, $data + ['_token' => $token]);
        $cookie = $response->getCookie(config('session.cookie'));
        if ($cookie !== null) {
            $this->httpSessionCookie = $cookie->getValue();
        }

        return $response;
    }

    protected function signInHttp(bool $remember = false): void
    {
        $this->enableHttp();
        $this->httpRequest('/login')->assertOk();
        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => $remember ? '1' : '0'])->assertRedirect();
        $this->httpRequest('/login/verify', ['code' => $this->code(1790800030)])->assertRedirect(route('owner.home', ['lang' => 'ar']));
    }
}

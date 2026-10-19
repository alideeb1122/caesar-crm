<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerEmailDelivery;
use App\Identity\FirstOwnerEmailVerification;
use App\Identity\FirstOwnerOnboarding;
use App\Identity\FirstOwnerPassword;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FirstOwnerEmailDeliveryTest extends TestCase
{
    private ConnectionInterface $database;

    private array $credentials;

    private int $counterBefore;

    private Store $session;

    private string $sessionDirectory;

    private FirstOwnerOnboarding $onboarding;

    private FirstOwnerEmailVerification $email;

    private string $permanentPassword;

    private RecordingVerificationTransport $transport;

    private FirstOwnerEmailDelivery $delivery;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Email challenge persistence requires isolated MariaDB CI.');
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
        foreach (['users', 'roles', 'recovery_email_changes', 'outbox_events'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
        // Freeze both clocks so 59/60 seconds and 3599/3600 seconds are exact boundaries.
        $this->database->statement('SET timestamp = 1790800000');
        Date::setTestNow(Date::createFromTimestampUTC(1790800000));
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->permanentPassword = ' عبارة عربية '.bin2hex(random_bytes(12));
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $this->transport = new RecordingVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
        $this->delivery = app(FirstOwnerEmailDelivery::class);
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $this->permanentPassword);
        $this->sessionDirectory = sys_get_temp_dir().'/crm-email-'.bin2hex(random_bytes(12));
        mkdir($this->sessionDirectory, 0700);
        $this->session = new Store('onboarding', new FileSessionHandler(new Filesystem, $this->sessionDirectory, 120));
        $this->session->start();
        $this->onboarding = app(FirstOwnerOnboarding::class);
        $this->email = app(FirstOwnerEmailVerification::class);
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->permanentPassword);
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            $this->database->table('outbox_events')->delete();
            $this->database->table('recovery_email_changes')->delete();
            $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $this->counterBefore]);
            $this->database->statement('SET timestamp = 0');
        }
        if (isset($this->sessionDirectory)) {
            foreach (glob($this->sessionDirectory.'/*') as $file) {
                unlink($file);
            }
            rmdir($this->sessionDirectory);
        }
        Date::setTestNow();
        parent::tearDown();
    }

    public function test_mints_once_sends_outside_transaction_and_existing_consumer_accepts(): void
    {
        $this->email->request($this->session);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], $this->delivery->deliverDue());
        $token = $this->token();
        $challenge = $this->database->table('recovery_email_changes')->first();
        $this->assertSame(hash('sha256', $token), $challenge->verification_token_hash);
        $this->assertSame(900, (int) $this->database->selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), expires_at) AS remaining FROM recovery_email_changes')->remaining);
        $event = $this->database->table('outbox_events')->first();
        $this->assertSame('completed', $event->state);
        $this->assertSame(1, (int) $event->attempt_count);
        $this->assertNull($event->locked_until);
        $this->assertStringNotContainsString($token, json_encode([$challenge, $event]));
        $message = $this->transport->messages[0];
        $this->assertSame('owner@example.test', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('https://crm.example.test/onboarding/email/verify#token=', $message->getTextBody());
        $this->assertStringContainsString('https://crm.example.test/onboarding/email/verify#token='.$token, $message->getHtmlBody());
        $this->assertStringContainsString('src="cid:', $message->getHtmlBody());
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->delivery->deliverDue());
        $this->assertCount(1, $this->transport->messages);
        $this->email->consume($this->session, $token);
        $this->assertNotNull($this->database->table('users')->value('recovery_email_verified_at'));
        $this->assertGuest();
    }

    public function test_email_command_rejects_log_transport_without_changing_queued_work(): void
    {
        $this->email->request($this->session);
        $before = $this->database->table('outbox_events')->get()->toArray();
        config()->set('mail.default', 'log');
        $this->artisan('identity:deliver-email-verifications', ['--limit' => 1])
            ->expectsOutputToContain('email_delivery_unavailable')->assertExitCode(1);
        $this->assertEquals($before, $this->database->table('outbox_events')->get()->toArray());
        $this->assertCount(0, $this->transport->messages);
    }

    public function test_email_command_delivers_one_eligible_queued_challenge(): void
    {
        $this->email->request($this->session);
        $this->artisan('identity:deliver-email-verifications', ['--limit' => 1])
            ->expectsOutputToContain('"completed":1')->assertExitCode(0);
        $this->assertSame('completed', $this->database->table('outbox_events')->value('state'));
        $this->email->consume($this->session, $this->token());
        $this->assertNotNull($this->database->table('users')->value('recovery_email_verified_at'));
        $this->assertGuest();
    }

    private function token(): string
    {
        $this->assertCount(1, $this->transport->messages);
        $this->assertSame(1, preg_match('/#token=([a-f0-9]{64})/', $this->transport->messages[0]->getTextBody(), $matches));

        return $matches[1];
    }

    #[DataProvider('ineligibleChanges')]
    public function test_ineligible_owner_or_challenge_never_sends(string $change): void
    {
        $this->email->request($this->session);
        match ($change) {
            'email' => $this->database->table('users')->update(['recovery_email' => 'changed@example.test']),
            'status' => $this->database->table('users')->update(['status' => 'suspended']),
            'locked' => $this->database->table('users')->update(['locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]),
            'password' => $this->database->table('users')->update(['must_change_password' => 1, 'password_changed_at' => null, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]),
            'verified' => $this->database->table('users')->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'cancelled' => $this->database->table('recovery_email_changes')->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'bootstrap_link' => $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]),
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], $this->delivery->deliverDue());
        $this->assertCount(0, $this->transport->messages);
        $this->assertNull($this->database->table('recovery_email_changes')->value('verification_token_hash'));
        $this->assertSame('cancelled', $this->database->table('outbox_events')->value('state'));
    }

    public static function ineligibleChanges(): array
    {
        return array_map(fn ($change) => [$change], ['email', 'status', 'locked', 'password', 'verified', 'cancelled', 'bootstrap_link']);
    }

    #[DataProvider('changesBeforeSend')]
    public function test_cancellation_or_account_change_after_claim_is_rechecked_before_transport(string $change): void
    {
        $this->email->request($this->session);
        $cancelled = false;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$cancelled, $change): void {
            if (! $cancelled && $event->connectionName === 'mariadb' && $event->connection->transactionLevel() === 0
                && $this->database->table('outbox_events')->value('state') === 'processing') {
                $cancelled = true;
                match ($change) {
                    'cancelled' => $this->database->table('recovery_email_changes')->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]),
                    'email' => $this->database->table('users')->update(['recovery_email' => 'changed@example.test']),
                    'status' => $this->database->table('users')->update(['status' => 'suspended']),
                };
            }
        });
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], $this->delivery->deliverDue());
        $this->assertTrue($cancelled);
        $this->assertCount(0, $this->transport->messages);
    }

    public static function changesBeforeSend(): array
    {
        return [['cancelled'], ['email'], ['status']];
    }

    public function test_transport_error_is_unknown_redacted_and_never_retried(): void
    {
        $this->email->request($this->session);
        $this->transport->duringSend = function (RawMessage $message): void {
            throw new RuntimeException('password owner@example.test '.$message->toString());
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->delivery->deliverDue());
        $token = $this->token();
        $event = $this->database->table('outbox_events')->first();
        $this->assertSame('smtp_outcome_unknown', $event->last_safe_error_code);
        $this->assertStringNotContainsString($token, json_encode($event));
        $this->assertStringNotContainsString('owner@example.test', json_encode($event));
        $this->delivery->deliverDue();
        $this->assertCount(1, $this->transport->messages);
        $this->email->consume($this->session, $token);
        $this->assertNotNull($this->database->table('users')->value('recovery_email_verified_at'));
    }

    public function test_expired_processing_lease_is_unknown_and_cannot_resend(): void
    {
        $this->email->request($this->session);
        $hash = hash('sha256', bin2hex(random_bytes(32)));
        $this->database->table('recovery_email_changes')->update([
            'verification_token_hash' => $hash, 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND'),
        ]);
        $this->database->table('outbox_events')->update([
            'state' => 'processing', 'attempt_count' => 1, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'),
        ]);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->delivery->deliverDue());
        $this->assertSame($hash, $this->database->table('recovery_email_changes')->value('verification_token_hash'));
        $this->assertSame('lease_expired_after_mint', $this->database->table('outbox_events')->value('last_safe_error_code'));
        $this->delivery->deliverDue();
        $this->assertCount(0, $this->transport->messages);
        $this->database->statement('SET timestamp = 1790800060');
        $this->email->request($this->session);
        $this->assertSame(1, $this->delivery->deliverDue()['completed']);
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_null_transport_result_is_unknown_without_retry(): void
    {
        $this->email->request($this->session);
        $this->transport->returnNull = true;
        $this->assertSame(1, $this->delivery->deliverDue()['unknown']);
        $this->assertSame('smtp_outcome_unknown', $this->database->table('outbox_events')->value('last_safe_error_code'));
        $this->delivery->deliverDue();
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_transport_timeout_mismatch_refuses_before_claim(): void
    {
        $this->email->request($this->session);
        $this->transport->getStream()->setTimeout(60);
        try {
            $this->delivery->deliverDue();
            $this->fail('Actual stream timeout must match configuration.');
        } catch (RuntimeException $error) {
            $this->assertSame('email_delivery_transport_not_allowed', $error->getMessage());
        }
        $this->assertSame('queued', $this->database->table('outbox_events')->value('state'));
        $this->assertCount(0, $this->transport->messages);
    }

    public function test_new_request_during_send_invalidates_old_link_without_duplicate_attempt(): void
    {
        $this->email->request($this->session);
        $this->transport->duringSend = function (): void {
            $this->database->statement('SET timestamp = 1790800060');
            $this->email->request($this->session);
        };
        $this->delivery->deliverDue();
        $old = $this->token();
        try {
            $this->email->consume($this->session, $old);
            $this->fail('Cancelled token must reject.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('email_verification', $error->errors());
        }
        $this->assertSame(['completed', 'queued'], $this->database->table('outbox_events')->orderBy('id')->pluck('state')->all());
        $this->transport->duringSend = null;
        $this->delivery->deliverDue();
        $this->assertCount(2, $this->transport->messages);
        $this->assertSame([1, 1], $this->database->table('outbox_events')->orderBy('id')->pluck('attempt_count')->map(fn ($count) => (int) $count)->all());
    }

    public function test_stale_finalize_cannot_overwrite_unknown(): void
    {
        $this->email->request($this->session);
        $this->transport->duringSend = function (): void {
            $this->database->table('outbox_events')->update(['locked_until' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);
            $this->assertSame(1, $this->delivery->deliverDue()['unknown']);
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->delivery->deliverDue());
        $this->assertSame('unknown', $this->database->table('outbox_events')->value('state'));
        $this->assertCount(1, $this->transport->messages);
    }

    #[DataProvider('invalidConfiguration')]
    public function test_unsafe_transport_and_origin_change_no_state(string $key, mixed $value): void
    {
        $this->email->request($this->session);
        config()->set($key, $value);
        try {
            $this->delivery->deliverDue();
            $this->fail('Unsafe preflight must reject.');
        } catch (RuntimeException $error) {
            $this->assertStringStartsWith('email_delivery_', $error->getMessage());
        }
        $this->assertSame('queued', $this->database->table('outbox_events')->value('state'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('verification_token_hash'));
        $this->assertCount(0, $this->transport->messages);
    }

    public static function invalidConfiguration(): array
    {
        return [
            ['mail.default', 'log'], ['mail.default', 'array'], ['mail.default', 'failover'],
            ['mail.mailers.smtp.timeout', null], ['mail.mailers.smtp.timeout', 300],
            ['app.url', 'http://crm.example.test'], ['app.url', 'https://user@crm.example.test'],
            ['app.url', 'https://crm.example.test/other'], ['app.url', 'https://crm.example.test/?redirect=outside'],
        ];
    }

    public function test_token_expiry_is_not_extended_by_slow_send(): void
    {
        $this->email->request($this->session);
        $this->transport->duringSend = fn () => $this->database->statement('SET timestamp = 1790800005');
        $this->delivery->deliverDue();
        $token = $this->token();
        $this->assertSame(895, (int) $this->database->selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), expires_at) AS remaining FROM recovery_email_changes')->remaining);
        $this->database->statement('SET timestamp = 1790800900');
        Date::setTestNow(Date::createFromTimestampUTC(1790800900));
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->permanentPassword);
        try {
            $this->email->consume($this->session, $token);
            $this->fail('Expired email token must reject.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('email_verification', $error->errors());
        }
        $this->assertNull($this->database->table('users')->value('recovery_email_verified_at'));
    }

    public function test_two_workers_blocked_on_the_same_user_send_exactly_once(): void
    {
        $this->email->request($this->session);
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            require 'tests/Feature/FirstOwnerEmailDeliveryTest.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('mail.default', 'smtp');
            config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
            config()->set('app.url', 'https://crm.example.test');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800000');
            $transport = new Tests\Feature\RecordingVerificationTransport;
            Illuminate\Support\Facades\Mail::mailer('smtp')->setSymfonyTransport($transport);
            $app->make(App\Identity\FirstOwnerEmailDelivery::class)->deliverDue();
            echo count($transport->messages);
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), ['APP_KEY' => config('app.key')], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both email workers must reach the same user lock.');
                }
                usleep(10000);
            }
        } catch (\Throwable $error) {
            foreach ($processes as $process) {
                $process->stop();
            }
            throw $error;
        } finally {
            $this->database->rollBack();
        }
        try {
            $sent = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $sent[] = $process->getOutput();
            }
            sort($sent);
            $this->assertSame(['0', '1'], $sent);
            $this->assertSame(1, (int) $this->database->table('outbox_events')->value('attempt_count'));
            $this->assertSame('completed', $this->database->table('outbox_events')->value('state'));
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}

class RecordingVerificationTransport extends EsmtpTransport
{
    public bool $returnNull = false;

    public array $messages = [];

    public ?Closure $duringSend = null;

    public function __construct()
    {
        parent::__construct('127.0.0.1', 2525);
        $this->getStream()->setTimeout(30);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('Test refuses SMTP inside a transaction.');
        }
        $this->messages[] = $message;
        if ($this->duringSend !== null) {
            ($this->duringSend)($message);
        }

        return $this->returnNull ? null : new SentMessage($message, $envelope ?? Envelope::create($message));
    }
}

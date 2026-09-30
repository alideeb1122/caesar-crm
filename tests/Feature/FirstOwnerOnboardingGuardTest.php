<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerOnboarding;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FirstOwnerOnboardingGuardTest extends TestCase
{
    #[DataProvider('invalidPayloads')]
    public function test_unusable_session_is_cleared_without_querying_a_database(string $variant): void
    {
        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });
        $session = new Store('onboarding', new ArraySessionHandler(120));
        $session->start();
        $session->put('first_owner_onboarding', match ($variant) {
            'missing' => null,
            'scalar' => 'untrusted',
            'wrong-id' => ['user_id' => '1', 'expires_at' => Date::now()->getTimestamp() + 900, 'stamp' => 'untrusted'],
            'wrong-expiry' => ['user_id' => 1, 'expires_at' => 'tomorrow', 'stamp' => 'untrusted'],
            'wrong-stamp' => ['user_id' => 1, 'expires_at' => Date::now()->getTimestamp() + 900, 'stamp' => []],
            'expired' => ['user_id' => 1, 'expires_at' => Date::now()->getTimestamp(), 'stamp' => 'untrusted'],
        });
        $beforeId = $session->getId();
        $beforeToken = $session->token();
        try {
            app(FirstOwnerOnboarding::class)->ownerId($session);
            $this->fail('Invalid session must not reach the database or return an identity.');
        } catch (ValidationException $error) {
            $this->assertSame(['onboarding' => [__('onboarding.reauthenticate')]], $error->errors());
            $this->assertSame([], $error->validator->getData());
            $this->assertFalse($session->has('first_owner_onboarding'));
            $this->assertNotSame($beforeId, $session->getId());
            $this->assertNotSame($beforeToken, $session->token());
            $this->assertSame(0, $queryCount);
        }
    }

    public static function invalidPayloads(): array
    {
        return array_map(fn ($variant) => [$variant], ['missing', 'scalar', 'wrong-id', 'wrong-expiry', 'wrong-stamp', 'expired']);
    }

    public function test_client_side_session_driver_cannot_issue_onboarding(): void
    {
        config()->set('session.driver', 'cookie');
        $session = new Store('onboarding', new ArraySessionHandler(120));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Owner onboarding requires server-side session storage.');
        app(FirstOwnerOnboarding::class)->start($session, 'OWN-0001', bin2hex(random_bytes(24)));
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Tests\TestCase;

class VisaOptionsRateLimitTest extends TestCase
{
    public function test_exhausted_lookup_session_does_not_block_another_staff_session_on_the_same_office_ip(): void
    {
        $makeRequest = function (string $sessionId): Request {
            $request = Request::create('/staff/visa/requests/options?kind=country', server: ['REMOTE_ADDR' => '192.0.2.20']);
            $session = new Store('lookup-rate-test', new ArraySessionHandler(120));
            $session->setId($sessionId);
            $request->setLaravelSession($session);

            return $request;
        };
        $first = $makeRequest(str_repeat('a', 40));
        $second = $makeRequest(str_repeat('b', 40));
        $middleware = app(ThrottleRequests::class);
        $next = fn () => new Response('Synthetic lookup boundary');
        for ($attempt = 0; $attempt < 120; $attempt++) {
            $this->assertSame(200, $middleware->handle($first, $next, 'visa-options')->getStatusCode());
        }
        try {
            $middleware->handle($first, $next, 'visa-options');
            $this->fail('The exhausted session must be throttled.');
        } catch (ThrottleRequestsException $error) {
            $this->assertSame(429, $error->getStatusCode());
        }
        $this->assertSame($first->ip(), $second->ip());
        $this->assertSame(200, $middleware->handle($second, $next, 'visa-options')->getStatusCode());
        // Reloading does not reset the first session's quota.
        $this->expectException(ThrottleRequestsException::class);
        $middleware->handle($makeRequest(str_repeat('a', 40)), $next, 'visa-options');
    }
}

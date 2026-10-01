<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PragmaRX\Google2FA\Google2FA;

class TotpAlgorithmTest extends TestCase
{
    #[DataProvider('rfc6238Sha1Vectors')]
    public function test_library_matches_rfc6238_sha1_vectors(int $seconds, string $expected): void
    {
        $otp = new Google2FA;
        $otp->setOneTimePasswordLength(8);
        // RFC 6238 Appendix B's public test secret, not a real credential.
        $this->assertSame($expected, $otp->oathTotp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv($seconds, 30)));
    }

    public static function rfc6238Sha1Vectors(): array
    {
        return [[59, '94287082'], [1111111109, '07081804'], [1111111111, '14050471'],
            [1234567890, '89005924'], [2000000000, '69279037'], [20000000000, '65353130']];
    }

    public function test_newer_verifier_returns_matched_step_and_rejects_replay_and_outside_window(): void
    {
        $otp = new Google2FA;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([99, 100, 101] as $step) {
            $this->assertSame($step, $otp->verifyKeyNewer($secret, $otp->oathTotp($secret, $step), -1, 1, 100));
        }
        $this->assertFalse($otp->verifyKeyNewer($secret, $otp->oathTotp($secret, 100), 100, 1, 100));
        $this->assertFalse($otp->verifyKeyNewer($secret, $otp->oathTotp($secret, 98), -1, 1, 100));
        $this->assertFalse($otp->verifyKeyNewer($secret, $otp->oathTotp($secret, 102), -1, 1, 100));
    }
}

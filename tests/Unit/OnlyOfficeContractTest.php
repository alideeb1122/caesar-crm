<?php

namespace Tests\Unit;

use App\DepartmentFiles\OnlyOfficeEditor;
use App\DepartmentFiles\OnlyOfficeJwt;
use Tests\TestCase;

/**
 * FIN-ADMIN-FILES ONLYOFFICE contract without a database or Document Server: the token may arrive in the body, in the custom
 * AuthorizationJwt header the existing server is configured with (as the legacy integration reads it) or in the standard
 * Authorization header; every presented token must verify, Basic credentials are ignored, exp/nbf are honoured, and only
 * the configured HTTPS origin may return an edited file. HTTP behaviour is proven in DepartmentFilesHttpTest on MariaDB.
 */
class OnlyOfficeContractTest extends TestCase
{
    private const SECRET = 'a-synthetic-onlyoffice-secret-for-tests-only-1234';

    private function headers(?string $custom, ?string $standard): array
    {
        return ['AuthorizationJwt' => $custom, 'Authorization' => $standard];
    }

    public function test_both_supported_header_conventions_carry_the_signed_payload(): void
    {
        $wrapped = OnlyOfficeJwt::encode(['payload' => ['key' => 'crm-df-k', 'status' => 2]], self::SECRET);
        $direct = OnlyOfficeJwt::encode(['key' => 'crm-df-k', 'status' => 2], self::SECRET);
        foreach ([
            'custom header with Bearer' => $this->headers('Bearer '.$wrapped, null),
            'custom header lower-case bearer' => $this->headers('bearer '.$wrapped, null),
            'custom header raw token (legacy accepts it)' => $this->headers($wrapped, null),
            'standard header' => $this->headers(null, 'Bearer '.$wrapped),
            'custom token with proxy Basic credentials on the standard header' => $this->headers('Bearer '.$wrapped, 'Basic dXNlcjpwYXNz'),
            'direct payload' => $this->headers(null, 'Bearer '.$direct),
            'both headers with valid tokens' => $this->headers('Bearer '.$wrapped, 'Bearer '.$direct),
        ] as $case => $headers) {
            $this->assertSame(['key' => 'crm-df-k', 'status' => 2], OnlyOfficeJwt::fromHeaders($headers, self::SECRET), $case);
        }
    }

    public function test_missing_forged_expired_or_mixed_tokens_are_refused(): void
    {
        $valid = OnlyOfficeJwt::encode(['payload' => ['key' => 'crm-df-k']], self::SECRET);
        $forged = OnlyOfficeJwt::encode(['payload' => ['key' => 'crm-df-k']], str_repeat('x', 48));
        foreach ([
            'nothing' => $this->headers(null, null),
            'empty values' => $this->headers('', ''),
            'Basic only' => $this->headers(null, 'Basic dXNlcjpwYXNz'),
            'raw token on the standard header' => $this->headers(null, $valid),
            'wrong secret' => $this->headers('Bearer '.$forged, null),
            'valid custom but forged standard' => $this->headers('Bearer '.$valid, 'Bearer '.$forged),
            'forged custom but valid standard' => $this->headers('Bearer '.$forged, 'Bearer '.$valid),
            'expired' => $this->headers('Bearer '.OnlyOfficeJwt::encode(['exp' => time() - 5, 'payload' => []], self::SECRET), null),
            'not yet valid' => $this->headers('Bearer '.OnlyOfficeJwt::encode(['nbf' => time() + 600, 'payload' => []], self::SECRET), null),
            'garbage' => $this->headers('Bearer a.b.c', null),
            'oversized' => $this->headers('Bearer '.str_repeat('a', 20000).'.b.c', null),
        ] as $case => $headers) {
            $this->assertNull(OnlyOfficeJwt::fromHeaders($headers, self::SECRET), $case);
        }
        $this->assertNull(OnlyOfficeJwt::decode(OnlyOfficeJwt::encode(['exp' => '9999999999'], self::SECRET), self::SECRET), 'exp must be an integer.');
        $this->assertSame(['nbf' => time() - 1], OnlyOfficeJwt::decode(OnlyOfficeJwt::encode(['nbf' => time() - 1], self::SECRET), self::SECRET));
        $this->assertNull(OnlyOfficeJwt::decode('e30.e30!.sig', self::SECRET), 'Non base64url segments are refused.');
    }

    public function test_editor_needs_https_and_a_strong_secret_and_accepts_only_the_configured_origin(): void
    {
        $editor = fn (): OnlyOfficeEditor => app(OnlyOfficeEditor::class);
        $this->assertFalse($editor()->enabled(), 'Off by default.');
        foreach (['http://docs.example.test', 'https://user:pass@docs.example.test', 'ftp://docs.example.test', 'docs.example.test'] as $server) {
            config()->set('department_files.onlyoffice', ['enabled' => true, 'server_url' => $server, 'jwt_secret' => self::SECRET, 'session_minutes' => 240]);
            $this->assertFalse($editor()->enabled(), $server);
        }
        config()->set('department_files.onlyoffice', ['enabled' => true, 'server_url' => 'https://docs.example.test', 'jwt_secret' => 'short', 'session_minutes' => 240]);
        $this->assertFalse($editor()->enabled(), 'A weak secret keeps the editor off.');
        config()->set('department_files.onlyoffice.jwt_secret', self::SECRET);
        $this->assertTrue($editor()->enabled());

        foreach (['https://docs.example.test/cache/files/x/output.docx?md5=a&expires=1' => true, 'https://DOCS.example.test/cache/out.xlsx' => true,
            'https://docs.example.test:443/cache/out.xlsx' => true, 'http://docs.example.test/cache/out.xlsx' => false, 'https://docs.example.test:8443/cache/out.xlsx' => false,
            'https://docs.example.test.evil.test/out.xlsx' => false, 'https://evil.test/out.xlsx' => false, 'https://user@docs.example.test/out.xlsx' => false,
            '//docs.example.test/out.xlsx' => false, 'file:///etc/passwd' => false] as $url => $accepted) {
            $this->assertSame($accepted, $editor()->fromServer($url), $url);
        }
        $this->assertStringStartsWith('crm-df-', OnlyOfficeEditor::KEY_PREFIX);
        $this->assertDoesNotMatchRegularExpression('/\Aaf/', OnlyOfficeEditor::KEY_PREFIX, 'CRM keys never take the legacy "af" form.');
        $this->assertSame(1, preg_match('/\A[0-9A-Za-z._=-]{1,128}\z/', OnlyOfficeEditor::KEY_PREFIX.str_repeat('f', 40)), 'Within the Document Server key alphabet and length.');
    }
}

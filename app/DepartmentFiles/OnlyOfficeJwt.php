<?php

namespace App\DepartmentFiles;

use JsonException;
use SensitiveParameter;

/** The HS256 tokens ONLYOFFICE Document Server signs and checks with the shared secret; no other algorithm is accepted. */
final class OnlyOfficeJwt
{
    public static function encode(array $payload, #[SensitiveParameter] string $secret): string
    {
        $segments = [self::base64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
            self::base64(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];

        return implode('.', [...$segments, self::base64(hash_hmac('sha256', implode('.', $segments), $secret, true))]);
    }

    /** The verified payload, or null for any malformed, unsigned, wrongly signed or expired token. */
    public static function decode(string $token, #[SensitiveParameter] string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $secret === '') {
            return null;
        }
        try {
            $header = json_decode(self::unbase64($parts[0]), true, 8, JSON_THROW_ON_ERROR);
            $payload = json_decode(self::unbase64($parts[1]), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        $expected = self::base64(hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true));
        if (! is_array($header) || ($header['alg'] ?? null) !== 'HS256' || ! is_array($payload) || ! hash_equals($expected, $parts[2])
            || (isset($payload['exp']) && (! is_int($payload['exp']) || $payload['exp'] < time()))) {
            return null;
        }

        return $payload;
    }

    private static function base64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function unbase64(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}

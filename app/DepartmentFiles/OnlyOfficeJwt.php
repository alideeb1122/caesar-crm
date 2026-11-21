<?php

namespace App\DepartmentFiles;

use JsonException;
use SensitiveParameter;

/** The HS256 tokens ONLYOFFICE Document Server signs and checks with the shared secret; no other algorithm is accepted. */
final class OnlyOfficeJwt
{
    /**
     * The request headers that may carry the Document Server's token. ONLYOFFICE sends the configured header (default
     * "Authorization"); the existing server is configured with "AuthorizationJwt", as the legacy integration reads it, because
     * shared hosting may drop a plain Authorization header before PHP. Both are read, the custom one first.
     */
    public const HEADERS = ['AuthorizationJwt', 'Authorization'];

    private const MAX_LENGTH = 16384;

    public static function encode(array $payload, #[SensitiveParameter] string $secret): string
    {
        $segments = [self::base64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
            self::base64(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];

        return implode('.', [...$segments, self::base64(hash_hmac('sha256', implode('.', $segments), $secret, true))]);
    }

    /** The verified payload, or null for any malformed, unsigned, wrongly signed, expired or not yet valid token. */
    public static function decode(string $token, #[SensitiveParameter] string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $secret === '' || strlen($token) > self::MAX_LENGTH) {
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
            || (isset($payload['exp']) && (! is_int($payload['exp']) || $payload['exp'] < time()))
            || (isset($payload['nbf']) && (! is_int($payload['nbf']) || $payload['nbf'] > time() + 30))) {
            return null;
        }

        return $payload;
    }

    /**
     * The verified payload of the token in the request headers ($headers: name => value, see HEADERS), or null when none is
     * present or any presented token fails. "Bearer " is optional on the custom header, as the legacy integration accepts;
     * on Authorization only a Bearer value counts, so a proxy's Basic credentials are ignored rather than read as a token.
     * A header token wraps the signed fields in "payload" (ONLYOFFICE outgoing requests); a direct payload is accepted too.
     */
    public static function fromHeaders(array $headers, #[SensitiveParameter] string $secret): ?array
    {
        $found = null;
        foreach (self::HEADERS as $name) {
            $value = trim((string) ($headers[$name] ?? ''));
            $bearer = preg_match('/\ABearer\s+(\S+)\z/i', $value, $match) === 1 ? $match[1] : null;
            $token = $bearer ?? ($name === 'Authorization' ? null : ($value === '' ? null : $value));
            if ($token === null) {
                continue;
            }
            $payload = self::decode($token, $secret);
            if ($payload === null) {
                return null;
            }
            $found ??= is_array($payload['payload'] ?? null) ? $payload['payload'] : $payload;
        }

        return $found;
    }

    private static function base64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function unbase64(string $value): string
    {
        $decoded = preg_match('/\A[A-Za-z0-9_-]*\z/', $value) === 1 ? base64_decode(strtr($value, '-_', '+/'), true) : false;

        return $decoded === false ? '' : $decoded;
    }
}

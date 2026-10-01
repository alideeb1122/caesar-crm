<?php

namespace App\Identity;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

final class PermanentPassword implements ValidationRule
{
    public function validate(string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void
    {
        $error = $this->localError($value);
        if ($error !== null) {
            $fail(__($error));

            return;
        }

        $hash = strtoupper(sha1($value));
        $suffixes = $this->breachRange(substr($hash, 0, 5));
        if ($suffixes === null) {
            $fail(__('password_policy.unavailable'));
        } elseif (isset($suffixes[substr($hash, 5)]) && $suffixes[substr($hash, 5)] !== '0') {
            $fail(__('password_policy.breached'));
        }
    }

    private function localError(#[SensitiveParameter] mixed $password): ?string
    {
        if (! is_string($password)) {
            return 'password_policy.invalid';
        }
        if (strlen($password) > 1024) {
            return 'password_policy.too_long';
        }
        if (! mb_check_encoding($password, 'UTF-8') || preg_match('/^\s*$/u', $password)) {
            return 'password_policy.invalid';
        }

        return mb_strlen($password, 'UTF-8') < 15 ? 'password_policy.too_short' : null;
    }

    /** @return array<string, string>|null */
    private function breachRange(string $prefix): ?array
    {
        try {
            $response = Http::withHeaders(['Add-Padding' => 'true', 'User-Agent' => 'Caesar-CRM-password-check'])
                ->accept('text/plain')->connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->get('https://api.pwnedpasswords.com/range/'.$prefix);
        } catch (ConnectionException) {
            // Even the exception URL contains a password-derived prefix; never log it.
            return null;
        }
        if ($response->status() !== 200 || trim($response->body()) === '') {
            return null;
        }

        $suffixes = [];
        foreach (explode("\n", trim($response->body())) as $line) {
            if (! preg_match('/\A([0-9A-F]{35}):(0|[1-9][0-9]*)\z/', rtrim($line, "\r"), $match)) {
                return null;
            }
            if (isset($suffixes[$match[1]])) {
                return null;
            }
            $suffixes[$match[1]] = $match[2];
        }

        return $suffixes;
    }
}

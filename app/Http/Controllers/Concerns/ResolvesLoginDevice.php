<?php

namespace App\Http\Controllers\Concerns;

use App\Identity\LoginDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;

trait ResolvesLoginDevice
{
    private function deviceKey(Request $request): string
    {
        $key = $request->cookie('caesar_device');
        if (! is_string($key) || preg_match('/\A[a-f0-9]{64}\z/D', $key) !== 1) {
            $key = bin2hex(random_bytes(32));
            Cookie::queue(Cookie::make('caesar_device', $key, 525600, '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $key;
    }

    private function device(Request $request): LoginDevice
    {
        $key = $this->deviceKey($request);
        $ua = mb_scrub((string) $request->userAgent());
        $ua = trim((string) preg_replace('/\s+/u', ' ', preg_replace('/\p{C}/u', '', $ua)));
        $ua = mb_substr($ua, 0, 255);
        $platform = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => __('login.unknown_device'),
        };
        $ip = $request->server('REMOTE_ADDR');
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw ValidationException::withMessages(['input' => __('login.invalid_input')]);
        }

        return new LoginDevice($key, mb_substr($platform, 0, 100), $ua === '' ? __('login.unknown_device') : $ua, $ip);
    }
}

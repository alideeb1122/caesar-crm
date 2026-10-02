<?php

namespace Tests\Unit;

use App\Identity\LoginDevice;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LoginDeviceTest extends TestCase
{
    public function test_unicode_metadata_is_trimmed_and_ipv6_is_normalised(): void
    {
        $device = new LoginDevice(str_repeat('a', 64), ' '.str_repeat('م', 100).' ', str_repeat('é', 255), '2001:0db8:0:0:0:0:0:1');
        $this->assertSame(str_repeat('م', 100), $device->deviceName);
        $this->assertSame('2001:db8::1', $device->ipAddress);
        $this->assertSame(str_repeat('é', 255), $device->userAgentSummary);
    }

    // Boundaries: empty/padded, exact/max+1 Unicode characters, invalid UTF-8, controls, hex and IP syntax.
    public static function invalidMetadata(): array
    {
        return [
            'short key' => [str_repeat('a', 63), 'Browser', 'Agent', '127.0.0.1'],
            'uppercase key' => [str_repeat('A', 64), 'Browser', 'Agent', '127.0.0.1'],
            'long key' => [str_repeat('a', 65), 'Browser', 'Agent', '127.0.0.1'],
            'blank name' => [str_repeat('a', 64), '  ', 'Agent', '127.0.0.1'],
            'name max+1' => [str_repeat('a', 64), str_repeat('م', 101), 'Agent', '127.0.0.1'],
            'agent max+1' => [str_repeat('a', 64), 'Browser', str_repeat('é', 256), '127.0.0.1'],
            'blank agent' => [str_repeat('a', 64), 'Browser', '', '127.0.0.1'],
            'control name' => [str_repeat('a', 64), "Browser\n", 'Agent', '127.0.0.1'],
            'control agent' => [str_repeat('a', 64), 'Browser', "Agent\0", '127.0.0.1'],
            'bad UTF-8' => [str_repeat('a', 64), "\xff", 'Agent', '127.0.0.1'],
            'bad IP' => [str_repeat('a', 64), 'Browser', 'Agent', '127.0.0.999'],
            'host not IP' => [str_repeat('a', 64), 'Browser', 'Agent', 'localhost'],
        ];
    }

    #[DataProvider('invalidMetadata')]
    public function test_invalid_metadata_is_rejected(string $key, string $name, string $agent, string $ip): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LoginDevice($key, $name, $agent, $ip);
    }
}

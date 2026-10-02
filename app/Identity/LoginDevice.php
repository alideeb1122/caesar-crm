<?php

namespace App\Identity;

use InvalidArgumentException;
use SensitiveParameter;

final readonly class LoginDevice
{
    public string $deviceName;

    public string $userAgentSummary;

    public string $ipAddress;

    public function __construct(
        #[SensitiveParameter] public string $deviceKey,
        string $deviceName,
        string $userAgentSummary,
        string $ipAddress,
    ) {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $deviceKey) !== 1
            || filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Invalid login device key or IP address.');
        }
        $this->deviceName = $this->text($deviceName, 100);
        $this->userAgentSummary = $this->text($userAgentSummary, 255);
        $this->ipAddress = inet_ntop(inet_pton($ipAddress));
    }

    private function text(string $text, int $maximum): string
    {
        if (! mb_check_encoding($text, 'UTF-8') || preg_match('/\p{C}/u', $text) === 1) {
            throw new InvalidArgumentException('Login device text contains invalid characters.');
        }
        $text = trim($text);
        if ($text === '' || mb_strlen($text, 'UTF-8') > $maximum) {
            throw new InvalidArgumentException('Login device text exceeds its permitted length.');
        }

        return $text;
    }
}

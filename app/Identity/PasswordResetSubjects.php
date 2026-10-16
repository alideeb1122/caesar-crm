<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;

/**
 * The two self-recovery subjects sharing the reset rows: staff by email link (D-241), the bootstrap Owner by email link
 * AND a backup code (D-247). A purpose fixes the eligible query, the security fingerprint and both outbox event types.
 */
final class PasswordResetSubjects
{
    public const STAFF = 'staff';

    public const OWNER = 'owner';

    public function __construct(private readonly StaffSessions $staff, private readonly OwnerSessions $owners) {}

    /** Build before any transaction: both queries refuse to start inside one. */
    public function eligible(string $purpose): Builder
    {
        return match ($purpose) {
            self::STAFF => $this->staff->staff(),
            self::OWNER => $this->owners->owners(),
        };
    }

    public function fingerprint(string $purpose, object $user): string
    {
        return match ($purpose) {
            self::STAFF => $this->staff->fingerprint($user),
            self::OWNER => $this->owners->fingerprint($user),
        };
    }

    public static function requestEvent(string $purpose): string
    {
        return match ($purpose) {
            self::STAFF => PasswordResetRequests::EVENT,
            self::OWNER => PasswordResetRequests::OWNER_EVENT,
        };
    }

    public static function noticeEvent(string $purpose): string
    {
        return match ($purpose) {
            self::STAFF => PasswordResetConsumption::NOTICE_EVENT,
            self::OWNER => PasswordResetConsumption::OWNER_NOTICE_EVENT,
        };
    }

    public static function purposeOfRequest(string $eventType): ?string
    {
        return match ($eventType) {
            PasswordResetRequests::EVENT => self::STAFF,
            PasswordResetRequests::OWNER_EVENT => self::OWNER,
            default => null,
        };
    }
}

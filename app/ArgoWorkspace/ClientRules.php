<?php

namespace App\ArgoWorkspace;

use Carbon\CarbonImmutable;

/**
 * ARGO-SPACE-2: the original Argo client calculations, shared by the sales workspace and the directory filters so both
 * count the same clients. Pure: a client is any object with the argo_clients columns; dates are Y-m-d strings.
 *
 * - Days and months follow the original clock (Asia/Dubai).
 * - Completed: the stage equals "Completed" or "Completed Active" ignoring case and outer spaces. No default stage
 *   matches; a signed contract is not Completed.
 * - Activity: the manual status wins; unset, the last issue within 30 days is active, 31-90 declining, older dormant, and
 *   no last issue "not issued".
 */
final class ClientRules
{
    public const ZONE = 'Asia/Dubai';

    public const SEGMENTS = ['never', 'active', 'declining', 'dormant'];

    /** The original directory activity filter, in order: manual status first, then the issue segments. */
    public const ACTIVITY_FILTERS = ['Active', 'Inactive', 'never', 'active', 'declining', 'dormant'];

    /** The original insight routes into the directory. */
    public const SCOPES = ['completed', 'completedActive', 'all', 'new', 'issued', 'active', 'inactive'];

    public static function today(): string
    {
        return CarbonImmutable::now(self::ZONE)->format('Y-m-d');
    }

    public static function completed(object $client): bool
    {
        return in_array(mb_strtolower(trim((string) $client->stage)), ['completed', 'completed active'], true);
    }

    public static function segment(object $client, string $today): string
    {
        if ($client->last_issue_on === null || $client->last_issue_on === '') {
            return 'never';
        }
        $days = intdiv(strtotime($today.' 00:00:00 UTC') - strtotime(substr((string) $client->last_issue_on, 0, 10).' 00:00:00 UTC'), 86400);

        return match (true) {
            $days <= 30 => 'active',
            $days <= 90 => 'declining',
            default => 'dormant',
        };
    }

    public static function active(object $client, string $today): bool
    {
        return $client->activity_status === 'active' || ($client->activity_status !== 'inactive' && self::segment($client, $today) === 'active');
    }

    /** active / inactive (manual), active_issue (from the last issue) or unspecified, as the original activity label. */
    public static function activityLabel(object $client, string $today): string
    {
        return match (true) {
            $client->activity_status === 'active' => 'active',
            $client->activity_status === 'inactive' => 'inactive',
            self::active($client, $today) => 'active_issue',
            default => 'unspecified',
        };
    }

    /** Joined: registered inside the from/to window when either is set, otherwise in the selected month. */
    public static function joined(object $client, string $month, ?string $from, ?string $to): bool
    {
        $registered = $client->registered_on === null ? '' : substr((string) $client->registered_on, 0, 10);
        if ($registered === '') {
            return false;
        }
        if ($from !== null || $to !== null) {
            return ($from === null || $registered >= $from) && ($to === null || $registered <= $to);
        }

        return str_starts_with($registered, $month);
    }

    /** @param array<int, true> $issued ids of clients with tickets in the selected month */
    public static function inScope(object $client, string $scope, string $month, ?string $from, ?string $to, array $issued, string $today): bool
    {
        return match ($scope) {
            'new' => self::joined($client, $month, $from, $to),
            'completed' => self::completed($client),
            'completedActive' => self::completed($client) && self::active($client, $today),
            'active' => self::active($client, $today),
            'inactive' => $client->activity_status === 'inactive',
            'issued' => isset($issued[(int) $client->id]),
            default => true,
        };
    }

    public static function inActivity(object $client, string $filter, string $today): bool
    {
        return match ($filter) {
            'Active' => self::active($client, $today),
            'Inactive' => $client->activity_status === 'inactive',
            default => self::segment($client, $today) === $filter,
        };
    }

    public static function month(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1 ? $value : null;
    }

    public static function previousMonth(string $month): string
    {
        return CarbonImmutable::createFromFormat('Y-m-d', $month.'-15', 'UTC')->subMonthNoOverflow()->format('Y-m');
    }

    /** @return list<string> the six months ending with $month, oldest first */
    public static function sixMonths(string $month): array
    {
        $months = [$month];
        for ($i = 1; $i < 6; $i++) {
            array_unshift($months, self::previousMonth($months[0]));
        }

        return $months;
    }
}

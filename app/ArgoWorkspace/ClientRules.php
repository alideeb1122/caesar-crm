<?php

namespace App\ArgoWorkspace;

use Carbon\CarbonImmutable;

/**
 * ARGO-SPACE-2: the original Argo client calculations, shared by the sales workspace and the directory filters so both
 * count the same clients. Pure: a client is any object with the argo_clients columns; dates are Y-m-d strings.
 *
 * - Days and months follow the original clock (Asia/Dubai).
 * - Completed (ARGO-CLOSE-20): the relationship is complete from the first issue on, so the stages "أول إصدار" and
 *   "متابعة الاستخدام" count, and so do the legacy stored values "Completed" and "Completed Active" ignoring case and outer
 *   spaces. A signed contract or a lost client is not Completed.
 * - Activity (ARGO-CLOSE-20): a valid last issue (not after today) decides: within 0-30 days inclusive active, 31-90
 *   declining, older dormant, all three from the issue history. Only without a valid last issue does the stored manual
 *   status apply, marked as manual. A future last issue is not history: it is the "invalid" segment and never active.
 */
final class ClientRules
{
    public const ZONE = 'Asia/Dubai';

    public const SEGMENTS = ['never', 'active', 'declining', 'dormant', 'invalid'];

    /** Stages that mean the first issue happened, compared ignoring case and outer spaces. */
    public const COMPLETED = ['أول إصدار', 'متابعة الاستخدام', 'completed', 'completed active'];

    /** The original directory activity filter, in order: the derived status first, then the issue segments. */
    public const ACTIVITY_FILTERS = ['Active', 'Inactive', 'never', 'active', 'declining', 'dormant', 'invalid'];

    /** The original insight routes into the directory. */
    public const SCOPES = ['completed', 'completedActive', 'all', 'new', 'issued', 'active', 'inactive'];

    public static function today(): string
    {
        return CarbonImmutable::now(self::ZONE)->format('Y-m-d');
    }

    public static function completed(object $client): bool
    {
        return in_array(mb_strtolower(trim((string) $client->stage)), self::COMPLETED, true);
    }

    /** Whether a stored issue date is history: a date that is not after today. */
    public static function issued(mixed $date, string $today): bool
    {
        return $date !== null && $date !== '' && substr((string) $date, 0, 10) <= $today;
    }

    public static function segment(object $client, string $today): string
    {
        if ($client->last_issue_on === null || $client->last_issue_on === '') {
            return 'never';
        }
        if (! self::issued($client->last_issue_on, $today)) {
            return 'invalid';
        }
        $days = intdiv(strtotime($today.' 00:00:00 UTC') - strtotime(substr((string) $client->last_issue_on, 0, 10).' 00:00:00 UTC'), 86400);

        return match (true) {
            $days <= 30 => 'active',
            $days <= 90 => 'declining',
            default => 'dormant',
        };
    }

    /** @return array{0: ?string, 1: ?string} the status (active, inactive or null) and its source (issue, manual or null) */
    public static function activity(object $client, string $today): array
    {
        $segment = self::segment($client, $today);
        if (in_array($segment, ['active', 'declining', 'dormant'], true)) {
            return [$segment === 'active' ? 'active' : 'inactive', 'issue'];
        }

        return in_array($client->activity_status, ClientFields::ACTIVITY, true) ? [$client->activity_status, 'manual'] : [null, null];
    }

    public static function active(object $client, string $today): bool
    {
        return self::activity($client, $today)[0] === 'active';
    }

    public static function inactive(object $client, string $today): bool
    {
        return self::activity($client, $today)[0] === 'inactive';
    }

    /** active_issue, inactive_issue, active_manual, inactive_manual or unspecified: the shown activity and where it comes from. */
    public static function activityLabel(object $client, string $today): string
    {
        [$status, $source] = self::activity($client, $today);

        return $status === null ? 'unspecified' : $status.'_'.$source;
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
            'inactive' => self::inactive($client, $today),
            'issued' => isset($issued[(int) $client->id]),
            default => true,
        };
    }

    public static function inActivity(object $client, string $filter, string $today): bool
    {
        return match ($filter) {
            'Active' => self::active($client, $today),
            'Inactive' => self::inactive($client, $today),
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

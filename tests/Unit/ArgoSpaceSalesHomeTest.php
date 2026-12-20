<?php

namespace Tests\Unit;

use App\ArgoWorkspace\ClientRules;
use App\ArgoWorkspace\SalesHome;
use PHPUnit\Framework\TestCase;

/**
 * ARGO-SPACE-2 calculations of the original sales workspace without a database: Completed matching, the 30/90-day activity
 * segments and manual status (ARGO-CLOSE-20: first issue completes, issue history before manual status), the joined window that never changes the month's performance, missing versus zero, the six
 * growth months, priorities and the pulse. Scoped inputs are ArgoSpaceClientsTest's on MariaDB.
 */
class ArgoSpaceSalesHomeTest extends TestCase
{
    private const TODAY = '2026-12-18';

    private static function client(int $id, array $values = []): object
    {
        return (object) ($values + ['id' => $id, 'name' => 'Client '.$id, 'stage' => 'عميل محتمل', 'activity_status' => null, 'registered_on' => null,
            'first_issue_on' => null, 'last_issue_on' => null]);
    }

    private static function metric(int $client, string $month, int $tickets, ?float $revenue = null): object
    {
        return (object) ['client_id' => $client, 'month' => $month, 'tickets' => $tickets, 'revenue' => $revenue];
    }

    /** ARGO-CLOSE-20: completion starts at the first issue; the legacy stored values still count; signing or losing does not. */
    public function test_completed_starts_at_the_first_issue_and_keeps_the_legacy_values(): void
    {
        foreach (['أول إصدار', ' متابعة الاستخدام ', 'Completed', ' completed ', 'COMPLETED ACTIVE', 'Completed Active'] as $stage) {
            $this->assertTrue(ClientRules::completed(self::client(1, ['stage' => $stage])), $stage);
        }
        foreach (['عميل محتمل', 'تم التعاقد', 'تمويل الرصيد', 'مفقود', 'Complete', 'Completed  Active', 'Completed-Active'] as $stage) {
            $this->assertFalse(ClientRules::completed(self::client(1, ['stage' => $stage])), $stage);
        }
    }

    /** ARGO-CLOSE-20: a valid last issue decides (0-30 days inclusive active); a manual status applies only without one; a future issue is never activity. */
    public function test_activity_follows_valid_issue_history_before_a_manual_status(): void
    {
        $at = fn (?string $last, ?string $status = null): object => self::client(1, ['last_issue_on' => $last, 'activity_status' => $status]);
        $this->assertSame('never', ClientRules::segment($at(null), self::TODAY));
        $this->assertSame('active', ClientRules::segment($at(self::TODAY), self::TODAY), 'today, 0 days');
        $this->assertSame('active', ClientRules::segment($at('2026-11-18'), self::TODAY), '30 days');
        $this->assertSame('declining', ClientRules::segment($at('2026-11-17'), self::TODAY), '31 days');
        $this->assertSame('declining', ClientRules::segment($at('2026-09-19'), self::TODAY), '90 days');
        $this->assertSame('dormant', ClientRules::segment($at('2026-09-18'), self::TODAY), '91 days');
        foreach (['2026-12-19', '2099-01-01'] as $future) {
            $this->assertSame('invalid', ClientRules::segment($at($future), self::TODAY), $future);
            $this->assertFalse(ClientRules::active($at($future), self::TODAY), 'a future issue is not recent activity');
        }
        $this->assertTrue(ClientRules::active($at('2026-12-01', 'inactive'), self::TODAY), 'a stale manual inactive never hides a recent issue');
        $this->assertFalse(ClientRules::active($at('2026-01-01', 'active'), self::TODAY), 'a stale manual active never hides an old issue');
        $this->assertTrue(ClientRules::inactive($at('2026-11-17'), self::TODAY));
        $this->assertTrue(ClientRules::active($at(null, 'active'), self::TODAY), 'manual active without any issue');
        $this->assertTrue(ClientRules::active($at('2099-01-01', 'active'), self::TODAY), 'manual status is the fallback when the issue date needs review');
        $this->assertSame('active_issue', ClientRules::activityLabel($at('2026-12-01', 'inactive'), self::TODAY));
        $this->assertSame('inactive_issue', ClientRules::activityLabel($at('2026-01-01'), self::TODAY));
        $this->assertSame('active_manual', ClientRules::activityLabel($at(null, 'active'), self::TODAY));
        $this->assertSame('inactive_manual', ClientRules::activityLabel($at(null, 'inactive'), self::TODAY));
        $this->assertSame('unspecified', ClientRules::activityLabel($at(null), self::TODAY));
    }

    /** ARGO-CLOSE-20: the cards, the directory scopes and the activity filters count the same clients. */
    public function test_cards_scopes_and_filters_agree_on_completed_and_active(): void
    {
        $clients = [self::client(1, ['stage' => 'أول إصدار', 'last_issue_on' => '2026-12-18']), self::client(2, ['stage' => 'متابعة الاستخدام', 'last_issue_on' => '2026-11-17']),
            self::client(3, ['stage' => 'Completed Active', 'activity_status' => 'active']), self::client(4, ['stage' => 'تم التعاقد', 'last_issue_on' => '2026-12-10']),
            self::client(5, ['stage' => 'أول إصدار', 'last_issue_on' => '2099-01-01', 'first_issue_on' => '2099-01-01'])];
        $cards = SalesHome::build($clients, [], [], '2026-12', null, null, 'never', 'tickets', self::TODAY);
        $this->assertSame([4, 2], [$cards['cards']['completed'], $cards['cards']['completedActive']]);
        foreach (['completed' => [1, 2, 3, 5], 'completedActive' => [1, 3], 'active' => [1, 3, 4], 'inactive' => [2]] as $scope => $ids) {
            $this->assertSame($ids, array_column(array_values(array_filter($clients, fn (object $client): bool => ClientRules::inScope($client, $scope, '2026-12', null, null, [], self::TODAY))), 'id'), $scope);
        }
        $this->assertSame([1, 3, 4], array_column(array_values(array_filter($clients, fn (object $client): bool => ClientRules::inActivity($client, 'Active', self::TODAY))), 'id'));
        $this->assertSame([5], array_column(array_values(array_filter($clients, fn (object $client): bool => ClientRules::inActivity($client, 'invalid', self::TODAY))), 'id'));
        $this->assertContains(5, array_column($cards['pulse']['clients'], 'id'), 'a future first issue still awaits its first issue');
    }

    public function test_six_cards_keep_order_and_missing_performance_is_null_not_zero(): void
    {
        $clients = [self::client(1, ['stage' => 'Completed', 'last_issue_on' => '2026-12-10']), self::client(2, ['stage' => 'completed active', 'activity_status' => 'inactive']),
            self::client(3, ['registered_on' => '2026-12-02'])];
        $home = SalesHome::build($clients, [], [], '2026-12', null, null, 'all', 'tickets', self::TODAY);
        $this->assertSame(['completed', 'completedActive', 'all', 'new', 'issued', 'performance'], array_keys($home['cards']));
        $this->assertSame(['completed' => 2, 'completedActive' => 1, 'all' => 3, 'new' => 1, 'issued' => null, 'performance' => null], $home['cards']);
        $this->assertNull($home['chart']['current']);
        $this->assertSame([null, null, null, null, null, null], array_column($home['chart']['series'], 'value'));

        $recorded = SalesHome::build($clients, [self::metric(1, '2026-12', 0)], [], '2026-12', null, null, 'all', 'tickets', self::TODAY);
        $this->assertSame(0, $recorded['cards']['performance'], 'a recorded zero is zero');
        $this->assertSame(0, $recorded['cards']['issued']);
    }

    public function test_issuing_clients_are_distinct_with_tickets_and_the_joined_window_leaves_performance_alone(): void
    {
        $clients = [self::client(1, ['registered_on' => '2026-10-05']), self::client(2, ['registered_on' => '2026-12-01']), self::client(3, ['registered_on' => '2026-12-31'])];
        $metrics = [self::metric(1, '2026-12', 4), self::metric(2, '2026-12', 0), self::metric(3, '2026-12', 6), self::metric(1, '2026-11', 9)];
        $month = SalesHome::build($clients, $metrics, [], '2026-12', null, null, 'all', 'tickets', self::TODAY);
        $window = SalesHome::build($clients, $metrics, [], '2026-12', '2026-10-01', '2026-12-01', 'all', 'tickets', self::TODAY);
        $this->assertSame(2, $month['cards']['new']);
        $this->assertSame(2, $window['cards']['new'], 'October and 1 December, not 31 December');
        $this->assertSame(1, SalesHome::build($clients, $metrics, [], '2026-12', '2026-12-02', null, 'all', 'tickets', self::TODAY)['cards']['new'], 'open-ended window');
        foreach ([$month, $window] as $home) {
            $this->assertSame(2, $home['cards']['issued']);
            $this->assertSame(10, $home['cards']['performance']);
        }
    }

    public function test_growth_covers_six_months_and_revenue_comes_only_from_visible_profits(): void
    {
        $metrics = [self::metric(1, '2026-07', 2, 100.0), self::metric(2, '2026-07', 3, null), self::metric(1, '2026-12', 5, 50.5), self::metric(1, '2026-06', 99, 999.0)];
        $home = SalesHome::build([self::client(1), self::client(2)], $metrics, [], '2026-12', null, null, 'all', 'revenue', self::TODAY);
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], array_column($home['chart']['series'], 'month'));
        $this->assertSame([100.0, null, null, null, null, 50.5], array_column($home['chart']['series'], 'value'));
        $this->assertSame(50.5, $home['chart']['current']);
        $this->assertSame(100.0, $home['chart']['series'][0]['height']);
        $this->assertSame(0, $home['chart']['series'][1]['height'], 'a month without records draws no bar');
        $zero = SalesHome::build([self::client(1)], [self::metric(1, '2026-12', 0)], [], '2026-12', null, null, 'all', 'tickets', self::TODAY);
        $this->assertSame(3, $zero['chart']['series'][5]['height'], 'a recorded zero keeps the minimum bar');
        $this->assertNull(SalesHome::summary([self::metric(2, '2026-07', 3, null)], '2026-07')['revenue'], 'hidden profits never become zero');
        $this->assertSame(['2026-01', '2025-12'], [ClientRules::previousMonth('2026-02'), ClientRules::previousMonth('2026-01')]);
        $this->assertSame('2026-02', ClientRules::previousMonth('2026-03'), 'no day overflow from the 31st');
    }

    public function test_priorities_and_pulse_follow_the_original_lists(): void
    {
        $followups = [(object) ['due_on' => '2026-12-20'], (object) ['due_on' => '2026-12-18'], (object) ['due_on' => '2026-12-01'], (object) ['due_on' => '2026-12-18']];
        $clients = [];
        for ($id = 1; $id <= 7; $id++) {
            $clients[] = self::client($id, ['first_issue_on' => $id <= 2 ? '2026-01-01' : null, 'last_issue_on' => $id === 1 ? '2026-01-01' : ($id === 2 ? '2026-12-10' : null)]);
        }
        $home = SalesHome::build($clients, [], $followups, '2026-12', null, null, 'never', 'tickets', self::TODAY);
        $this->assertSame(['open' => 4, 'late' => 1, 'today' => 2], array_diff_key($home['priorities'], ['first' => true]));
        $this->assertSame(['2026-12-01', '2026-12-18', '2026-12-18'], array_column($home['priorities']['first'], 'due_on'));
        $this->assertSame(['all' => 7, 'active' => 1, 'never' => 5, 'dormant' => 1], $home['pulse']['counts']);
        $this->assertSame([3, 4, 5, 6, 7], array_column($home['pulse']['clients'], 'id'), 'the first five awaiting a first issue');
    }

    public function test_directory_scopes_match_the_sales_cards(): void
    {
        $client = self::client(4, ['stage' => 'Completed', 'activity_status' => 'active', 'registered_on' => '2026-12-03']);
        foreach (['completed', 'completedActive', 'active', 'new', 'issued', 'all'] as $scope) {
            $this->assertTrue(ClientRules::inScope($client, $scope, '2026-12', null, null, [4 => true], self::TODAY), $scope);
        }
        $this->assertFalse(ClientRules::inScope($client, 'inactive', '2026-12', null, null, [], self::TODAY));
        $this->assertFalse(ClientRules::inScope($client, 'issued', '2026-12', null, null, [], self::TODAY));
        $this->assertTrue(ClientRules::inActivity($client, 'Active', self::TODAY));
        $this->assertTrue(ClientRules::inActivity($client, 'never', self::TODAY));
        $this->assertNull(ClientRules::month('2026-13'));
    }
}

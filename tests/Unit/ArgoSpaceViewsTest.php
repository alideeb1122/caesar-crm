<?php

namespace Tests\Unit;

use App\ArgoWorkspace\ArgoPermissions;
use App\ArgoWorkspace\ClientDirectory;
use App\ArgoWorkspace\Reach;
use App\ArgoWorkspace\SalesHome;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ARGO-SPACE-2 screens with synthetic data and no database, in Arabic and English: the sales workspace order, the missing
 * "—", the revenue switch only with profits, the menu by permission, the directory cards and table, the profile with hidden
 * profits, the 22-field form, the stage board, the follow-up centre and "My day". Access and persistence are
 * ArgoSpaceClientsTest's and ArgoSpaceDailyPlanTest's on MariaDB.
 */
class ArgoSpaceViewsTest extends TestCase
{
    private const TODAY = '2026-12-18';

    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function render(string $view, string $uri, string $area, string $locale, Reach $reach, array $data): string
    {
        app()->setLocale($locale);
        $request = Request::create($uri, 'GET');
        $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
        $this->app->instance('request', $request);
        $user = (object) ['id' => 7, 'display_name_ar' => 'نور', 'display_name_en' => 'Nour', 'account_code' => 'CR-000007'];

        return view('argo-space.'.$view, $data + [
            'workspaceRole' => $area, 'workspaceUser' => $user, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'reach' => $reach,
            'languageUrl' => '/x', 'errors' => (new ViewErrorBag)->put('default', new MessageBag),
            'space' => fn (string $name, array $parameters = []): string => route($area.'.argo-space.'.$name, $parameters + ['lang' => $locale]),
            'number' => fn ($value): string => $value === null ? '—' : rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.'),
        ])->render();
    }

    private static function staff(array $permissions, string $template = 'sales_supervisor', string $scope = 'team'): Reach
    {
        return Reach::staff(7, [['scope' => $scope, 'branch_id' => 3, 'team_id' => $scope === 'team' ? 30 : null, 'template_key' => $template, 'permissions' => $permissions]]);
    }

    private static function client(array $values = []): object
    {
        return (object) ($values + ['id' => 5, 'name' => 'وكالة النور', 'external_id' => '00123', 'agency_code' => 'AG-7', 'type' => 'وكالة سفر', 'stage' => 'Completed Active',
            'country' => 'العراق', 'city' => null, 'branch_id' => 3, 'team_id' => 30, 'owner_name' => 'سارة', 'assigned_user_id' => 7, 'source' => null, 'parent_id' => null,
            'contact' => 'Ali', 'phone' => null, 'email' => null, 'priority' => 'عالية', 'registered_on' => '2026-12-02', 'contracted_on' => null, 'first_issue_on' => null,
            'last_issue_on' => null, 'followup_on' => '2026-12-01', 'reason' => null, 'notes' => null, 'activity_status' => null, 'version' => 2, 'updated_at' => '2026-12-17 10:00:00',
            'branch' => 'Erbil', 'team' => 'Team A', 'assignee' => 'Nour']);
    }

    private function home(Reach $reach, bool $revenue): array
    {
        return SalesHome::build([self::client()], [], [], '2026-12', null, null, 'all', 'tickets', self::TODAY)
            + ['revenue' => $revenue, 'partialRevenue' => false, 'today' => self::TODAY];
    }

    #[DataProvider('locales')]
    public function test_the_owner_sales_workspace_keeps_the_original_order_and_missing_figures(string $locale): void
    {
        $html = $this->render('home', '/owner/argo-space', 'owner', $locale, Reach::owner(1), ['home' => $this->home(Reach::owner(1), true), 'month' => '2026-12',
            'from' => null, 'to' => null, 'reversed' => false, 'grants' => [], 'pageTitle' => 'x']);
        preg_match_all('/data-insight="([a-zA-Z]+)"/', $html, $cards);
        $this->assertSame(['completed', 'completedActive', 'all', 'new', 'issued', 'performance'], $cards[1]);
        $this->assertSame(3, substr_count($html, '<strong>—</strong>'), 'issuing clients, tickets and the month summary without records');
        $this->assertStringContainsString(route('owner.argo-access.index', ['lang' => $locale]), $html);
        $this->assertStringContainsString('metric=revenue', $html, 'the Owner may switch to revenue');
        $this->assertStringContainsString(e(route('owner.argo-space.followups', ['filter' => 'late', 'lang' => $locale])), $html);
        $this->assertStringContainsString(__('argo_home.pulse.segments.never', [], $locale), $html);
        $this->assertStringContainsString('dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"', $html);
        $this->assertStringNotContainsString('argo_home.', $html);
        $this->assertStringNotContainsString('argo_clients.', $html);
    }

    #[DataProvider('locales')]
    public function test_staff_without_profits_get_no_revenue_switch_and_a_menu_by_permission(string $locale): void
    {
        $reach = self::staff(ArgoPermissions::TEMPLATES['sales_employee']['base'], 'sales_employee');
        $html = $this->render('home', '/staff/argo-space', 'staff', $locale, $reach, ['home' => $this->home($reach, false), 'month' => '2026-12', 'from' => null, 'to' => null,
            'reversed' => false, 'grants' => [['role' => 'Sales A', 'branch' => 'Erbil', 'team' => 'Team A', 'permissions' => ['see']]], 'pageTitle' => 'x']);
        $this->assertStringNotContainsString('metric=revenue', $html);
        $this->assertStringContainsString('Sales A · Erbil · Team A', $html);
        $this->assertStringContainsString(route('staff.argo-space.clients', ['lang' => $locale]), $html);
        $this->assertStringContainsString(route('staff.argo-space.access', ['lang' => $locale]), $html);
        $this->assertStringNotContainsString(route('staff.argo-space.daily', ['lang' => $locale]), $html, 'no daily plan without an operations department');
        $this->assertStringNotContainsString('argo-access', $html, 'staff never get the Owner access screens');
    }

    #[DataProvider('locales')]
    public function test_directory_cards_and_table_follow_the_reader_permissions(string $locale): void
    {
        $reach = self::staff(['see', 'edit', 'add']);
        $client = self::client();
        $filters = ['q' => null, 'type' => null, 'stage' => null, 'country' => null, 'owner_name' => null, 'branch_id' => null, 'source' => null, 'priority' => null,
            'segment' => null, 'scope' => 'completedActive', 'month' => '2026-12', 'from' => null, 'to' => null, 'sort' => 'name'];
        $directory = ['clients' => [$client], 'total' => 1, 'all' => 3, 'page' => 1, 'pages' => 1, 'options' => ClientDirectory::options([$client]), 'branches' => [3 => 'Erbil']];
        foreach (['cards', 'table'] as $layout) {
            $html = $this->render('clients.index', '/staff/argo-space/clients', 'staff', $locale, $reach, ['directory' => $directory, 'filters' => $filters, 'layout' => $layout,
                'today' => self::TODAY, 'pageTitle' => 'x']);
            $this->assertStringContainsString('وكالة النور', $html);
            $this->assertStringContainsString(route('staff.argo-space.clients.edit', ['client' => 5, 'lang' => $locale]), $html);
            $this->assertStringContainsString(route('staff.argo-space.clients.create', ['lang' => $locale]), $html);
            $this->assertStringContainsString('<option value="Completed Active"', $html, 'a custom stage in the data is a filter value');
            $this->assertStringContainsString(__('argo_clients.showing', ['shown' => 1, 'total' => 3], $locale), $html);
            $this->assertStringNotContainsString('argo_clients.', $html);
        }
        $this->assertStringContainsString(__('argo_clients.late', [], $locale), $html, 'an overdue next follow-up');
    }

    #[DataProvider('locales')]
    public function test_the_profile_hides_profits_and_shows_history(string $locale): void
    {
        $reach = self::staff(['see', 'edit', 'task']);
        $html = $this->render('clients.show', '/staff/argo-space/clients/5', 'staff', $locale, $reach, ['client' => self::client(['reason' => 'تأخر التمويل']), 'parent' => null,
            'children' => [(object) ['id' => 6, 'name' => 'فرع النور']], 'notes' => [(object) ['body' => 'اتصال أول', 'author' => 'Nour', 'created_at' => '2026-12-17 09:30:00.000000']],
            'followups' => [(object) ['id' => 9, 'title' => 'متابعة العقد', 'owner_name' => null, 'due_on' => '2026-12-20', 'done_at' => null, 'results' => null]],
            'events' => [(object) ['action' => 'stage', 'detail' => 'تفاوض', 'actor' => 'Nour', 'created_at' => '2026-12-17 09:00:00.000000']],
            'metrics' => ['known' => true, 'tickets' => 12, 'gmv' => null, 'revenue' => null], 'can' => ['edit' => true, 'task' => true, 'metrics' => false, 'money' => false],
            'today' => self::TODAY, 'pageTitle' => 'x']);
        $this->assertSame(2, substr_count($html, __('argo_clients.hidden', [], $locale)), 'GMV and revenue stay hidden');
        $this->assertStringContainsString('<strong>12</strong>', $html);
        $this->assertStringContainsString('2026-12-17 09:30 UTC', $html);
        $this->assertStringContainsString(route('staff.argo-space.followups.create', ['client' => 5, 'lang' => $locale]), $html);
        $this->assertStringContainsString(route('staff.argo-space.clients.note', ['client' => 5, 'lang' => $locale]), $html);
        $this->assertStringNotContainsString(route('staff.argo-space.clients.metric', ['client' => 5, 'lang' => $locale]), $html);
        $this->assertStringContainsString(__('argo_clients.events.stage', ['detail' => $locale === 'en' ? 'Negotiation' : 'تفاوض'], $locale), $html);
        foreach (['00123', 'AG-7', 'Team A', 'Nour', 'فرع النور', 'تأخر التمويل'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('argo_clients.', $html);
    }

    #[DataProvider('locales')]
    public function test_the_form_lists_the_original_fields_and_locks_assignment_without_permission(string $locale): void
    {
        $reach = self::staff(['see', 'edit']);
        $html = $this->render('clients.form', '/staff/argo-space/clients/5/edit', 'staff', $locale, $reach, ['client' => self::client(), 'assigns' => false,
            'places' => [['id' => 3, 'name' => 'Erbil', 'teams' => [['id' => 30, 'name' => 'Team A']]]], 'assignees' => [], 'parents' => [['id' => 6, 'name' => 'فرع النور']],
            'options' => [], 'pageTitle' => 'x']);
        preg_match_all('/for="argo-([a-z_]+)"/', $html, $labels);
        $this->assertSame(['name', 'external_id', 'type', 'stage', 'country', 'city', 'branch_id', 'team_id', 'owner_name', 'assigned_user_id', 'source', 'parent_id', 'contact', 'phone',
            'email', 'priority', 'registered_on', 'contracted_on', 'first_issue_on', 'last_issue_on', 'followup_on', 'reason', 'notes', 'agency_code', 'activity_status'], $labels[1]);
        foreach (['branch_id', 'team_id', 'assigned_user_id', 'owner_name'] as $locked) {
            $this->assertStringNotContainsString('name="'.$locked.'"', $html, $locked.' is not editable without assign');
        }
        $this->assertStringContainsString('<option value="Completed Active" selected', $html, 'the custom stage stays selectable');
        $this->assertStringContainsString('name="version" value="2"', $html);
    }

    #[DataProvider('locales')]
    public function test_the_stage_board_and_follow_up_centre_render_with_permissions(string $locale): void
    {
        $reach = self::staff(['see', 'edit', 'task']);
        $client = self::client();
        $html = $this->render('clients.pipeline', '/staff/argo-space/clients/pipeline', 'staff', $locale, $reach, ['clients' => [$client],
            'stages' => ClientDirectory::stages([$client]), 'canEdit' => fn (): bool => true, 'pageTitle' => 'x']);
        $this->assertSame(10, substr_count($html, 'class="card argo-board-column"'), 'nine original stages and the custom one');
        $this->assertStringContainsString(route('staff.argo-space.clients.change', ['client' => 5, 'lang' => $locale]), $html);
        $rows = [(object) ['id' => 9, 'client_id' => 5, 'client_name' => 'وكالة النور', 'title' => 'متابعة', 'owner_name' => 'سارة', 'assignee' => 'Nour', 'due_on' => '2026-12-01',
            'priority' => 'عالية', 'done_at' => null, 'results' => "سطر\nسطر", 'version' => 1]];
        $html = $this->render('followups.index', '/staff/argo-space/followups', 'staff', $locale, $reach, ['rows' => $rows, 'filter' => 'open', 'q' => '',
            'counts' => ['open' => 1, 'late' => 1, 'today' => 0], 'manages' => [5 => true], 'today' => self::TODAY, 'pageTitle' => 'x']);
        $this->assertStringContainsString(__('argo_clients.followups.late_done', [], $locale), $html);
        $this->assertStringContainsString(route('staff.argo-space.followups.done', ['followup' => 9, 'lang' => $locale]), $html);
        $this->assertStringNotContainsString('argo_clients.', $html);
    }

    #[DataProvider('locales')]
    public function test_my_day_keeps_missing_tickets_and_shows_outcomes_by_permission(string $locale): void
    {
        $reach = self::staff(ArgoPermissions::TEMPLATES['reservations_employee']['base'], 'reservations_employee');
        $task = (object) ['id' => 4, 'department' => 'reservations', 'branch' => 'Erbil', 'assignee' => 'Nour', 'label' => 'مراجعة الحجوزات المعلقة ومهل الإصدار',
            'notes' => null, 'status' => 'open', 'version' => 1, 'can_update' => true];
        $plan = ['tasks' => [$task], 'total' => 1, 'done' => 0, 'blocked' => 0, 'completion' => 0, 'tickets' => null, 'team' => null];
        $html = $this->render('daily', '/staff/argo-space/daily', 'staff', $locale, $reach, ['plan' => $plan, 'day' => self::TODAY, 'department' => null, 'branch' => null,
            'departments' => ['reservations'], 'branches' => [3 => 'Erbil'], 'creates' => true, 'planDepartments' => ['reservations'], 'planBranches' => [3 => 'Erbil'],
            'planDepartment' => 'reservations', 'assignees' => [7 => 'Nour'], 'pageTitle' => 'x']);
        $this->assertStringContainsString('<strong dir="ltr">0%</strong>', $html);
        $this->assertStringContainsString('<strong dir="ltr">—</strong>', $html, 'recorded tickets are missing, not zero');
        $this->assertStringContainsString(e(__('argo_home.daily.production_missing', [], $locale)), $html);
        $this->assertSame(2, substr_count($html, route('staff.argo-space.daily.outcome', ['task' => 4, 'lang' => $locale])));
        $this->assertStringContainsString(route('staff.argo-space.daily.store', ['lang' => $locale]), $html);
        $this->assertStringNotContainsString(__('argo_home.daily.team', [], $locale), $html, 'no team table for an employee');
        $this->assertStringNotContainsString(route('staff.argo-space.clients', ['lang' => $locale]), $html, 'no client menu in reservations');
        $this->assertStringNotContainsString('argo_home.', $html);
    }
}

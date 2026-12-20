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
        $request->setLaravelSession($this->app['session.store']);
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
            'last_issue_on' => null, 'followup_on' => null, 'next_due' => '2026-12-01', 'reason' => null, 'notes' => null, 'activity_status' => null, 'version' => 2, 'updated_at' => '2026-12-17 10:00:00',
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

    /** ARGO-CLOSE-20: the next date is the earliest open task; a legacy profile date is marked, never overdue; an empty directory reads differently from no results. */
    #[DataProvider('locales')]
    public function test_directory_marks_legacy_dates_and_tells_an_empty_directory_from_an_empty_search(string $locale): void
    {
        $reach = self::staff(['see', 'edit', 'add']);
        $legacy = self::client(['id' => 6, 'name' => 'وكالة قديمة', 'next_due' => null, 'followup_on' => '2026-11-01']);
        $filters = array_fill_keys(['q', 'type', 'stage', 'country', 'owner_name', 'branch_id', 'source', 'priority', 'segment', 'scope', 'from', 'to'], null) + ['month' => '2026-12', 'sort' => 'name'];
        $page = fn (array $clients, int $all, string $layout): string => $this->render('clients.index', '/staff/argo-space/clients', 'staff', $locale, $reach, ['directory' => ['clients' => $clients,
            'total' => count($clients), 'all' => $all, 'page' => 1, 'pages' => 1, 'options' => ClientDirectory::options($clients), 'branches' => []], 'filters' => $filters,
            'layout' => $layout, 'today' => self::TODAY, 'pageTitle' => 'x']);
        foreach (['cards', 'table'] as $layout) {
            $html = $page([$legacy], 1, $layout);
            $this->assertStringContainsString(__('argo_clients.legacy_date', [], $locale), $html);
            $this->assertStringNotContainsString('argo-overdue', $html, 'a legacy date has no task, so it is never overdue');
            $this->assertStringContainsString(e(__('argo_clients.activity_labels.unspecified', [], $locale)), $html);
            $this->assertStringContainsString('data-argo-empty="base"', $page([], 0, $layout));
            $this->assertStringNotContainsString('data-argo-empty="base"', $page([], 3, $layout));
        }
        $this->assertStringContainsString(__('argo_clients.no_results', [], $locale), $page([], 3, 'cards'));
        $this->assertStringContainsString(__('argo_clients.empty_base', [], $locale), $page([], 0, 'cards'));
    }

    /** ARGO-CLOSE-20: activity reads with its source, and a future issue date is flagged for review instead of counting as active. */
    #[DataProvider('locales')]
    public function test_cards_show_the_activity_source_and_flag_a_future_issue(string $locale): void
    {
        $reach = self::staff(['see']);
        $html = $this->render('clients.show', '/staff/argo-space/clients/5', 'staff', $locale, $reach, ['client' => self::client(['last_issue_on' => '2099-01-01', 'activity_status' => 'inactive']),
            'parent' => null, 'children' => [], 'notes' => [], 'followups' => [], 'events' => [], 'metrics' => ['known' => false, 'tickets' => 0, 'gmv' => null, 'revenue' => null],
            'can' => ['edit' => false, 'task' => false, 'metrics' => false, 'money' => false], 'today' => self::TODAY, 'pageTitle' => 'x']);
        $this->assertStringContainsString(e(__('argo_clients.activity_labels.inactive_manual', [], $locale)), $html);
        $this->assertStringContainsString(e(__('argo_clients.activity_filters.invalid', [], $locale)), $html);
        $this->assertStringContainsString($locale === 'ar' ? 'مكتمل ونشط' : 'Completed Active', $html, 'the legacy stage is labelled');
        $this->assertStringNotContainsString('Agency Code', $html);
    }

    #[DataProvider('locales')]
    public function test_the_profile_hides_profits_and_shows_history(string $locale): void
    {
        $reach = self::staff(['see', 'edit', 'task']);
        $html = $this->render('clients.show', '/staff/argo-space/clients/5', 'staff', $locale, $reach, ['client' => self::client(['reason' => 'تأخر التمويل']), 'parent' => null,
            'children' => [(object) ['id' => 6, 'name' => 'فرع النور']], 'notes' => [(object) ['body' => 'اتصال أول', 'author' => 'Nour', 'created_at' => '2026-12-17 09:30:00.000000']],
            'followups' => [(object) ['id' => 9, 'title' => 'متابعة العقد', 'owner_name' => null, 'due_on' => '2026-12-20', 'done_at' => null, 'results' => null, 'version' => 3]],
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
        $this->assertStringContainsString(route('staff.argo-space.followups.done', ['followup' => 9, 'lang' => $locale]), $html, 'an open task completes from the profile');
        $this->assertStringContainsString('<span dir="ltr">2026-12-01</span><span class="badge argo-overdue">', $html, 'the next date is the earliest open task');
        $this->assertStringNotContainsString('legacy=1', $html);
        $this->assertStringNotContainsString('argo_clients.', $html);

        $legacy = $this->render('clients.show', '/staff/argo-space/clients/5', 'staff', $locale, $reach, ['client' => self::client(['next_due' => null, 'followup_on' => '2026-11-01']),
            'parent' => null, 'children' => [], 'notes' => [], 'followups' => [], 'events' => [], 'metrics' => ['known' => false, 'tickets' => 0, 'gmv' => null, 'revenue' => null],
            'can' => ['edit' => true, 'task' => true, 'metrics' => false, 'money' => false], 'today' => self::TODAY, 'pageTitle' => 'x']);
        $this->assertStringContainsString(e(route('staff.argo-space.followups.create', ['client' => 5, 'legacy' => 1, 'lang' => $locale])), $legacy, 'a legacy date converts only on request');
        $this->assertStringContainsString(__('argo_clients.legacy_date', [], $locale), $legacy);
    }

    #[DataProvider('locales')]
    public function test_the_form_lists_the_original_fields_and_locks_assignment_without_permission(string $locale): void
    {
        $reach = self::staff(['see', 'edit']);
        $html = $this->render('clients.form', '/staff/argo-space/clients/5/edit', 'staff', $locale, $reach, ['client' => self::client(), 'assigns' => false,
            'places' => [['id' => 3, 'name' => 'Erbil', 'whole' => false, 'teams' => [['id' => 30, 'name' => 'Team A']]]], 'assignees' => [], 'parents' => [['id' => 6, 'name' => 'فرع النور']],
            'options' => [], 'tasks' => false, 'today' => self::TODAY, 'pageTitle' => 'x']);
        preg_match_all('/for="argo-([a-z_]+)"/', $html, $labels);
        // ARGO-CLOSE-20: every original field stays, grouped as identity, responsibility, contact, dates and more.
        $this->assertSame(['name', 'external_id', 'agency_code', 'type', 'stage', 'country', 'city', 'branch_id', 'team_id', 'owner_name', 'assigned_user_id', 'source', 'parent_id',
            'contact', 'phone', 'email', 'priority', 'registered_on', 'contracted_on', 'first_issue_on', 'last_issue_on', 'followup_on', 'activity_status', 'reason', 'notes'], $labels[1]);
        $this->assertSame(5, substr_count($html, 'class="argo-form-section"'));
        foreach (['branch_id', 'team_id', 'assigned_user_id', 'owner_name', 'followup_on'] as $locked) {
            $this->assertStringNotContainsString('name="'.$locked.'"', $html, $locked.' is not editable here');
        }
        $this->assertStringContainsString('<option value="Completed Active" selected', $html, 'the custom stage stays selectable');
        $this->assertStringContainsString('name="version" value="2"', $html);
        $this->assertStringContainsString(e(__('argo_clients.next_followup', [], $locale)), $html, 'an edit points to the follow-up tasks');
        foreach (['argo_clients.', 'Agency Code', 'alert alert-info'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString(__('argo_clients.fields.activity_status', [], $locale), $html);
    }

    /**
     * ARGO-CLOSE-20, ARGO-QA-19 item 1: a team grant without the whole branch preselects its sole team and requires a team;
     * several branches tag their teams for the branch filter; a rejected save keeps the input and names the team field.
     */
    #[DataProvider('locales')]
    public function test_the_add_form_defaults_the_sole_team_and_shows_the_team_error_on_its_field(string $locale): void
    {
        $reach = self::staff(ArgoPermissions::TEMPLATES['sales_employee']['base'], 'sales_employee');
        $form = fn (array $places, array $data = []): string => $this->render('clients.form', '/staff/argo-space/clients/create', 'staff', $locale, $reach, $data + ['client' => null,
            'assigns' => false, 'places' => $places, 'assignees' => [], 'parents' => [], 'options' => [], 'tasks' => true, 'today' => self::TODAY, 'pageTitle' => 'x']);
        $erbil = ['id' => 3, 'name' => 'Erbil', 'whole' => false, 'teams' => [['id' => 30, 'name' => 'Team A']]];
        $html = $form([$erbil]);
        $this->assertMatchesRegularExpression('/<select[^>]*name="team_id"[^>]*required/', $html, 'a team is required without the whole branch');
        $this->assertStringContainsString('<option value="30" data-branch="3" selected>Team A</option>', $html, 'the sole team is chosen');
        $this->assertStringContainsString('<option value="">'.e(__('argo_clients.choose_team', [], $locale)).'</option>', $html);
        $this->assertStringContainsString('<option value="3" data-whole="0" selected>Erbil</option>', $html);
        $this->assertStringContainsString('name="followup_on"', $html, 'a date may create the first task');
        $this->assertStringContainsString(e(__('argo_clients.hints.followup_on', [], $locale)), $html);

        $homs = ['id' => 4, 'name' => 'Homs', 'whole' => true, 'teams' => [['id' => 40, 'name' => 'Team H'], ['id' => 41, 'name' => 'Team I']]];
        $html = $form([$erbil, $homs]);
        $this->assertStringContainsString('<option value="40" data-branch="4" >Team H · Homs</option>', $html, 'teams name their branch and carry it for the filter');
        $this->assertStringContainsString('data-whole="1"', $html);

        $this->app['session.store']->flashInput(['branch_id' => '4', 'team_id' => '41', 'name' => 'Rejected']);
        $errors = (new ViewErrorBag)->put('default', new MessageBag(['team_id' => [__('argo_clients.errors.team_required', [], $locale)]]));
        $html = $form([$erbil, $homs], ['errors' => $errors]);
        $this->assertStringContainsString('<option value="4" data-whole="1" selected>Homs</option>', $html, 'the rejected branch comes back');
        $this->assertStringContainsString('<option value="41" data-branch="4" selected>', $html, 'the rejected team comes back');
        $this->assertStringContainsString('id="argo-team_id-error">'.e(__('argo_clients.errors.team_required', [], $locale)).'</div>', $html);
        $this->assertMatchesRegularExpression('/name="team_id"[^>]*aria-describedby="argo-team_id-hint argo-team_id-error" aria-invalid="true"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*name="team_id"[^>]*required/', $html, 'the whole branch is granted there');
        $this->assertStringContainsString('value="Rejected"', $html);
        $this->assertStringNotContainsString('argo_clients.', $html);

        $html = $form([$erbil], ['tasks' => false]);
        $this->assertStringNotContainsString('name="followup_on"', $html, 'no date without task permission');
    }

    #[DataProvider('locales')]
    public function test_the_stage_board_and_follow_up_centre_render_with_permissions(string $locale): void
    {
        $reach = self::staff(['see', 'edit', 'task']);
        $client = self::client();
        $html = $this->render('clients.pipeline', '/staff/argo-space/clients/pipeline', 'staff', $locale, $reach, ['clients' => [$client],
            'stages' => ClientDirectory::stages([$client]), 'canEdit' => fn (): bool => true, 'today' => self::TODAY, 'pageTitle' => 'x']);
        $this->assertStringContainsString('<span class="badge argo-overdue">', $html, 'the board shows the same next task as the directory');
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

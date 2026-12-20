<?php

namespace Tests\Feature;

use App\ArgoWorkspace\AccessGrants;
use App\ArgoWorkspace\AccessPlaces;
use App\ArgoWorkspace\AccessRoles;
use App\ArgoWorkspace\ClientCommands;
use App\ArgoWorkspace\ClientDirectory;
use App\ArgoWorkspace\FollowUps;
use App\ArgoWorkspace\Reach;
use App\ArgoWorkspace\WorkspaceAccess;
use App\Identity\OwnerSessions;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\AttendanceTestCase;

/**
 * ARGO-SPACE-2 client directory over real Owner and staff accounts and MariaDB with synthetic data only: assigned-only versus
 * team versus branch reach in lists, counts, profiles and writes; revoked grants and suspended accounts; assignment at both
 * places with a receiver in scope; separate unique external id and agency code; parents; hidden profits; follow-ups; and the
 * HTTP screens. "seller" and "peer" are team sales employees, "lead" their supervisor, "staff" (VISA head) works in Erbil.
 */
class ArgoSpaceClientsTest extends AttendanceTestCase
{
    private array $places = [];

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('argo_clients')->update(['parent_id' => null]);
            foreach (['argo_daily_tasks', 'argo_client_events', 'argo_client_metrics', 'argo_client_followups', 'argo_client_notes', 'argo_clients'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('argo_access_changes')->update(['undone_by_change_id' => null]);
            $this->database->table('argo_access_changes')->whereNotNull('undoes_change_id')->delete();
            foreach (['argo_access_changes', 'argo_grants', 'argo_roles', 'argo_teams', 'argo_branches'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    private int $fixtureOwner;

    private function company(): void
    {
        $this->recorder('department_head');
        $this->fixtureOwner = (int) app(OwnerSessions::class)->current($this->session)->id;
        $sales = $this->department('SALES');
        foreach (['seller', 'peer', 'lead'] as $name) {
            $this->member($name, 'employee', $sales);
        }
        $places = app(AccessPlaces::class);
        $this->places['homs'] = $places->createBranch($this->session, ['name_ar' => 'حمص', 'name_en' => 'Homs']);
        $this->places['erbil'] = $places->createBranch($this->session, ['name_ar' => 'أربيل', 'name_en' => 'Erbil']);
        $this->places['a'] = $places->createTeam($this->session, ['branch_id' => $this->places['homs'], 'name_ar' => 'فريق أ', 'name_en' => 'Team A']);
        $this->places['b'] = $places->createTeam($this->session, ['branch_id' => $this->places['homs'], 'name_ar' => 'فريق ب', 'name_en' => 'Team B']);
        $this->grant('seller', 'sales_employee', 'a');
        $this->grant('peer', 'sales_employee', 'a');
        $this->grant('lead', 'sales_supervisor', 'a');
        $this->grant('staff', 'sales_manager', 'erbil', ['money']);
    }

    /** A role from the template (with optional extras) granted at a team ("a", "b") or branch ("homs", "erbil"). */
    private function grant(string $actor, string $template, string $place, array $optional = []): int
    {
        $roles = app(AccessRoles::class);
        $role = $roles->blank($template);
        $role['name_ar'] .= ' '.$actor;
        $role['name_en'] .= ' '.$actor;
        $role['permissions'] = [...$role['permissions'], ...$optional];
        $roleId = $roles->save($this->session, $role + ['preview_token' => $roles->preview($this->session, $role, null)['token']], null);
        $team = in_array($place, ['a', 'b'], true);
        $input = ['role_id' => $roleId, 'branch_id' => $team ? $this->places['homs'] : $this->places[$place], 'team_id' => $team ? $this->places[$place] : null, 'reason' => 'تكليف'];
        $grants = app(AccessGrants::class);

        return $grants->save($this->session, $this->actors[$actor]['id'], $input + ['preview_token' => $grants->preview($this->session, $this->actors[$actor]['id'], $input, null)['token']], null);
    }

    private function ownerId(): int
    {
        return $this->fixtureOwner;
    }

    private function reach(string $actor): Reach
    {
        return $actor === 'owner' ? Reach::owner($this->ownerId()) : app(WorkspaceAccess::class)->reach($this->actors[$actor]['id']);
    }

    private function save(string $actor, array $input, ?int $id = null): int
    {
        $reach = $this->reach($actor);
        $user = $actor === 'owner' ? $this->ownerId() : $this->actors[$actor]['id'];

        return $this->database->transaction(fn (): int => app(ClientCommands::class)->save($reach, $user, 'Actor '.$actor, $input, $id));
    }

    private function homsClient(string $name, string $assignee, string $team = 'a', array $extra = []): int
    {
        return $this->save('owner', $extra + ['name' => $name, 'branch_id' => $this->places['homs'], 'team_id' => $this->places[$team], 'assigned_user_id' => $this->actors[$assignee]['id']]);
    }

    private function refusedField(string $field, callable $action): void
    {
        try {
            $this->database->transaction($action);
            $this->fail('Accepted a refused '.$field);
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    private function httpStatus(int $status, callable $action): void
    {
        try {
            $this->database->transaction($action);
            $this->fail('Expected HTTP '.$status);
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    /** @return list<string> */
    private function names(string $actor): array
    {
        return array_column(app(ClientDirectory::class)->visible($this->reach($actor)), 'name');
    }

    public function test_assigned_only_employees_never_see_or_count_a_colleagues_clients(): void
    {
        $this->company();
        $mine = $this->homsClient('Mine', 'seller');
        $theirs = $this->homsClient('Theirs', 'peer');
        $this->save('owner', ['name' => 'Team B client', 'branch_id' => $this->places['homs'], 'team_id' => $this->places['b']]);
        $this->save('owner', ['name' => 'Erbil client', 'branch_id' => $this->places['erbil']]);
        $this->save('owner', ['name' => 'Unplaced']);

        $this->assertSame(['Mine'], $this->names('seller'));
        $this->assertSame(['Theirs'], $this->names('peer'));
        $this->assertSame(['Mine', 'Theirs'], $this->names('lead'), 'a team supervisor sees the team, not team B or the branch');
        $this->assertSame(['Erbil client'], $this->names('staff'));
        $this->assertCount(5, app(ClientDirectory::class)->visible($this->reach('owner')));

        $directory = app(ClientDirectory::class);
        $this->assertSame(1, $directory->home($this->reach('seller'), '2026-12', null, null, 'all', 'tickets')['cards']['all']);
        $this->assertSame(1, $directory->directory($this->reach('seller'), ['q' => 'Theirs'] + array_fill_keys(['type', 'stage', 'country', 'owner_name', 'branch_id', 'source', 'priority', 'segment', 'scope'], null), 1)['all']);
        $this->assertSame(0, $directory->directory($this->reach('seller'), ['q' => 'Theirs'] + array_fill_keys(['type', 'stage', 'country', 'owner_name', 'branch_id', 'source', 'priority', 'segment', 'scope'], null), 1)['total']);
        $this->httpStatus(404, fn () => $directory->find($this->reach('seller'), $theirs));
        $this->httpStatus(404, fn () => app(ClientCommands::class)->lock($this->reach('seller'), $theirs, 'edit'));
        $this->httpStatus(404, fn () => app(ClientCommands::class)->note($this->reach('seller'), $this->actors['seller']['id'], $theirs, 'peek'));
        $this->assertSame([['id' => $mine, 'name' => 'Mine']], $directory->choices($this->reach('seller')), 'pickers offer only visible clients');
    }

    public function test_revoked_grants_archived_roles_and_suspended_accounts_end_access_at_once(): void
    {
        $this->company();
        $this->homsClient('Mine', 'seller');
        $this->assertSame(['Mine'], $this->names('seller'));
        $grant = $this->database->table('argo_grants')->where('user_id', $this->actors['seller']['id'])->first();
        app(AccessGrants::class)->revoke($this->session, $this->actors['seller']['id'], (int) $grant->id, (int) $grant->version, 'انتهاء التكليف');
        $this->assertSame([], $this->names('seller'));
        $this->assertFalse($this->reach('seller')->entered());

        $this->database->table('argo_roles')->where('id', $this->database->table('argo_grants')->where('user_id', $this->actors['lead']['id'])->value('role_id'))->update(['status' => 'archived']);
        $this->assertSame([], $this->names('lead'), 'an archived role grants nothing');

        $this->database->table('users')->where('id', $this->actors['staff']['id'])->update(['status' => 'suspended']);
        $this->assertFalse($this->reach('staff')->entered());
        $this->httpStatus(403, fn () => $this->save('staff', ['name' => 'Late write', 'branch_id' => $this->places['erbil']]));
    }

    public function test_assignment_needs_assign_at_both_places_and_a_receiver_who_reaches_the_client(): void
    {
        $this->company();
        $mine = $this->homsClient('Mine', 'seller', 'a', ['owner_name' => 'Account owner']);
        $version = fn (): int => (int) $this->database->table('argo_clients')->where('id', $mine)->value('version');

        // Without assign, the place, assignee and owner text stay as they were.
        $this->save('seller', ['name' => 'Mine edited', 'version' => $version(), 'assigned_user_id' => $this->actors['peer']['id'], 'owner_name' => 'Someone',
            'branch_id' => $this->places['erbil']], $mine);
        $row = $this->database->table('argo_clients')->where('id', $mine)->first();
        $this->assertSame([$this->places['homs'], $this->places['a'], $this->actors['seller']['id'], 'Account owner'],
            [(int) $row->branch_id, (int) $row->team_id, (int) $row->assigned_user_id, $row->owner_name]);

        $this->refusedField('assigned_user_id', fn () => $this->save('lead', ['name' => 'Mine', 'version' => $version(), 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a'],
            'assigned_user_id' => $this->actors['staff']['id']], $mine));
        $this->refusedField('team_id', fn () => $this->save('lead', ['name' => 'Mine', 'version' => $version(), 'branch_id' => $this->places['homs'], 'team_id' => $this->places['b'],
            'assigned_user_id' => $this->actors['seller']['id']], $mine));
        $this->save('lead', ['name' => 'Mine', 'version' => $version(), 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a'], 'assigned_user_id' => $this->actors['peer']['id']], $mine);
        $this->assertSame([], $this->names('seller'), 'the previous assignee loses the client');
        $this->assertSame(['Mine'], $this->names('peer'));
        $this->assertSame(1, $this->database->table('argo_client_events')->where('client_id', $mine)->where('action', 'assigned')->count());
        $this->refusedField('version', fn () => $this->save('lead', ['name' => 'Stale', 'version' => 1, 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a']], $mine));

        // A new client by an employee is theirs, in their team, with their name as account owner.
        $created = $this->save('seller', ['name' => 'New lead', 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a'], 'assigned_user_id' => $this->actors['peer']['id']]);
        $row = $this->database->table('argo_clients')->where('id', $created)->first();
        $this->assertSame([$this->actors['seller']['id'], 'Actor seller'], [(int) $row->assigned_user_id, $row->owner_name]);
        $this->refusedField('team_id', fn () => $this->save('seller', ['name' => 'Elsewhere', 'branch_id' => $this->places['homs'], 'team_id' => $this->places['b']])); // ARGO-CLOSE-20: a team outside the grant is a team error
        $this->refusedField('branch_id', fn () => $this->save('seller', ['name' => 'Elsewhere', 'branch_id' => $this->places['erbil']]));
    }

    public function test_codes_stay_separate_and_unique_and_parents_stay_visible_and_acyclic(): void
    {
        $this->company();
        $main = $this->homsClient('Main', 'seller', 'a', ['external_id' => '00042', 'agency_code' => 'AG-1']);
        $this->refusedField('external_id', fn () => $this->homsClient('Dup number', 'seller', 'a', ['external_id' => '00042']));
        $this->refusedField('agency_code', fn () => $this->homsClient('Dup code', 'seller', 'a', ['agency_code' => 'AG-1']));
        $sub = $this->homsClient('Sub', 'seller', 'a', ['external_id' => 'AG-1', 'agency_code' => '00042', 'parent_id' => $main]);
        $this->assertSame('00042', $this->database->table('argo_clients')->where('id', $main)->value('external_id'));

        $version = (int) $this->database->table('argo_clients')->where('id', $main)->value('version');
        $this->refusedField('parent_id', fn () => $this->save('owner', ['name' => 'Main', 'version' => $version, 'parent_id' => $sub, 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a'],
            'assigned_user_id' => $this->actors['seller']['id']], $main));
        $this->refusedField('parent_id', fn () => $this->save('owner', ['name' => 'Main', 'version' => $version, 'parent_id' => $main, 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a'],
            'assigned_user_id' => $this->actors['seller']['id']], $main));
        $hidden = $this->homsClient('Peer main', 'peer');
        $this->refusedField('parent_id', fn () => $this->save('seller', ['name' => 'Child', 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a'], 'parent_id' => $hidden]));
        $this->refusedField('last_issue_on', fn () => $this->homsClient('Dates', 'seller', 'a', ['first_issue_on' => '2026-12-10', 'last_issue_on' => '2026-12-01']));
        $this->refusedField('stage', fn () => $this->homsClient('Stage', 'seller', 'a', ['stage' => 'Completed']));

        // A parent the editor cannot see is kept as it was.
        $child = $this->homsClient('Child of peer', 'seller', 'a', ['parent_id' => $hidden]);
        $this->save('seller', ['name' => 'Child renamed', 'version' => 1, 'parent_id' => ''], $child);
        $this->assertSame($hidden, (int) $this->database->table('argo_clients')->where('id', $child)->value('parent_id'));
        $profile = app(ClientDirectory::class)->profile($this->reach('seller'), $child);
        $this->assertNull($profile['parent'], 'an invisible parent is not shown');
    }

    public function test_profits_never_leave_without_the_money_permission_in_the_same_grant(): void
    {
        $this->company();
        $client = $this->homsClient('Mine', 'seller');
        $this->database->transaction(fn () => app(ClientCommands::class)->metric(Reach::owner($this->ownerId()), $this->ownerId(), $client,
            ['month' => '2026-12', 'tickets' => '7', 'gmv' => '1000.50', 'revenue' => '120', 'cost' => '80', 'active_days' => '9']));
        $directory = app(ClientDirectory::class);
        $rows = $directory->metrics($this->reach('lead'), $directory->visible($this->reach('lead')), ['2026-12']);
        $this->assertSame([7, null, null, null], [(int) $rows[0]->tickets, $rows[0]->gmv, $rows[0]->revenue, $rows[0]->cost]);
        $home = $directory->home($this->reach('lead'), '2026-12', null, null, 'all', 'revenue');
        $this->assertFalse($home['revenue']);
        $this->assertSame('tickets', $home['chart']['metric'], 'a revenue request without profits falls back to tickets');
        $this->assertSame([1, 7], [$home['cards']['issued'], $home['cards']['performance']]);
        $profile = $directory->profile($this->reach('lead'), $client);
        $this->assertSame([7, null, null], [$profile['metrics']['tickets'], $profile['metrics']['gmv'], $profile['metrics']['revenue']]);
        $this->httpStatus(403, fn () => app(ClientCommands::class)->metric($this->reach('lead'), $this->actors['lead']['id'], $client, ['month' => '2026-12']));

        $this->assertSame(120.0, $directory->home(Reach::owner($this->ownerId()), '2026-12', null, null, 'all', 'revenue')['chart']['current']);
        $this->database->transaction(fn () => app(ClientCommands::class)->metric(Reach::owner($this->ownerId()), $this->ownerId(), $client,
            ['month' => '2026-12', 'tickets' => '0', 'gmv' => '0', 'revenue' => '0', 'cost' => '0', 'active_days' => '0']));
        $this->assertSame(1, $this->database->table('argo_client_metrics')->where('client_id', $client)->count(), 'the same month replaces the total');
        $this->assertSame(0, $directory->home($this->reach('lead'), '2026-12', null, null, 'all', 'tickets')['cards']['performance'], 'a recorded zero stays zero');
    }

    public function test_follow_ups_follow_their_client_and_go_only_to_receivers_in_scope(): void
    {
        $this->company();
        $mine = $this->homsClient('Mine', 'seller');
        $theirs = $this->homsClient('Theirs', 'peer');
        $followups = app(FollowUps::class);
        $input = ['title' => 'Call', 'due_on' => '2026-12-20', 'assigned_user_id' => $this->actors['peer']['id'], 'owner_name' => 'X'];
        $this->database->transaction(fn () => $followups->save($this->reach('seller'), $this->actors['seller']['id'], 'Seller', $input, null, $mine));
        $row = $this->database->table('argo_client_followups')->where('client_id', $mine)->first();
        $this->assertSame([$this->actors['seller']['id'], 'Seller'], [(int) $row->assigned_user_id, $row->owner_name], 'without "tasks" the follow-up stays with its writer');
        $this->httpStatus(404, fn () => $followups->save($this->reach('seller'), $this->actors['seller']['id'], 'Seller', $input, null, $theirs));
        $this->refusedField('assigned_user_id', fn () => $followups->save($this->reach('lead'), $this->actors['lead']['id'], 'Lead', $input, null, $mine));
        $this->refusedField('due_on', fn () => $followups->save($this->reach('seller'), $this->actors['seller']['id'], 'Seller', ['title' => 'No date'], null, $mine));

        $this->assertCount(1, $followups->list($this->reach('seller'), 'open', ''));
        $this->assertCount(0, $followups->list($this->reach('peer'), 'all', ''), 'a colleague\'s follow-ups stay hidden');
        $this->assertCount(1, $followups->list($this->reach('lead'), 'open', 'call'));
        $this->httpStatus(404, fn () => $followups->setDone($this->reach('peer'), $this->actors['peer']['id'], (int) $row->id, 1, true));
        $this->database->transaction(fn () => $followups->setDone($this->reach('seller'), $this->actors['seller']['id'], (int) $row->id, 1, true));
        $this->assertCount(1, $followups->list($this->reach('seller'), 'done', ''));
        $this->assertSame(0, $followups->counts($this->reach('seller'))['open']);
    }

    /** ARGO-CLOSE-20, ARGO-QA-19 item 1: without the whole branch a team is required and the refusal names the team field. */
    public function test_a_team_grant_must_choose_its_team_and_the_refusal_names_the_team(): void
    {
        $this->company();
        $this->refusedField('team_id', fn () => $this->save('seller', ['name' => 'Whole branch', 'branch_id' => $this->places['homs']]));
        $this->refusedField('team_id', fn () => $this->save('seller', ['name' => 'Other branch team', 'branch_id' => $this->places['erbil'], 'team_id' => $this->places['a']]));
        $this->refusedField('branch_id', fn () => $this->save('seller', ['name' => 'Other branch', 'branch_id' => $this->places['erbil']]));
        $this->assertSame(0, $this->database->table('argo_clients')->count(), 'a refused place writes nothing');
        $id = $this->save('seller', ['name' => 'In team', 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a']]);
        $row = $this->database->table('argo_clients')->where('id', $id)->first();
        $this->assertSame([$this->places['a'], $this->actors['seller']['id']], [(int) $row->team_id, (int) $row->assigned_user_id]);
    }

    /** ARGO-CLOSE-20: a new client's date is one real assigned task; open tasks alone give the next date; edits never duplicate it. */
    public function test_a_new_clients_date_becomes_one_task_that_drives_the_next_date(): void
    {
        $this->company();
        $create = fn (string $actor, array $input, ?Reach $reach = null): int => $this->database->transaction(function () use ($actor, $input, $reach): int {
            $reach ??= $this->reach($actor);
            $id = app(ClientCommands::class)->save($reach, $this->actors[$actor]['id'], 'Actor '.$actor, $input, null);
            app(FollowUps::class)->first($reach, $this->actors[$actor]['id'], 'Actor '.$actor, $id, $input['followup_on'] ?? null);

            return $id;
        });
        $next = fn (string $actor, int $id): ?string => app(ClientDirectory::class)->find($this->reach($actor), $id)->next_due;
        $place = ['branch_id' => $this->places['homs'], 'team_id' => $this->places['a']];
        $mine = $create('seller', ['name' => 'Dated', 'followup_on' => '2026-12-20'] + $place);
        $tasks = fn (int $client) => $this->database->table('argo_client_followups')->where('client_id', $client)->orderBy('id')->get();
        $this->assertCount(1, $tasks($mine));
        $task = $tasks($mine)[0];
        $this->assertSame([$this->actors['seller']['id'], '2026-12-20', __('argo_clients.followups.first_title', ['name' => 'Dated']), null],
            [(int) $task->assigned_user_id, (string) $task->due_on, $task->title, $task->done_at]);
        $this->assertNull($this->database->table('argo_clients')->where('id', $mine)->value('followup_on'), 'the date lives in the task only');
        $this->assertSame('2026-12-20', $next('seller', $mine));
        $this->assertCount(1, app(FollowUps::class)->list($this->reach('seller'), 'open', 'Dated'), 'the centre shows the same task');

        foreach ([1, 2] as $version) {
            $this->save('seller', ['name' => 'Dated', 'version' => $version, 'followup_on' => '2027-01-01'] + $place, $mine);
        }
        $this->assertCount(1, $tasks($mine), 'repeated saves never add a task');
        $this->assertNull($this->database->table('argo_clients')->where('id', $mine)->value('followup_on'));

        $followups = app(FollowUps::class);
        $this->database->transaction(fn () => $followups->save($this->reach('seller'), $this->actors['seller']['id'], 'Seller', ['title' => 'Earlier', 'due_on' => '2026-12-19'], null, $mine));
        $earlier = (int) $tasks($mine)[1]->id;
        $this->assertSame('2026-12-19', $next('seller', $mine), 'several tasks: the earliest open one');
        $this->database->transaction(fn () => $followups->setDone($this->reach('seller'), $this->actors['seller']['id'], $earlier, 1, true));
        $this->assertSame('2026-12-20', $next('seller', $mine), 'completing refreshes the next date');
        $this->database->transaction(fn () => $followups->setDone($this->reach('seller'), $this->actors['seller']['id'], $earlier, 2, false));
        $this->assertSame('2026-12-19', $next('seller', $mine), 'reopening brings it back');
        $this->database->transaction(fn () => $followups->save($this->reach('seller'), $this->actors['seller']['id'], 'Seller', ['title' => 'Earlier', 'due_on' => '2026-12-28', 'version' => 3], $earlier, null));
        $this->assertSame('2026-12-20', $next('seller', $mine), 'editing a due date refreshes it');

        // With "tasks" the first task goes to the client's assignee; without "task" the date is refused and nothing is written.
        $forPeer = $create('lead', ['name' => 'For peer', 'assigned_user_id' => $this->actors['peer']['id'], 'followup_on' => '2026-12-22'] + $place);
        $this->assertSame($this->actors['peer']['id'], (int) $tasks($forPeer)[0]->assigned_user_id);
        $this->assertSame('2026-12-22', $next('peer', $forPeer));
        $noTask = Reach::staff($this->actors['seller']['id'], [['scope' => 'team', 'branch_id' => $this->places['homs'], 'team_id' => $this->places['a'], 'template_key' => 'sales_employee',
            'permissions' => ['see', 'add', 'edit']]]);
        $this->refusedField('followup_on', fn () => $create('seller', ['name' => 'No task', 'followup_on' => '2026-12-23'] + $place, $noTask));
        $this->assertSame(0, $this->database->table('argo_clients')->where('name', 'No task')->count(), 'the client and its task are saved together or not at all');
        $theirs = $this->homsClient('Theirs', 'peer');
        $this->httpStatus(404, fn () => $followups->first($this->reach('seller'), $this->actors['seller']['id'], 'Seller', $theirs, '2026-12-25'));
        $this->assertCount(0, $tasks($theirs), 'no task outside the reader\'s scope');
    }

    /** ARGO-CLOSE-20: a legacy profile date is kept and marked, never converted in bulk; one reader's explicit conversion moves it into a task. */
    public function test_a_legacy_profile_date_stays_until_it_is_turned_into_a_task(): void
    {
        $this->company();
        $legacy = $this->homsClient('Legacy', 'seller');
        $other = $this->homsClient('Legacy two', 'seller');
        $this->database->table('argo_clients')->whereIn('id', [$legacy, $other])->update(['followup_on' => '2026-12-05']);
        $client = app(ClientDirectory::class)->find($this->reach('seller'), $legacy);
        $this->assertSame([null, '2026-12-05'], [$client->next_due, substr((string) $client->followup_on, 0, 10)]);
        $this->save('seller', ['name' => 'Legacy', 'version' => 1, 'followup_on' => ''], $legacy);
        $this->assertSame('2026-12-05', substr((string) $this->database->table('argo_clients')->where('id', $legacy)->value('followup_on'), 0, 10), 'an edit keeps it');

        $this->database->transaction(fn () => app(FollowUps::class)->save($this->reach('seller'), $this->actors['seller']['id'], 'Seller',
            ['title' => 'Call', 'due_on' => '2026-12-05', 'legacy' => '1'], null, $legacy));
        $this->assertNull($this->database->table('argo_clients')->where('id', $legacy)->value('followup_on'));
        $this->assertSame('2026-12-05', app(ClientDirectory::class)->find($this->reach('seller'), $legacy)->next_due);
        $this->assertSame(1, $this->database->table('argo_client_events')->where('client_id', $legacy)->where('action', 'updated')
            ->where('detail', __('argo_clients.events.legacy_date', ['detail' => '2026-12-05']))->count());
        $this->assertSame('2026-12-05', substr((string) $this->database->table('argo_clients')->where('id', $other)->value('followup_on'), 0, 10), 'other legacy dates stay');
        $this->assertSame(0, $this->database->table('argo_client_followups')->where('client_id', $other)->count());
    }

    public function test_http_screens_apply_the_same_scope(): void
    {
        $this->company();
        $mine = $this->homsClient('عميل البائع', 'seller');
        $theirs = $this->homsClient('عميل الزميل', 'peer');
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->actors['seller']['code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/staff/argo-space?lang=en')->assertOk()->assertSee('data-insight="completedActive"', false)->assertSee('عميل البائع')->assertDontSee('عميل الزميل')
            ->assertDontSee('metric=revenue', false);
        $this->httpRequest('/staff/argo-space/clients?lang=ar&view=table')->assertOk()->assertSee('عميل البائع')->assertDontSee('عميل الزميل');
        $this->httpRequest('/staff/argo-space/clients/'.$theirs.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/argo-space/clients/'.$mine.'?lang=en')->assertOk()->assertSee('عميل البائع');
        $this->httpRequest('/staff/argo-space/daily?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/argo-space/clients?lang=ar', ['name' => 'Outside', 'branch_id' => (string) $this->places['erbil']])
            ->assertRedirect(route('staff.argo-space.clients.create', ['lang' => 'ar']));
        $this->assertSame(0, $this->database->table('argo_clients')->where('name', 'Outside')->count());
        $this->httpRequest('/staff/argo-space/clients/'.$mine.'/notes?lang=ar', ['note' => 'اتصال أول'])->assertRedirect();
        $this->assertSame(1, $this->database->table('argo_client_notes')->where('client_id', $mine)->count());

        // ARGO-CLOSE-20: the sole team is preselected, a whole-branch save names the team once, and a date creates one task.
        $this->httpRequest('/staff/argo-space/clients/create?lang=ar')->assertOk()
            ->assertSee('<option value="'.$this->places['a'].'" data-branch="'.$this->places['homs'].'" selected>', false)->assertDontSee('Agency Code');
        $this->httpRequest('/staff/argo-space/clients?lang=ar', ['name' => 'Whole', 'branch_id' => (string) $this->places['homs']])
            ->assertRedirect(route('staff.argo-space.clients.create', ['lang' => 'ar']));
        $refused = $this->httpRequest('/staff/argo-space/clients/create?lang=ar')->assertOk()->assertSee('id="argo-team_id-error"', false)->getContent();
        $this->assertSame(1, substr_count($refused, 'data-error-summary'));
        $this->assertSame(0, $this->database->table('argo_clients')->where('name', 'Whole')->count());
        $this->httpRequest('/staff/argo-space/clients?lang=en', ['name' => 'Dated', 'branch_id' => (string) $this->places['homs'], 'team_id' => (string) $this->places['a'],
            'followup_on' => '2026-12-21'])->assertRedirect();
        $dated = (int) $this->database->table('argo_clients')->where('name', 'Dated')->value('id');
        $this->assertSame(1, $this->database->table('argo_client_followups')->where('client_id', $dated)->count());
        $this->httpRequest('/staff/argo-space/clients/'.$dated.'?lang=en')->assertOk()->assertSee('2026-12-21')->assertDontSee('argo_clients.', false);
        $this->httpRequest('/owner/argo-space')->assertRedirect();
    }
}

<?php

namespace App\ArgoWorkspace;

use App\Identity\AccountName;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ARGO-SPACE-2: every read of the Argo client directory. Each query starts from the reader's Reach conditions, so the
 * list, search, filters, counts, home figures, profile and pickers see the same clients; a client outside them is 404.
 * Profit figures (GMV, revenue) leave this class only for clients the reader may see profits of.
 * ARGO-CLOSE-20: every client row carries next_due, the earliest due date of its open follow-ups (they are visible with
 * their client), so the cards, table, stage board, profile and follow-up sort show the same next date as the centre.
 */
final class ClientDirectory
{
    public const PER_PAGE = 40;

    private const SEARCHED = ['name', 'external_id', 'agency_code', 'type', 'stage', 'country', 'city', 'owner_name', 'source', 'contact', 'phone', 'email',
        'priority', 'registered_on', 'contracted_on', 'first_issue_on', 'last_issue_on', 'next_due', 'followup_on', 'reason', 'notes', 'branch', 'team', 'assignee'];

    /** Limits a query on argo_clients (as $alias) to the conditions of one permission. */
    public static function scope(Builder $query, ?array $conditions, string $alias = 'c'): Builder
    {
        if ($conditions === null) {
            return $query;
        }
        if ($conditions === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $any) use ($conditions, $alias): void {
            foreach ($conditions as $condition) {
                $any->orWhere(function (Builder $one) use ($condition, $alias): void {
                    $one->where($alias.'.branch_id', $condition['branch']);
                    if ($condition['team'] !== null) {
                        $one->where($alias.'.team_id', $condition['team']);
                    }
                    if ($condition['assignee'] !== null) {
                        $one->where($alias.'.assigned_user_id', $condition['assignee']);
                    }
                });
            }
        });
    }

    /** @return list<object> visible clients in creation order, with place and assignee names in the current language */
    public function visible(Reach $reach): array
    {
        return $this->query($reach)->orderBy('c.id')->get()->map(fn (object $client): object => $this->present($client))->all();
    }

    /** The visible client, or 404 for an unknown or out-of-scope one. */
    public function find(Reach $reach, int $id): object
    {
        $client = $this->query($reach)->where('c.id', $id)->first();
        if ($client === null) {
            throw new NotFoundHttpException;
        }

        return $this->present($client);
    }

    /** @return array<string, mixed> the sales workspace of the reader */
    public function home(Reach $reach, string $month, ?string $from, ?string $to, string $pulse, string $metric): array
    {
        $today = ClientRules::today();
        $clients = $this->visible($reach);
        $revenue = $reach->mayClients('money');
        $metrics = $this->metrics($reach, $clients, ClientRules::sixMonths($month));
        $followups = DB::connection('mariadb')->table('argo_client_followups as f')
            ->whereIn('f.client_id', array_map(fn (object $client): int => (int) $client->id, $clients) ?: [0])->whereNull('f.done_at')
            ->orderBy('f.due_on')->orderBy('f.id')->get(['f.id', 'f.client_id', 'f.title', 'f.due_on'])->all();
        $names = array_column(array_map(fn (object $client): array => [$client->id, $client->name], $clients), 1, 0);
        foreach ($followups as $followup) {
            $followup->client_name = $names[$followup->client_id] ?? '';
        }

        return SalesHome::build($clients, $metrics, $followups, $month, $from, $to, $pulse, $revenue ? $metric : 'tickets', $today)
            + ['revenue' => $revenue, 'partialRevenue' => $revenue && $reach->clients('money') !== $reach->clients('see'), 'today' => $today];
    }

    /**
     * One page of the directory after the original search, filters and sort.
     *
     * @param  array<string, string|null>  $filters  q, the FILTERS columns, segment, scope, month, from, to, sort
     * @return array{clients: list<object>, total: int, all: int, page: int, pages: int, options: array<string, list<string>>, branches: array<int, string>}
     */
    public function directory(Reach $reach, array $filters, int $page): array
    {
        $today = ClientRules::today();
        $clients = $this->visible($reach);
        $month = $filters['month'] ?? substr($today, 0, 7);
        $scope = $filters['scope'] ?? null;
        $issued = [];
        if ($scope === 'issued') {
            foreach ($this->metrics($reach, $clients, [$month]) as $row) {
                if ((int) $row->tickets > 0) {
                    $issued[(int) $row->client_id] = true;
                }
            }
        }
        $q = self::normalize((string) ($filters['q'] ?? ''));
        $matching = array_values(array_filter($clients, function (object $client) use ($filters, $q, $scope, $month, $issued, $today): bool {
            foreach (ClientFields::FILTERS as $column) {
                if (($filters[$column] ?? null) !== null && (string) $client->{$column} !== $filters[$column]) {
                    return false;
                }
            }

            return ($q === '' || str_contains(self::normalize(implode(' ', array_map(fn (string $key): string => (string) ($client->{$key} ?? ''), self::SEARCHED))), $q))
                && (($filters['segment'] ?? null) === null || ClientRules::inActivity($client, $filters['segment'], $today))
                && ($scope === null || ClientRules::inScope($client, $scope, $month, $filters['from'] ?? null, $filters['to'] ?? null, $issued, $today));
        }));
        usort($matching, match ($filters['sort'] ?? 'name') {
            'recent' => fn (object $a, object $b): int => strcmp((string) $b->updated_at, (string) $a->updated_at),
            'followup' => fn (object $a, object $b): int => strcmp(self::nextKey($a), self::nextKey($b)),
            default => fn (object $a, object $b): int => strcmp(self::normalize($a->name), self::normalize($b->name)),
        });
        $pages = max(1, (int) ceil(count($matching) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        return ['clients' => array_slice($matching, ($page - 1) * self::PER_PAGE, self::PER_PAGE), 'total' => count($matching), 'all' => count($clients),
            'page' => $page, 'pages' => $pages, 'options' => self::options($clients), 'branches' => $this->branchNames(array_column($clients, 'branch_id'))];
    }

    /** @return array<string, list<string>> the original filter values: default options plus the values present in visible clients */
    public static function options(array $clients): array
    {
        $options = [];
        foreach (['type', 'stage', 'country', 'owner_name', 'source', 'priority'] as $column) {
            $present = array_values(array_filter(array_map(fn (object $client): string => (string) $client->{$column}, $clients), fn (string $value): bool => $value !== ''));
            $options[$column] = array_values(array_unique([...(ClientFields::OPTIONS[$column] ?? []), ...$present]));
        }

        return $options;
    }

    /** @return array<string, mixed> the profile with its notes, follow-ups, children, history and permitted actions */
    public function profile(Reach $reach, int $id): array
    {
        $client = $this->find($reach, $id);
        $database = DB::connection('mariadb');
        $locale = app()->getLocale();
        $place = [$client->branch_id === null ? null : (int) $client->branch_id, $client->team_id === null ? null : (int) $client->team_id,
            $client->assigned_user_id === null ? null : (int) $client->assigned_user_id];
        $money = Reach::matches($reach->clients('money'), ...$place);
        $parent = $client->parent_id === null ? null : $this->query($reach)->where('c.id', $client->parent_id)->first(['c.id', 'c.name']);
        $metrics = $database->table('argo_client_metrics')->where('client_id', $id)
            ->selectRaw('COUNT(*) AS months, COALESCE(SUM(tickets), 0) AS tickets, COALESCE(SUM(gmv), 0) AS gmv, COALESCE(SUM(revenue), 0) AS revenue')->first();
        $named = fn (string $table, string $column) => $database->table($table.' as x')->leftJoin('users as u', 'u.id', '=', 'x.'.$column)
            ->where('x.client_id', $id)->orderByDesc('x.id')->select(['x.*', 'u.display_name_ar', 'u.display_name_en']);
        $name = fn (object $row): string => AccountName::display($row->display_name_ar, $row->display_name_en, $locale);

        return [
            'client' => $client,
            'parent' => $parent,
            'children' => $this->query($reach)->where('c.parent_id', $id)->orderBy('c.name')->get(['c.id', 'c.name'])->all(),
            'notes' => $named('argo_client_notes', 'author_user_id')->get()->map(fn (object $row): object => tap($row, fn () => $row->author = $name($row)))->all(),
            'followups' => $named('argo_client_followups', 'assigned_user_id')->reorder()->orderByRaw('done_at IS NOT NULL')->orderBy('x.due_on')->orderBy('x.id')
                ->get()->map(fn (object $row): object => tap($row, fn () => $row->assignee = $row->display_name_ar === null ? '' : $name($row)))->all(),
            'events' => $named('argo_client_events', 'actor_user_id')->limit(20)->get()->map(fn (object $row): object => tap($row, fn () => $row->actor = $name($row)))->all(),
            'metrics' => ['known' => (int) $metrics->months > 0, 'tickets' => (int) $metrics->tickets, 'gmv' => $money ? (float) $metrics->gmv : null,
                'revenue' => $money ? (float) $metrics->revenue : null],
            'can' => ['edit' => Reach::matches($reach->clients('edit'), ...$place), 'task' => Reach::matches($reach->clients('task'), ...$place),
                'metrics' => Reach::matches($reach->clients('metrics'), ...$place), 'money' => $money],
        ];
    }

    /**
     * Monthly rows of the given visible clients; revenue, GMV and cost are null for a client whose profits the reader may
     * not see, so they never reach the page.
     *
     * @return list<object>
     */
    public function metrics(Reach $reach, array $clients, array $months): array
    {
        $money = $reach->clients('money');
        $visible = [];
        foreach ($clients as $client) {
            $visible[(int) $client->id] = Reach::matches($money, $client->branch_id === null ? null : (int) $client->branch_id,
                $client->team_id === null ? null : (int) $client->team_id, $client->assigned_user_id === null ? null : (int) $client->assigned_user_id);
        }
        if ($visible === []) {
            return [];
        }

        return DB::connection('mariadb')->table('argo_client_metrics')->whereIn('client_id', array_keys($visible))->whereIn('month', $months)
            ->get(['client_id', 'month', 'tickets', 'gmv', 'revenue', 'cost'])
            ->map(function (object $row) use ($visible): object {
                if (! $visible[(int) $row->client_id]) {
                    $row->gmv = $row->revenue = $row->cost = null;
                }

                return $row;
            })->all();
    }

    /** @return list<array{id: int, name: string}> visible clients the reader may pick, such as a parent account */
    public function choices(Reach $reach, ?int $except = null): array
    {
        return $this->query($reach)->when($except !== null, fn (Builder $query) => $query->where('c.id', '!=', $except))->orderBy('c.name')
            ->get(['c.id', 'c.name'])->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])->all();
    }

    /** @return list<string> the pipeline columns: the original stages plus custom stages present in visible clients */
    public static function stages(array $clients): array
    {
        return self::options($clients)['stage'];
    }

    /** @return array<int, string> */
    public function branchNames(array $ids): array
    {
        $column = app()->getLocale() === 'en' ? 'name_en' : 'name_ar';
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids === [] ? [] : DB::connection('mariadb')->table('argo_branches')->whereIn('id', $ids)->orderBy('id')->pluck($column, 'id')->all();
    }

    private function query(Reach $reach): Builder
    {
        $suffix = app()->getLocale() === 'en' ? 'en' : 'ar';
        $query = DB::connection('mariadb')->table('argo_clients as c')
            ->leftJoin('argo_branches as b', 'b.id', '=', 'c.branch_id')->leftJoin('argo_teams as t', 't.id', '=', 'c.team_id')
            ->leftJoin('users as a', 'a.id', '=', 'c.assigned_user_id')
            ->select(['c.*', 'b.name_'.$suffix.' as branch', 't.name_'.$suffix.' as team', 'a.display_name_ar as assignee_ar', 'a.display_name_en as assignee_en'])
            ->selectSub(fn (Builder $next) => $next->from('argo_client_followups as nf')->whereColumn('nf.client_id', 'c.id')->whereNull('nf.done_at')
                ->selectRaw('MIN(nf.due_on)'), 'next_due');

        return self::scope($query, $reach->clients('see'));
    }

    private function present(object $client): object
    {
        $client->assignee = $client->assigned_user_id === null ? '' : AccountName::display($client->assignee_ar, $client->assignee_en, app()->getLocale());

        return $client;
    }

    /** The follow-up sort: the earliest open task first, then clients with only a legacy profile date, then the rest. */
    private static function nextKey(object $client): string
    {
        return match (true) {
            ($client->next_due ?? null) !== null => '0'.$client->next_due,
            $client->followup_on !== null => '1'.$client->followup_on,
            default => '2',
        };
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($text, \Normalizer::FORM_KC) : $text);
    }
}

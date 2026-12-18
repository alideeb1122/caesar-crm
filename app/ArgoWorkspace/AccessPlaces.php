<?php

namespace App\ArgoWorkspace;

use App\Identity\OwnerSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ARGO-SPACE-1: the Argo branches and their teams that grants are scoped to. The Owner adds, archives and restores them;
 * a place in use by an active grant (or a branch with active teams) cannot be archived, so archiving never silently ends
 * anyone's access.
 */
final class AccessPlaces
{
    public function __construct(private readonly OwnerSessions $owners, private readonly AccessLog $log) {}

    /** @return list<object> every branch with its teams, active first, then by name */
    public function branches(): array
    {
        $database = DB::connection('mariadb');
        $teams = $database->table('argo_teams')->orderBy('status')->orderBy('id')->get()->groupBy('branch_id');

        return $database->table('argo_branches')->orderBy('status')->orderBy('id')->get()
            ->map(function (object $branch) use ($teams): object {
                $branch->teams = ($teams[$branch->id] ?? collect())->values()->all();

                return $branch;
            })->all();
    }

    public function createBranch(Session $session, array $input): int
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): int => $this->apply((int) $owner->id, 'branch', null, [
            'name_ar' => AccessRows::name($input['name_ar'] ?? null, 'name_ar'), 'name_en' => AccessRows::name($input['name_en'] ?? null, 'name_en'),
            'status' => 'active',
        ], 'created'));
    }

    public function createTeam(Session $session, array $input): int
    {
        return $this->owners->transactionAsCurrent($session, function (object $owner) use ($input): int {
            $branch = AccessRows::id($input['branch_id'] ?? null);
            if ($branch === null) {
                throw ValidationException::withMessages(['branch_id' => __('argo_workspace.places.branch_required')]);
            }

            return $this->apply((int) $owner->id, 'team', null, ['branch_id' => $branch,
                'name_ar' => AccessRows::name($input['name_ar'] ?? null, 'name_ar'), 'name_en' => AccessRows::name($input['name_en'] ?? null, 'name_en'),
                'status' => 'active'], 'created');
        });
    }

    /** Archive or restore one branch or team, based on the version the Owner saw. */
    public function setStatus(Session $session, string $kind, int $id, ?int $version, bool $active): void
    {
        $this->owners->transactionAsCurrent($session, function (object $owner) use ($kind, $id, $version, $active): void {
            $row = AccessRows::lock(AccessLog::SUBJECTS[$kind], $id, $version ?? -1);
            $this->apply((int) $owner->id, $kind, $id, array_merge($this->state($kind, $row), ['status' => $active ? 'active' : 'archived']), $active ? 'restored' : 'archived');
        });
    }

    /** @return array<string, mixed> */
    public function state(string $kind, object $row): array
    {
        return ($kind === 'team' ? ['branch_id' => (int) $row->branch_id] : []) + ['name_ar' => $row->name_ar, 'name_en' => $row->name_en, 'status' => $row->status];
    }

    /**
     * Writes $target as the new state of a branch or team ($id null creates one) after the archive rules, and records it.
     * Used by the Owner's commands and by AccessUndo; the caller holds the Owner transaction.
     */
    public function apply(int $actorId, string $kind, ?int $id, array $target, string $action, ?int $undoes = null): int
    {
        $database = DB::connection('mariadb');
        $table = AccessLog::SUBJECTS[$kind];
        $row = $id === null ? null : AccessRows::lock($table, $id);
        $before = $row === null ? null : $this->state($kind, $row);
        if ($before === $target) {
            throw ValidationException::withMessages(['version' => __('argo_workspace.no_change')]);
        }
        if ($kind === 'team') {
            $branch = $database->table('argo_branches')->where('id', $target['branch_id'])->sharedLock()->first();
            if ($branch === null || ($target['status'] === 'active' && $branch->status !== 'active')) {
                throw ValidationException::withMessages(['branch_id' => __('argo_workspace.places.branch_inactive')]);
            }
        }
        if ($id !== null && $target['status'] === 'archived') {
            $grants = $database->table('argo_grants')->where($kind.'_id', $id)->where('status', 'active')->count();
            $teams = $kind === 'branch' ? $database->table('argo_teams')->where('branch_id', $id)->where('status', 'active')->count() : 0;
            if ($grants > 0 || $teams > 0) {
                throw ValidationException::withMessages(['version' => __('argo_workspace.places.in_use', ['grants' => $grants, 'teams' => $teams])]);
            }
        }
        $now = AccessLog::now();
        try {
            if ($row === null) {
                $id = (int) $database->table($table)->insertGetId($target + ['version' => 1, 'created_at' => $now, 'updated_at' => $now]);
            } else {
                $database->table($table)->where('id', $id)->update($target + ['version' => (int) $row->version + 1, 'updated_at' => $now]);
            }
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name_ar' => __('argo_workspace.places.duplicate')]);
        }
        $this->log->record($actorId, $kind, $id, $action, $before, $target, null, $undoes);

        return $id;
    }
}

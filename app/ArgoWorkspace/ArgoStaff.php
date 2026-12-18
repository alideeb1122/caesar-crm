<?php

namespace App\ArgoWorkspace;

use App\Identity\AccountName;
use Illuminate\Support\Facades\DB;

/**
 * ARGO-SPACE-2: staff accounts that may receive Argo work. A receiver is checked against their own current grants (the
 * same WorkspaceAccess rules), so assigning never reaches an account outside the target scope, a revoked grant or an
 * inactive account.
 */
final class ArgoStaff
{
    public function __construct(private readonly WorkspaceAccess $access) {}

    public function reach(int $userId): Reach
    {
        return $this->access->reach($userId);
    }

    /**
     * Active-grant holders accepted by $accepts, by name in the current language.
     *
     * @param  callable(Reach): bool  $accepts
     * @return array<int, string>
     */
    public function candidates(callable $accepts): array
    {
        $locale = app()->getLocale();
        $people = DB::connection('mariadb')->table('users')
            ->whereIn('id', DB::connection('mariadb')->table('argo_grants')->where('status', 'active')->select('user_id'))
            ->orderBy('id')->get(['id', 'display_name_ar', 'display_name_en']);
        $names = [];
        foreach ($people as $person) {
            if ($accepts($this->access->reach((int) $person->id))) {
                $names[(int) $person->id] = AccountName::display($person->display_name_ar, $person->display_name_en, $locale);
            }
        }
        asort($names);

        return $names;
    }
}

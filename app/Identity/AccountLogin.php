<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;

/**
 * One role-neutral sign-in (D-244). The route is chosen from the stored role and status, never from input.
 * Classification only selects a service: that service re-verifies eligibility and the password itself.
 */
final class AccountLogin
{
    private const STAFF_ROLES = ['employee', 'department_head', 'hr'];

    public function __construct(
        private readonly OwnerLogin $owner,
        private readonly StaffLogin $staff,
        private readonly FirstOwnerOnboarding $ownerSetup,
        private readonly StaffFirstLogin $staffSetup,
    ) {}

    /** @return 'owner'|'staff'|'owner_setup'|'staff_setup'|'owner_choice'|'staff_choice' */
    public function start(Session $session, string $accountCode, #[SensitiveParameter] string $password, #[SensitiveParameter] LoginDevice $device): string
    {
        $route = $this->classify($accountCode);
        if ($route === 'owner_setup') {
            $this->ownerSetup->start($session, $accountCode, $password);

            return $route;
        }
        if ($route === 'staff_setup') {
            $this->staffSetup->start($session, $accountCode, $password);

            return $route;
        }
        if ($route === 'staff') {
            return $this->staff->start($session, $accountCode, $password, $device) === 'authenticated' ? 'staff' : 'staff_choice';
        }

        // Active Owners and every unknown or unsupported account: OwnerLogin rejects anything that is not an
        // eligible Owner through the shared dummy-hash path, so the response never reveals the classification.
        return $this->owner->start($session, $accountCode, $password, $device) === 'authenticated' ? 'owner' : 'owner_choice';
    }

    /** Non-locking exact lookup; it grants nothing, and stale results fail inside the selected service. */
    private function classify(string $accountCode): string
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('Account login requires MariaDB without a surrounding transaction.');
        }
        $account = $database->table('users')->join('roles', 'roles.id', '=', 'users.current_role_id')
            ->where('users.account_code', $accountCode)->first(['users.status', 'roles.key as role']);
        $staff = in_array($account?->role, self::STAFF_ROLES, true);

        return match (true) {
            $staff && $account->status === 'active' => 'staff',
            $staff && $account->status === 'pending_first_login' => 'staff_setup',
            $account?->role === 'owner' && $account->status === 'pending_first_login' => 'owner_setup',
            default => 'owner',
        };
    }
}

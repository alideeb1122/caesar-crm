<?php

namespace Tests\Unit;

use App\Organization\StaffAccountPolicy;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffAccountPolicyTest extends TestCase
{
    #[DataProvider('grants')]
    public function test_fixed_role_and_department_rules_are_enforced(string $role, string $code, string $status, bool $allowed): void
    {
        if (! $allowed) {
            $this->expectException(ValidationException::class);
        }
        app(StaffAccountPolicy::class)->assertCanCreate($role, (object) ['code' => $code, 'status' => $status]);
        if ($allowed) {
            $this->addToAssertionCount(1);
        }
    }

    public static function grants(): array
    {
        return [
            'employee active' => ['employee', 'VISA', 'active', true],
            'head active' => ['department_head', 'VISA', 'active', true],
            'head initial setup' => ['department_head', 'VISA', 'inactive', true],
            'employee not before leader' => ['employee', 'VISA', 'inactive', false],
            'HR initial setup' => ['hr', 'HR', 'inactive', true],
            'HR active' => ['hr', 'HR', 'active', true],
            'ordinary HR employee' => ['employee', 'HR', 'active', true],
            'HR outside HR' => ['hr', 'VISA', 'active', false],
            'no extra HR head role' => ['department_head', 'HR', 'active', false],
            'no Owner grant' => ['owner', 'VISA', 'active', false],
            'unknown role' => ['admin', 'VISA', 'active', false],
        ];
    }
}

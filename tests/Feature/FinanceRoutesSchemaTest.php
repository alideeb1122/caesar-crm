<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/** Real MariaDB contract of finance_routes: event allowlist, address shape, half-open periods, end actor and one open period per address. */
class FinanceRoutesSchemaTest extends StaffSetupTestCase
{
    private const FROM = '2026-10-21 10:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, $this->database->table('finance_routes')->count());
        $this->activeStaff('department_head');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_routes')->delete();
        }
        parent::tearDown();
    }

    private function row(array $overrides = []): array
    {
        return array_replace(['department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => self::FROM, 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null], $overrides);
    }

    private function refused(array $row, int $code): void
    {
        try {
            $this->database->table('finance_routes')->insert($row);
            $this->fail('The row must be refused: '.json_encode($row));
        } catch (QueryException $error) {
            $this->assertSame($code, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
        }
    }

    public function test_one_open_period_per_department_event_and_address_with_any_closed_history(): void
    {
        $first = $this->database->table('finance_routes')->insertGetId($this->row());
        $this->assertSame(1, (int) $this->database->table('finance_routes')->where('id', $first)->value('open_marker'));
        $this->refused($this->row(), 1062);
        $this->database->table('finance_routes')->insert($this->row(['event_type' => 'void']));
        // Zero duration is a valid empty half-open period: ending at the same microsecond.
        $this->database->table('finance_routes')->where('id', $first)->update(['effective_until' => self::FROM, 'ended_by_user_id' => $this->staff['id']]);
        $this->assertNull($this->database->table('finance_routes')->where('id', $first)->value('open_marker'));
        $this->database->table('finance_routes')->insert($this->row());
        $this->database->table('finance_routes')->insert($this->row(['effective_until' => self::FROM, 'ended_by_user_id' => $this->staff['id']]));
        $this->assertSame(4, $this->database->table('finance_routes')->count());
    }

    public function test_checks_and_foreign_keys_refuse_invalid_rows(): void
    {
        foreach ([
            ['event_type' => 'approval'], ['event_type' => 'REQUEST'], ['email_address' => 'Finance@example.test'], ['email_address' => 'fin ance@example.test'],
            ['email_address' => "finance@example.test\nbcc"], ['email_address' => 'finance.example.test'], ['email_address' => 'a@b@c'],
            ['email_address' => "finance@example.test\n"], ['email_address' => "\rfinance@example.test"],
            ['effective_until' => '2026-10-21 09:59:59.999999', 'ended_by_user_id' => $this->staff['id']],
            ['effective_until' => self::FROM], ['ended_by_user_id' => $this->staff['id']],
        ] as $overrides) {
            $this->refused($this->row($overrides), 4025);
        }
        $this->refused($this->row(['department_id' => 999999999]), 1452);
        $this->refused($this->row(['created_by_user_id' => 999999999]), 1452);
        $this->refused($this->row(['effective_until' => self::FROM, 'ended_by_user_id' => 999999999]), 1452);
        $this->assertSame(0, $this->database->table('finance_routes')->count());
    }

    public function test_populated_table_refuses_rollback(): void
    {
        $this->database->table('finance_routes')->insert($this->row());
        $migration = require base_path('database/migrations/2026_10_21_000035_create_finance_routes_table.php');
        try {
            $migration->down();
            $this->fail('A populated table must not be dropped.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback', $error->getMessage());
        }
        $this->assertTrue(DB::connection('mariadb')->getSchemaBuilder()->hasTable('finance_routes'));
    }
}

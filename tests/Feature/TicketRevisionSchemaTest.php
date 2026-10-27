<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/** Real MariaDB constraints of reservation_revisions (migration 54) and its populated rollback guard. */
class TicketRevisionSchemaTest extends StaffSetupTestCase
{
    private const TABLES = ['reservation_revisions', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private int $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
        $now = DB::raw('UTC_TIMESTAMP(6)');
        $supplier = $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => null, 'normalized_name' => 'مورد', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $this->ticket = $this->database->table('air_tickets')->insertGetId([
            'public_id' => 'TKT-2026-000001', 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'operation_type' => 'issued',
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'Ali',
            'passenger_name' => 'Ali', 'supplier_id' => $supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB12', 'flight_at_utc' => '2026-11-01 10:00:00',
            'currency' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only', 'total_sale_amount' => '1.000',
            'total_cost_amount' => '1.000', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 2,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    private function command(string $key): int
    {
        return $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $this->staff['id'], 'command_type' => 'air_ticket.correct', 'scope_key' => 'air_ticket:'.$this->ticket,
            'idempotency_key' => 'revision-schema-'.$key, 'payload_hash' => str_repeat('c', 64), 'state' => 'processing', 'result_kind' => null,
            'result_id' => null, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => null,
        ]);
    }

    private function row(array $overrides = []): array
    {
        return array_replace([
            'air_ticket_id' => $this->ticket, 'from_version' => 1, 'to_version' => 2, 'before_snapshot' => '{"pnr":"AB11"}',
            'after_snapshot' => '{"pnr":"AB12"}', 'changed_fields' => '["pnr"]', 'reason' => 'تصحيح', 'actor_user_id' => $this->staff['id'],
            'created_at' => '2026-10-27 10:00:00',
        ], $overrides);
    }

    private function refused(array $row, int $code): void
    {
        try {
            $this->database->table('reservation_revisions')->insert($row + ['command_id' => $this->command(bin2hex(random_bytes(4)))]);
            $this->fail("Insert expected to fail with $code.");
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1], $error->getMessage());
        }
    }

    public function test_one_version_step_per_ticket_and_command_and_every_check_refuses_bad_values(): void
    {
        $this->database->table('reservation_revisions')->insert($this->row(['command_id' => $this->command('valid-0001')]));
        $this->assertSame(1, $this->database->table('reservation_revisions')->count());

        foreach ([['to_version' => 3], ['from_version' => 0, 'to_version' => 1], ['reason' => '   '], ['changed_fields' => '[]'], ['changed_fields' => '{"a":1}'],
            ['before_snapshot' => '{}'], ['after_snapshot' => '[1]'], ['before_snapshot' => 'not json']] as $bad) {
            $this->refused($this->row(array_replace(['from_version' => 5, 'to_version' => 6], $bad)), 4025);
        }
        // One transition per ticket and version, in both directions.
        $this->refused($this->row(), 1062);
        $this->refused($this->row(['from_version' => 1, 'to_version' => 2]), 1062);
        $this->refused($this->row(['from_version' => 2, 'to_version' => 3, 'air_ticket_id' => $this->ticket + 1000]), 1452);
        $this->refused($this->row(['from_version' => 2, 'to_version' => 3, 'actor_user_id' => $this->staff['id'] + 1000]), 1452);
        $reused = (int) $this->database->table('reservation_revisions')->value('command_id');
        try {
            $this->database->table('reservation_revisions')->insert($this->row(['from_version' => 2, 'to_version' => 3, 'command_id' => $reused]));
            $this->fail('A command produces at most one revision.');
        } catch (QueryException $error) {
            $this->assertSame(1062, (int) $error->errorInfo[1]);
        }
        $this->assertSame(1, $this->database->table('reservation_revisions')->count());
    }

    public function test_rollback_refuses_populated_revisions(): void
    {
        $this->database->table('reservation_revisions')->insert($this->row(['command_id' => $this->command('valid-0002')]));
        $migration = require database_path('migrations/2026_10_27_000054_create_reservation_revisions_table.php');
        try {
            $migration->down();
            $this->fail('A populated revision table must refuse rollback.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated reservation revisions.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->table('reservation_revisions')->count());
    }
}

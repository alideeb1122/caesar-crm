<?php

namespace Tests\Feature;

use App\Reservations\GroundCreation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GroundTestCase;

/** Real migrated MariaDB constraints of ground_transport_orders and ground_sequences (migrations 55..57). */
class GroundSchemaTest extends GroundTestCase
{
    private int $sequence = 0;

    public function test_orders_have_only_the_approved_columns_keys_and_restrictive_foreign_keys(): void
    {
        $columns = $this->database->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', 'crm_ci_test')->where('TABLE_NAME', 'ground_transport_orders')
            ->orderBy('ORDINAL_POSITION')->pluck('COLUMN_NAME')->all();
        $this->assertSame([
            'id', 'public_id', 'creator_user_id', 'department_id', 'payment_status', 'cash_location', 'cash_method', 'cash_channel', 'customer_type', 'agent_rep_name',
            'customer_name', 'passenger_name', 'supplier_id', 'supplier_name_snapshot', 'origin_location', 'destination_location', 'trip_at_utc',
            'reminder_offset_hours', 'currency', 'total_sale_amount', 'total_cost_amount', 'notes', 'version', 'creation_command_id', 'created_at', 'updated_at',
        ], $columns, 'No stored profit, arrival confirmation, finance status, void/archive or fake finance reference exists.');
        foreach (['ground_transport_orders', 'ground_sequences'] as $table) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION], $table);
        }
        $this->assertSame('NO', $this->database->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', 'crm_ci_test')
            ->where('TABLE_NAME', 'ground_transport_orders')->where('COLUMN_NAME', 'creation_command_id')->value('IS_NULLABLE'));

        $foreign = $this->database->table('information_schema.REFERENTIAL_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', 'crm_ci_test')->where('TABLE_NAME', 'ground_transport_orders')
            ->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME', 'REFERENCED_TABLE_NAME', 'DELETE_RULE', 'UPDATE_RULE'])->map(fn (object $row): array => array_values((array) $row))->all();
        $this->assertSame([
            ['ground_transport_orders_creation_command_foreign', 'command_attempts', 'RESTRICT', 'RESTRICT'],
            ['ground_transport_orders_creator_foreign', 'users', 'RESTRICT', 'RESTRICT'],
            ['ground_transport_orders_department_foreign', 'departments', 'RESTRICT', 'RESTRICT'],
            ['ground_transport_orders_supplier_foreign', 'reservation_suppliers', 'RESTRICT', 'RESTRICT'],
        ], $foreign);

        $indexes = $this->database->table('information_schema.STATISTICS')->where('TABLE_SCHEMA', 'crm_ci_test')->where('TABLE_NAME', 'ground_transport_orders')
            ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get(['INDEX_NAME', 'NON_UNIQUE', 'COLUMN_NAME'])
            ->groupBy('INDEX_NAME')->map(fn ($rows): array => [(int) $rows->first()->NON_UNIQUE, $rows->pluck('COLUMN_NAME')->implode(',')])->all();
        ksort($indexes);
        $this->assertSame([
            'PRIMARY' => [0, 'id'],
            'ground_transport_orders_creation_command_unique' => [0, 'creation_command_id'],
            'ground_transport_orders_creator_created_index' => [1, 'creator_user_id,created_at,id'],
            'ground_transport_orders_department_created_index' => [1, 'department_id,created_at,id'],
            'ground_transport_orders_public_id_unique' => [0, 'public_id'],
            'ground_transport_orders_supplier_created_index' => [1, 'supplier_id,created_at'],
            'ground_transport_orders_trip_index' => [1, 'trip_at_utc,id'],
        ], $indexes);
    }

    public function test_sequence_is_an_initialized_singleton_with_a_positive_counter(): void
    {
        $this->assertSame([[1, '1']], $this->database->table('ground_sequences')->get(['id', 'next_value'])->map(fn (object $row): array => [(int) $row->id, (string) $row->next_value])->all());
        foreach ([
            4025 => fn () => $this->database->table('ground_sequences')->insert(['id' => 2, 'next_value' => 1, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            1062 => fn () => $this->database->table('ground_sequences')->insert(['id' => 1, 'next_value' => 1, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]),
        ] as $code => $statement) {
            $this->assertRefusedWith($code, $statement);
        }
        $this->assertRefusedWith(4025, fn () => $this->database->table('ground_sequences')->where('id', 1)->update(['next_value' => 0]));
        $this->assertSame('1', $this->nextNumber());
    }

    /** A real committed order through the service, then direct copies that differ by one rule. */
    private function base(): array
    {
        $this->creator();
        $publicId = app(GroundCreation::class)->create($this->staffSession, $this->key(), $this->input())['public_id'];
        $row = (array) $this->order($publicId);
        unset($row['id']);

        return $row;
    }

    /** A copy with its own processing command (the creation link is unique) and public ID, then the given changes. */
    private function copy(array $base, array $changes): array
    {
        $this->sequence++;
        $command = $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $this->staff['id'], 'command_type' => 'ground_transport.create', 'scope_key' => 'new',
            'idempotency_key' => 'schema-copy-'.str_pad((string) $this->sequence, 8, '0', STR_PAD_LEFT), 'payload_hash' => str_repeat('a', 64),
            'state' => 'processing', 'result_kind' => null, 'result_id' => null, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => null,
        ]);

        return array_replace($base, ['public_id' => 'GRD-2026-'.str_pad((string) (900000 + $this->sequence), 6, '0', STR_PAD_LEFT), 'creation_command_id' => $command], $changes);
    }

    private function assertRefusedWith(int $code, callable $statement): void
    {
        try {
            $statement();
            $this->fail("Statement expected to fail with $code.");
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1], $error->getMessage());
        }
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_rows_are_refused_by_the_database(array $changes, int $code): void
    {
        $base = $this->base();
        $this->database->table('ground_transport_orders')->insert($this->copy($base, []));
        $this->assertRefusedWith($code, fn () => $this->database->table('ground_transport_orders')->insert($this->copy($base, $changes)));
        $this->assertSame(2, $this->database->table('ground_transport_orders')->count());
    }

    public static function invalidRows(): array
    {
        return [
            'ticket public id' => [['public_id' => 'TKT-2026-000001'], 4025],
            'public id without year' => [['public_id' => 'GRD-000001'], 4025],
            'short public id' => [['public_id' => 'GRD-2026-00001'], 4025],
            'unknown payment' => [['payment_status' => 'unknown'], 4025],
            'account with location' => [['payment_status' => 'on_account'], 4025],
            'transfer without channel' => [['cash_method' => 'transfer'], 4025],
            'capitalized payment' => [['payment_status' => 'Cash_payment'], 4025],
            'cash without location' => [['cash_location' => null], 4025],
            'unknown location' => [['cash_location' => 'damascus'], 4025],
            'installment with location' => [['payment_status' => 'installment'], 4025],
            'unknown customer type' => [['customer_type' => 'agency'], 4025],
            'cash customer with agent' => [['agent_rep_name' => 'Sky'], 4025],
            'agency without agent' => [['customer_type' => 'agent_representative', 'agent_rep_name' => ' '], 4025],
            'cash customer without name' => [['customer_name' => null], 4025],
            'blank passenger' => [['passenger_name' => '  '], 4025],
            'passenger over 190' => [['passenger_name' => str_repeat('م', 191)], 1406],
            'blank supplier snapshot' => [['supplier_name_snapshot' => ''], 4025],
            'blank origin' => [['origin_location' => ' '], 4025],
            'origin beyond TEXT bytes' => [['origin_location' => str_repeat('a', 65536)], 1406],
            'identical route' => [['destination_location' => 'Erbil Airport'], 4025],
            'reminder 6' => [['reminder_offset_hours' => 6], 4025],
            'reminder 0' => [['reminder_offset_hours' => 0], 4025],
            'euro currency' => [['currency' => 'EUR'], 4025],
            'lowercase currency' => [['currency' => 'usd'], 4025],
            'negative sale' => [['total_sale_amount' => '-0.001'], 4025],
            'negative cost' => [['total_cost_amount' => '-1'], 4025],
            'amount overflow' => [['total_sale_amount' => '1000000000000000'], 1264],
            'blank notes' => [['notes' => '  '], 4025],
            'version zero' => [['version' => 0], 4025],
            'missing creation command' => [['creation_command_id' => null], 1048],
            'missing trip' => [['trip_at_utc' => null], 1048],
        ];
    }

    public function test_foreign_and_unique_keys_hold_and_referenced_rows_cannot_be_deleted(): void
    {
        $base = $this->base();
        $order = $this->order($base['public_id']);
        foreach ([
            1452 => fn () => $this->database->table('ground_transport_orders')->insert($this->copy($base, ['creator_user_id' => $this->staff['id'] + 1000])),
            1062 => fn () => $this->database->table('ground_transport_orders')->insert($this->copy($base, ['public_id' => $base['public_id']])),
        ] as $code => $statement) {
            $this->assertRefusedWith($code, $statement);
        }
        $this->assertRefusedWith(1452, fn () => $this->database->table('ground_transport_orders')->insert($this->copy($base, ['department_id' => $this->staff['department'] + 1000])));
        $this->assertRefusedWith(1452, fn () => $this->database->table('ground_transport_orders')->insert($this->copy($base, ['supplier_id' => $this->supplier + 1000])));
        $this->assertRefusedWith(1452, fn () => $this->database->table('ground_transport_orders')->insert(array_replace($this->copy($base, []), ['creation_command_id' => $order->creation_command_id + 1000])));
        $this->assertRefusedWith(1062, fn () => $this->database->table('ground_transport_orders')->insert(array_replace($this->copy($base, []), ['creation_command_id' => $order->creation_command_id])));
        $this->assertRefusedWith(1451, fn () => $this->database->table('command_attempts')->where('id', $order->creation_command_id)->delete());
        $this->assertRefusedWith(1451, fn () => $this->database->table('reservation_suppliers')->where('id', $this->supplier)->delete());
        $this->assertSame(1, $this->database->table('ground_transport_orders')->count());
    }
}

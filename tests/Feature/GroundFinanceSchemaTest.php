<?php

namespace Tests\Feature;

use App\Reservations\GroundCreation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\GroundTestCase;

/**
 * Real MariaDB shape of migration 000058: typed ground owners of reservation files and finance notices, exclusive with the
 * ticket and visa owners, restrictive, and self links kept inside one order; its rollback refuses any ground file or notice.
 */
class GroundFinanceSchemaTest extends GroundTestCase
{
    private const MIGRATION = '2026_10_28_000058_add_ground_finance_references.php';

    /** @var array<string, int> */
    private array $ids = [];

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            // Raw fixture rows that point at the ground notices go first; the shared cleanup removes the rest child first.
            $this->database->table('finance_notifications')->whereNotNull('previous_notification_id')->delete();
            $this->database->table('air_tickets')->delete();
        }
        parent::tearDown();
    }

    /** Two real orders through the service (A with one pending file), and one bare air ticket for exclusivity cases. */
    private function fixtures(): void
    {
        $this->creator();
        foreach (['a' => [[$this->upload()], '1'], 'b' => [[], '2']] as $name => [$files, $key]) {
            $publicId = app(GroundCreation::class)->create($this->staffSession, $this->key($key), $this->input(), $files)['public_id'];
            $this->ids[$name] = (int) $this->order($publicId)->id;
            $this->ids[$name.'_notice'] = (int) $this->database->table('finance_notifications')->where('ground_transport_order_id', $this->ids[$name])->value('id');
        }
        $this->ids['a_file'] = (int) $this->database->table('reservation_attachments')->where('ground_transport_order_id', $this->ids['a'])->value('id');
        $this->ids['ticket'] = $this->database->table('air_tickets')->insertGetId([
            'public_id' => 'TKT-GF-1', 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'operation_type' => 'issued',
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'Ali',
            'passenger_name' => 'Ali', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB12', 'flight_at_utc' => '2026-11-01 10:00:00',
            'currency' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only', 'total_sale_amount' => '1.000',
            'total_cost_amount' => '1.000', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 1,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function file(array $overrides): array
    {
        return array_replace([
            'air_ticket_id' => null, 'ground_transport_order_id' => $this->ids['b'], 'storage_key' => str_repeat('e', 64), 'original_name' => 'a.png', 'safe_name' => 'a.png',
            'mime_type' => 'image/png', 'size_bytes' => 10, 'sha256' => str_repeat('b', 64), 'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $this->staff['id'],
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ], $overrides);
    }

    private function notice(array $overrides): array
    {
        return array_replace([
            'visa_request_id' => null, 'air_ticket_id' => null, 'ground_transport_order_id' => $this->ids['b'], 'record_version' => 2, 'department_id' => $this->staff['department'],
            'creator_user_id' => $this->staff['id'], 'event_type' => 'approved_change', 'event_key' => 'ground-schema-'.bin2hex(random_bytes(4)), 'payload_snapshot' => '{"a":1}',
            'status' => 'queued', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'next_attempt_at' => null, 'delivered_at' => null,
            'previous_notification_id' => $this->ids['b_notice'], 'superseded_by_id' => null,
        ], $overrides);
    }

    private function rejected(callable $operation, int $code, string $case): void
    {
        try {
            $operation();
            $this->fail("$case must be refused.");
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1], $case.': '.$error->getMessage());
        }
    }

    public function test_ground_columns_keys_and_checks_are_typed_restrictive_and_exclusive(): void
    {
        $nullable = fn (string $table, string $column): ?string => $this->database->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', 'crm_ci_test')
            ->where('TABLE_NAME', $table)->where('COLUMN_NAME', $column)->value('IS_NULLABLE');
        $this->assertSame(['YES', 'YES', 'YES', 'YES'], [$nullable('reservation_attachments', 'air_ticket_id'), $nullable('reservation_attachments', 'ground_transport_order_id'),
            $nullable('finance_notifications', 'ground_transport_order_id'), $nullable('finance_notifications', 'visa_request_id')]);
        $foreign = $this->database->table('information_schema.REFERENTIAL_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', 'crm_ci_test')->where('TABLE_NAME', 'reservation_attachments')
            ->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME', 'REFERENCED_TABLE_NAME', 'DELETE_RULE', 'UPDATE_RULE'])->map(fn (object $row): array => array_values((array) $row))->all();
        $this->assertSame([
            ['reservation_attachments_ground_foreign', 'ground_transport_orders', 'RESTRICT', 'RESTRICT'],
            ['reservation_attachments_removed_by_foreign', 'users', 'RESTRICT', 'RESTRICT'],
            ['reservation_attachments_ticket_foreign', 'air_tickets', 'RESTRICT', 'RESTRICT'],
            ['reservation_attachments_uploaded_by_foreign', 'users', 'RESTRICT', 'RESTRICT'],
        ], $foreign);
        $checks = $this->database->table('information_schema.CHECK_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', 'crm_ci_test')->where('TABLE_NAME', 'reservation_attachments')
            ->orderBy('CONSTRAINT_NAME')->pluck('CONSTRAINT_NAME')->all();
        // Including the three RES-B2-30 storage checks of migration 97.
        $this->assertSame(['chk_reservation_attachments_mime_type', 'chk_reservation_attachments_offload', 'chk_reservation_attachments_original_name', 'chk_reservation_attachments_owner',
            'chk_reservation_attachments_purged', 'chk_reservation_attachments_removal', 'chk_reservation_attachments_safe_name', 'chk_reservation_attachments_scan_status',
            'chk_reservation_attachments_scan_times', 'chk_reservation_attachments_sha256', 'chk_reservation_attachments_size', 'chk_reservation_attachments_storage_backend',
            'chk_reservation_attachments_storage_key'], $checks);
        $this->assertSame(['ground_transport_order_id', 'id'], $this->database->table('information_schema.STATISTICS')->where('TABLE_SCHEMA', 'crm_ci_test')
            ->where('TABLE_NAME', 'reservation_attachments')->where('INDEX_NAME', 'reservation_attachments_ground_id_index')->orderBy('SEQ_IN_INDEX')->pluck('COLUMN_NAME')->all());
    }

    public function test_ground_files_and_notices_keep_one_owner_and_links_stay_inside_one_order(): void
    {
        $this->fixtures();
        $this->database->table('reservation_attachments')->insert($this->file([]));
        $this->database->table('finance_notifications')->insert($this->notice(['event_key' => 'ground-schema-linked']));
        $files = $this->database->table('reservation_attachments');
        $notices = $this->database->table('finance_notifications');
        foreach ([
            'file with both owners' => [fn () => (clone $files)->insert($this->file(['storage_key' => str_repeat('f', 64), 'air_ticket_id' => $this->ids['ticket']])), 4025],
            'file without owner' => [fn () => (clone $files)->insert($this->file(['storage_key' => str_repeat('f', 64), 'ground_transport_order_id' => null])), 4025],
            'file of a missing order' => [fn () => (clone $files)->insert($this->file(['storage_key' => str_repeat('f', 64), 'ground_transport_order_id' => $this->ids['b'] + 1000])), 1452],
            'order with files deleted' => [fn () => $this->database->table('ground_transport_orders')->where('id', $this->ids['a'])->delete(), 1451],
            'notice with ground and ticket owners' => [fn () => (clone $notices)->insert($this->notice(['air_ticket_id' => $this->ids['ticket'], 'previous_notification_id' => null])), 4025],
            'notice without owner' => [fn () => (clone $notices)->insert($this->notice(['ground_transport_order_id' => null, 'previous_notification_id' => null])), 4025],
            'notice of a missing order' => [fn () => (clone $notices)->insert($this->notice(['ground_transport_order_id' => $this->ids['b'] + 1000, 'previous_notification_id' => null])), 1452],
            'duplicate ground event' => [fn () => (clone $notices)->insert($this->notice(['record_version' => 1, 'event_type' => 'request', 'previous_notification_id' => null])), 1062],
            'cross-order previous' => [fn () => (clone $notices)->insert($this->notice(['record_version' => 3, 'previous_notification_id' => $this->ids['a_notice']])), 1452],
            'cross-order supersession' => [fn () => (clone $notices)->where('id', $this->ids['b_notice'])->update(['status' => 'superseded_by_correction', 'next_attempt_at' => null, 'superseded_by_id' => $this->ids['a_notice']]), 1452],
            'ticket notice linked to a ground notice' => [fn () => (clone $notices)->insert($this->notice(['ground_transport_order_id' => null, 'air_ticket_id' => $this->ids['ticket']])), 1452],
            'first ground version linked' => [fn () => (clone $notices)->insert($this->notice(['record_version' => 1, 'event_type' => 'void'])), 4025],
            'preparation before creation' => [fn () => (clone $notices)->where('id', $this->ids['b_notice'])->update(['preparation_checked_at' => '2000-01-01 00:00:00']), 4025],
            'notice of order deleted' => [fn () => $this->database->table('ground_transport_orders')->where('id', $this->ids['b'])->delete(), 1451],
            'frozen ground file deleted' => [fn () => $this->database->table('reservation_attachments')->where('id', $this->ids['a_file'])->delete(), 1451],
        ] as $case => [$operation, $code]) {
            $this->rejected($operation, $code, $case);
        }
        $this->assertSame(1, (clone $notices)->where('id', $this->ids['b_notice'])->update(['preparation_checked_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 SECOND')]),
            'A ground notice may carry the preparation marker.');
        $this->assertSame([$this->ids['a_file']], $this->database->table('finance_notification_attachments')->where('finance_notification_id', $this->ids['a_notice'])
            ->pluck('reservation_attachment_id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_rollback_refuses_any_ground_file_or_notice_before_changing_the_schema(): void
    {
        $this->fixtures();
        config()->set('database.default', 'mariadb');
        $refuse = function (string $case): void {
            try {
                (require database_path('migrations/'.self::MIGRATION))->down();
                $this->fail("$case must refuse rollback.");
            } catch (RuntimeException $error) {
                $this->assertSame('Refusing rollback of populated ground transport files or finance notifications.', $error->getMessage(), $case);
            }
            $this->assertTrue($this->database->getSchemaBuilder()->hasColumn('finance_notifications', 'ground_transport_order_id'), $case);
            $this->assertTrue($this->database->getSchemaBuilder()->hasColumn('reservation_attachments', 'ground_transport_order_id'), $case);
            $this->assertSame('YES', $this->database->table('information_schema.COLUMNS')->where('TABLE_SCHEMA', 'crm_ci_test')->where('TABLE_NAME', 'reservation_attachments')
                ->where('COLUMN_NAME', 'air_ticket_id')->value('IS_NULLABLE'), $case);
        };
        $refuse('notices with a file');
        // A file alone, without any notice, still refuses.
        foreach (['finance_recipients', 'finance_notification_attachments'] as $table) {
            $this->database->table($table)->delete();
        }
        $this->database->table('finance_notifications')->delete();
        $refuse('a file alone');
        $this->database->table('reservation_attachments')->delete();
        $this->database->table('finance_notifications')->insert($this->notice(['record_version' => 1, 'event_type' => 'request', 'previous_notification_id' => null]));
        $refuse('a notice alone');
        $this->assertSame(2, $this->database->table('ground_transport_orders')->count());
    }
}

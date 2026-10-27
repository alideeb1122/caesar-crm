<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use App\Reservations\GroundCreation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\GroundTestCase;

/** Real MariaDB internal ground transport creation (S-07-C1): no files, finance notice, reminder or route is involved. */
class GroundCreationTest extends GroundTestCase
{
    private function create(string $key, array $input): array
    {
        return app(GroundCreation::class)->create($this->staffSession, $key, $input);
    }

    private function audit(int $orderId): array
    {
        return json_decode($this->database->table('audit_events')->where('event_type', 'ground_transport.created')->where('subject_id', $orderId)->sole()->after_json, true);
    }

    public function test_employee_creates_one_linked_canonical_order_with_command_audit_and_outbox_only(): void
    {
        $this->creator();
        $this->assertSame(['public_id' => $this->number(1), 'replayed' => false], $this->create($this->key(), $this->input(['notes' => " pick up \r\n at gate 2 "])));

        $order = $this->order($this->number(1));
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->assertEquals((object) [
            'id' => $order->id, 'public_id' => $this->number(1), 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
            'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'customer_type' => 'cash_customer', 'agent_rep_name' => null,
            'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد النقل',
            'origin_location' => 'Erbil Airport', 'destination_location' => 'Duhok', 'trip_at_utc' => '2026-11-01 11:30:00.000000',
            'reminder_offset_hours' => 24, 'currency' => 'USD', 'total_sale_amount' => '150.000', 'total_cost_amount' => '120.500',
            'notes' => "pick up\nat gate 2", 'version' => 1, 'creation_command_id' => $order->creation_command_id, 'created_at' => $now, 'updated_at' => $now,
        ], $order);

        $command = $this->database->table('command_attempts')->sole();
        $this->assertSame([(int) $command->id, $this->staff['id'], 'ground_transport.create', 'new', $this->key(), 'completed', 'ground_transport', (int) $order->id, $now],
            [(int) $order->creation_command_id, (int) $command->actor_user_id, $command->command_type, $command->scope_key, $command->idempotency_key,
                $command->state, $command->result_kind, (int) $command->result_id, $command->completed_at]);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $command->payload_hash);

        $audit = $this->database->table('audit_events')->where('event_type', 'ground_transport.created')->sole();
        $this->assertSame([(int) $user->id, (int) $user->current_role_id, (int) $user->current_department_id, 'ground_transport', (int) $order->id, 'success'],
            [(int) $audit->actor_user_id, (int) $audit->actor_role_id, (int) $audit->actor_department_id, $audit->subject_type, (int) $audit->subject_id, $audit->result]);
        $this->assertSame(['public_id' => $this->number(1), 'currency' => 'USD', 'reminder_offset_hours' => 24, 'version' => 1, 'loss_amount' => null, 'loss_confirmed' => false], $this->audit($order->id));
        foreach (['Ali', 'Erbil', 'Duhok', 'gate', '150', '120'] as $private) {
            $this->assertStringNotContainsString($private, $audit->after_json);
        }

        $outbox = $this->database->table('outbox_events')->where('event_type', 'ground_transport.created')->sole();
        $this->assertSame(['ground_transport.created:'.$order->id, 'ground_transport', (int) $order->id, 'ground_transport_orders:'.$order->id.':v1', 'queued', 0],
            [$outbox->event_key, $outbox->aggregate_kind, (int) $outbox->aggregate_id, $outbox->payload_ref, $outbox->state, (int) $outbox->attempt_count]);
        $this->assertSame(1, $this->database->table('outbox_events')->count(), 'No other event, finance notice or reminder is produced.');
        foreach (['finance_notifications', 'finance_recipients', 'notification_events', 'user_notifications'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame('2', $this->nextNumber());
        $this->assertSame('1', (string) $this->database->table('ticket_sequences')->where('id', 1)->value('next_value'), 'GRD never consumes a TKT number.');
    }

    public function test_reservations_head_creates_like_an_employee(): void
    {
        $this->creator('department_head');
        $this->assertSame(['public_id' => $this->number(1), 'replayed' => false], $this->create($this->key(), $this->input()));
        $this->assertSame([$this->staff['id'], $this->staff['department']], [(int) $this->order($this->number(1))->creator_user_id, (int) $this->order($this->number(1))->department_id]);
    }

    #[DataProvider('clients')]
    public function test_independent_payment_and_customer_axes_store_only_their_canonical_fields(array $overrides, ?string $location, ?string $customer, ?string $agent): void
    {
        $this->creator();
        $order = $this->order($this->create($this->key(), $this->input($overrides))['public_id']);

        $this->assertSame([$location, $customer, $agent], [$order->cash_location, $order->customer_name, $order->agent_rep_name]);
    }

    public static function clients(): array
    {
        return [
            'cash customer' => [[], 'erbil', 'Ali Hassan', null],
            'installment drops hidden location' => [['payment_status' => 'installment', 'cash_location' => 'uae'], null, 'Ali Hassan', null],
            'cash agent without customer' => [['customer_type' => 'agent_representative', 'agent_rep_name' => ' وكيل ', 'customer_name' => null, 'cash_location' => 'syria'], 'syria', null, 'وكيل'],
            'installment agent with customer' => [['payment_status' => 'installment', 'customer_type' => 'agent_representative', 'agent_rep_name' => 'وكيل'], null, 'Ali Hassan', 'وكيل'],
        ];
    }

    public function test_loss_requires_confirmation_and_only_the_confirmed_loss_is_audited(): void
    {
        $this->creator();
        $loss = $this->input(['total_sale_amount' => '100', 'total_cost_amount' => '120.5']);
        $this->refused(fn () => $this->create($this->key(), $loss), ValidationException::class, 'loss_confirmed');

        $order = $this->order($this->create($this->key(), $loss + ['loss_confirmed' => '1'])['public_id']);
        $this->assertSame(['100.000', '120.500', $this->number(1)], [$order->total_sale_amount, $order->total_cost_amount, $order->public_id]);
        $this->assertSame(['loss_amount' => '-20.500', 'loss_confirmed' => true], array_slice($this->audit($order->id), 4));
    }

    public function test_hr_owner_and_other_department_staff_cannot_create_even_with_malformed_input(): void
    {
        $this->creator();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA']);
        $this->refused(fn () => $this->create('bad', ['public_id' => 'GRD-1']), AuthorizationException::class);
        $this->refused(fn () => app(GroundCreation::class)->create($this->session, $this->key(), $this->input()), ValidationException::class, 'login');
    }

    public function test_hr_cannot_create(): void
    {
        $this->activeStaff('hr');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->refused(fn () => $this->create('bad', []), AuthorizationException::class);
    }

    #[DataProvider('unavailableCreators')]
    public function test_changed_authority_or_logged_out_session_cannot_create(string $change): void
    {
        $this->creator();
        if ($change === 'department') {
            $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        } elseif ($change === 'role') {
            $headRole = $this->database->table('roles')->where('key', 'department_head')->value('id') ?? $this->database->table('roles')->insertGetId([
                'key' => 'department_head', 'name_ar' => 'رئيس قسم', 'name_en' => 'Department head', 'is_system' => 1,
                'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $headRole]);
        } elseif ($change === 'user') {
            $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        } else {
            app(StaffSessions::class)->logout($this->staffSession);
        }
        $this->refused(fn () => $this->create($this->key(), $this->input()), ValidationException::class, 'login');
    }

    public static function unavailableCreators(): array
    {
        return ['inactive department' => ['department'], 'changed role' => ['role'], 'suspended user' => ['user'], 'logged out' => ['logout']];
    }

    public function test_malformed_keys_forged_server_fields_and_wrong_enums_are_refused_without_a_number(): void
    {
        $this->creator();
        foreach (['short', str_repeat('a', 65), 'ground key with spaces', 'ground_key_000001', "ground-key-0001\n"] as $key) {
            $this->refused(fn () => $this->create($key, $this->input()), ValidationException::class, 'idempotency_key');
        }
        foreach (['public_id' => 'GRD-2026-999999', 'creator_user_id' => '1', 'department_id' => '1', 'profit_amount' => '9', 'supplier_name_snapshot' => 'x', 'version' => '2', 'pnr' => 'AB12'] as $field => $value) {
            $this->refused(fn () => $this->create($this->key(), $this->input([$field => $value])), ValidationException::class, $field);
        }
        foreach (['currency' => 'EUR', 'payment_status' => 'cash', 'customer_type' => 'agency', 'reminder_offset_hours' => '48', 'destination_location' => ' erbil  AIRPORT '] as $field => $value) {
            $this->refused(fn () => $this->create($this->key(), $this->input([$field => $value])), ValidationException::class, $field);
        }
    }

    public function test_missing_or_inactive_supplier_is_refused_without_a_number(): void
    {
        $this->creator();
        $this->refused(fn () => $this->create($this->key(), $this->input(['supplier_id' => (string) ($this->supplier + 1000)])), ValidationException::class, 'supplier_id');
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['status' => 'inactive']);
        $this->refused(fn () => $this->create($this->key(), $this->input()), ValidationException::class, 'supplier_id');
    }

    public function test_replay_returns_the_original_even_after_supplier_rename_or_deactivation_without_new_rows(): void
    {
        $this->creator();
        $first = $this->create($this->key(), $this->input());
        $counts = $this->counts();
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['name_ar' => 'اسم جديد', 'normalized_name' => 'اسم جديد', 'status' => 'inactive']);

        // Equivalent spellings and a retained confirmation on a non-loss order do not change the canonical payload.
        $retained = $this->input(['customer_name' => 'Ali Hassan', 'loss_confirmed' => '1', 'reminder_offset_hours' => 24, 'total_sale_amount' => '150.000']);
        $this->assertSame(['public_id' => $first['public_id'], 'replayed' => true], $this->create($this->key(), $retained));
        $this->assertSame($counts, $this->counts());
        $this->assertSame('2', $this->nextNumber());
        $this->assertSame('مورد النقل', $this->order($first['public_id'])->supplier_name_snapshot);
    }

    public function test_same_key_with_changed_payload_is_refused_and_a_new_key_creates_the_next_number(): void
    {
        $this->creator();
        $this->create($this->key(), $this->input());
        foreach ([['destination_location' => 'Zakho'], ['payment_status' => 'installment'], ['reminder_offset_hours' => '12'], ['total_cost_amount' => '120.501']] as $change) {
            $this->refused(fn () => $this->create($this->key(), $this->input($change)), ValidationException::class, 'idempotency_key');
        }

        $this->assertSame(['public_id' => $this->number(2), 'replayed' => false], $this->create($this->key('2'), $this->input(['destination_location' => 'Zakho'])));
    }

    #[DataProvider('failingStatements')]
    public function test_any_failed_write_rolls_back_every_row_and_only_burns_the_reserved_number(string $statement): void
    {
        $this->creator();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $statement): void {
            if ($armed && str_starts_with($query, $statement)) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('Injected write failure.'));
            }
        });
        try {
            $this->create($this->key(), $this->input());
            $this->fail('A write failure must propagate.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Injected write failure.', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame(['orders' => 0, 'commands' => 0, 'audit' => 0, 'outbox' => 0], $this->counts());
        $this->assertSame('2', $this->nextNumber());

        // The burnt number is a permanent gap, never reused.
        $this->assertSame(['public_id' => $this->number(2), 'replayed' => false], $this->create($this->key(), $this->input()));
        $this->assertSame(['orders' => 1, 'commands' => 1, 'audit' => 1, 'outbox' => 1], $this->counts());
    }

    public static function failingStatements(): array
    {
        return [
            'command' => ['insert into `command_attempts`'],
            'order' => ['insert into `ground_transport_orders`'],
            'command completion' => ['update `command_attempts`'],
            'audit' => ['insert into `audit_events`'],
            'outbox' => ['insert into `outbox_events`'],
        ];
    }

    #[DataProvider('staleChanges')]
    public function test_save_transaction_rechecks_access_and_supplier_after_the_number_is_reserved(array $change, string $exception, ?string $field): void
    {
        $this->creator();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $change): void {
            if ($armed && str_starts_with($query, 'update `ground_sequences`')) {
                $armed = false;
                [$table, $values] = $change;
                $this->database->table($table)->where('id', $table === 'departments' ? $this->staff['department'] : $this->supplier)->update($values);
            }
        });
        try {
            $this->create($this->key(), $this->input());
            $this->fail('A stale precheck must not save.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        $this->assertFalse($armed);
        $this->assertSame(['orders' => 0, 'commands' => 0, 'audit' => 0, 'outbox' => 0], $this->counts());
        $this->assertSame('2', $this->nextNumber());
    }

    public static function staleChanges(): array
    {
        return [
            'department moved out of reservations' => [['departments', ['code' => 'VISA']], AuthorizationException::class, null],
            'supplier deactivated' => [['reservation_suppliers', ['status' => 'inactive']], ValidationException::class, 'supplier_id'],
        ];
    }

    #[DataProvider('inconsistencies')]
    public function test_inconsistent_creation_result_fails_explicitly_without_a_second_order(string $change): void
    {
        $this->creator();
        $first = $this->create($this->key(), $this->input());
        if ($change === 'kind') {
            $this->database->table('command_attempts')->update(['result_kind' => 'air_ticket']);
        } else {
            // The stored order must still belong to the replaying actor; another creator's row is never returned.
            $owner = $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
            $this->database->table('ground_transport_orders')->update(['creator_user_id' => $owner]);
        }
        $counts = $this->counts();

        try {
            $this->create($this->key(), $this->input());
            $this->fail('A mismatched creation result must not be treated as a new command.');
        } catch (RuntimeException $error) {
            $this->assertSame('Ground transport create command result is inconsistent.', $error->getMessage());
        }
        $this->assertSame($counts, $this->counts());
        $this->assertSame($first['public_id'], $this->database->table('ground_transport_orders')->sole()->public_id);
    }

    public static function inconsistencies(): array
    {
        return ['other result kind' => ['kind'], 'other creator' => ['creator']];
    }

    public function test_concurrent_identical_commands_create_exactly_one_order_and_conflicts_are_refused(): void
    {
        $this->creator();
        $results = $this->concurrently([[$this->key(), $this->input()], [$this->key(), $this->input()]]);
        usort($results, fn (array $a, array $b): int => (int) $a['replayed'] <=> (int) $b['replayed']);
        $winner = $this->database->table('ground_transport_orders')->sole()->public_id;
        $this->assertContains($winner, [$this->number(1), $this->number(2)]);
        $this->assertSame([['public_id' => $winner, 'replayed' => false], ['public_id' => $winner, 'replayed' => true]], $results);
        $this->assertSame(['orders' => 1, 'commands' => 1, 'audit' => 1, 'outbox' => 1], $this->counts());
        $this->assertSame('3', $this->nextNumber(), 'The losing worker burns its number as a gap.');

        $results = $this->concurrently([[$this->key('2'), $this->input()], [$this->key('2'), $this->input(['destination_location' => 'Zakho'])]]);
        $this->assertCount(1, array_filter($results, fn (array $result): bool => isset($result['public_id'])));
        $refused = array_values(array_filter($results, fn (array $result): bool => isset($result['errors'])));
        $this->assertCount(1, $refused);
        $this->assertArrayHasKey('idempotency_key', $refused[0]['errors']);
        $this->assertSame(['orders' => 2, 'commands' => 2, 'audit' => 2, 'outbox' => 2], $this->counts());
    }

    /** Real PHP workers share the creator session; a held sequence lock keeps both after their prechecks until released. */
    private function concurrently(array $commands): array
    {
        $this->staffSession->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $timestamp, $key, $payload] = $argv;
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            $database = Illuminate\Support\Facades\DB::connection('mariadb');
            $database->statement('SET timestamp = '.(int) $timestamp);
            $database->beforeExecuting(function (string $query): void {
                if (str_starts_with($query, 'select `next_value` from `ground_sequences`')) {
                    fwrite(STDERR, "AT_SEQUENCE\n");
                }
            });
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            try {
                echo json_encode(app(App\Reservations\GroundCreation::class)->create($session, $key, json_decode($payload, true)));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        $timestamp = (string) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        $processes = [];
        foreach ($commands as [$key, $input]) {
            $processes[] = new Process([PHP_BINARY, '-r', $script, $this->staffSession->getId(), $this->sessionDirectory, $timestamp, $key,
                json_encode($input, JSON_THROW_ON_ERROR)], base_path(), ['APP_KEY' => config('app.key')], null, 60);
        }
        $this->database->beginTransaction();
        $this->database->table('ground_sequences')->where('id', 1)->lockForUpdate()->first();
        $barrierReached = false;
        try {
            foreach ($processes as $process) {
                $process->start();
            }
            foreach ($processes as $process) {
                $this->waitForSequence($process);
            }
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), $process->getErrorOutput().$process->getOutput());
            }
            $barrierReached = true;
        } finally {
            $this->database->rollBack();
            if (! $barrierReached) {
                foreach ($processes as $process) {
                    if ($process->isRunning()) {
                        $process->stop(0);
                    }
                }
            }
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    /** Process may buffer stderr before waitUntil installs a callback; inspect the complete buffer, not only new chunks. */
    private function waitForSequence(Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getErrorOutput(), 'AT_SEQUENCE')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Ground worker did not reach its sequence reservation: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }

    public function test_populated_orders_refuse_rollback_of_the_ground_migrations(): void
    {
        $this->creator();
        $this->create($this->key(), $this->input());

        config()->set('database.default', 'mariadb');
        foreach ([
            '2026_10_27_000057_initialize_ground_sequences.php' => 'Cannot roll back ground transport sequence initialization after any number was reserved.',
            '2026_10_27_000056_create_ground_sequences_table.php' => 'Refusing rollback of an initialized ground transport sequence.',
            '2026_10_27_000055_create_ground_transport_orders_table.php' => 'Refusing rollback of populated ground transport orders.',
        ] as $file => $message) {
            try {
                (require database_path('migrations/'.$file))->down();
                $this->fail("$file must refuse rollback.");
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }
        $this->assertSame(1, $this->database->table('ground_transport_orders')->count());
        $this->assertSame('2', $this->nextNumber());
    }
}

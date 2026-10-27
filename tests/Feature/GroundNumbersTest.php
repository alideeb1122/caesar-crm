<?php

namespace Tests\Feature;

use App\Reservations\GroundNumbers;
use OverflowException;
use RuntimeException;
use Tests\Support\GroundTestCase;

/** Real MariaDB GRD counter: permanent, global, separate from TKT, and restored by the shared fixture afterwards. */
class GroundNumbersTest extends GroundTestCase
{
    public function test_numbers_are_sequential_padded_and_never_reset_by_a_new_year(): void
    {
        $numbers = app(GroundNumbers::class);
        $this->assertSame([$this->number(1), $this->number(2)], [$numbers->reserve(), $numbers->reserve()]);

        $this->clock(1830000000);
        $this->assertSame('2027', (string) $this->database->selectOne('SELECT YEAR(UTC_TIMESTAMP()) AS year')->year);
        $this->assertSame('GRD-2027-000003', $numbers->reserve());
        $this->assertSame('4', $this->nextNumber());
        $this->assertSame('1', (string) $this->database->table('ticket_sequences')->where('id', 1)->value('next_value'), 'The TKT counter is independent.');
    }

    public function test_numbers_grow_beyond_six_digits_and_refuse_overflow(): void
    {
        $numbers = app(GroundNumbers::class);
        $this->database->table('ground_sequences')->where('id', 1)->update(['next_value' => 1234567]);
        $this->assertSame($this->number(1234567), $numbers->reserve());

        $this->database->table('ground_sequences')->where('id', 1)->update(['next_value' => PHP_INT_MAX - 1]);
        $this->assertSame($this->number(PHP_INT_MAX - 1), $numbers->reserve());
        try {
            $numbers->reserve();
            $this->fail('The counter must not advance past PHP_INT_MAX.');
        } catch (OverflowException $error) {
            $this->assertSame('Ground transport sequence cannot be advanced safely.', $error->getMessage());
        }
        $this->assertSame((string) PHP_INT_MAX, $this->nextNumber());
    }

    public function test_reservation_refuses_an_outer_transaction_and_a_missing_counter(): void
    {
        $this->database->beginTransaction();
        try {
            app(GroundNumbers::class)->reserve();
            $this->fail('A number must not be reserved inside an outer transaction.');
        } catch (RuntimeException $error) {
            $this->assertSame('Reserve a ground transport number before starting the ground transport transaction.', $error->getMessage());
        } finally {
            $this->database->rollBack();
        }
        $this->assertSame('1', $this->nextNumber());

        // The shared tearDown recreates the singleton, so later tests and rollbacks see the initialized unused counter.
        $this->database->table('ground_sequences')->delete();
        try {
            app(GroundNumbers::class)->reserve();
            $this->fail('An uninitialized counter must not produce a number.');
        } catch (RuntimeException $error) {
            $this->assertSame('Ground transport sequence has not been initialized.', $error->getMessage());
        }
    }

    public function test_used_counter_refuses_rollback_of_its_initialization_and_table(): void
    {
        app(GroundNumbers::class)->reserve();

        config()->set('database.default', 'mariadb');
        foreach ([
            '2026_10_27_000057_initialize_ground_sequences.php' => 'Cannot roll back ground transport sequence initialization after any number was reserved.',
            '2026_10_27_000056_create_ground_sequences_table.php' => 'Refusing rollback of an initialized ground transport sequence.',
        ] as $file => $message) {
            try {
                (require database_path('migrations/'.$file))->down();
                $this->fail("$file must refuse rollback.");
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }
        $this->assertSame('2', $this->nextNumber());
    }
}

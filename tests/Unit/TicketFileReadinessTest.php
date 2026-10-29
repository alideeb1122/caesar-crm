<?php

namespace Tests\Unit;

use App\Finance\FinanceMessage;
use App\Reservations\TicketFileReadiness;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The D-262 ticket file rule: Staging plus its own flag only, no head release, air tickets only, and an honest unscanned label. */
class TicketFileReadinessTest extends TestCase
{
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function tearDown(): void
    {
        $this->app->instance('env', 'testing');
        parent::tearDown();
    }

    private function exception(string $environment, mixed $flag, mixed $visaFlag = false): TicketFileReadiness
    {
        $this->app->instance('env', $environment);
        config()->set('reservations.unscanned_test_release', $flag);
        config()->set('visa.unscanned_test_release', $visaFlag);

        return app(TicketFileReadiness::class);
    }

    public static function environments(): array
    {
        return [
            'staging with the flag' => ['staging', true, false, true],
            'staging without the flag' => ['staging', false, false, false],
            'staging with only the visa flag' => ['staging', false, true, false],
            'staging with a string flag' => ['staging', 'true', false, false],
            'production with the flag' => ['production', true, true, false],
            'local with the flag' => ['local', true, false, false],
            'testing with the flag' => ['testing', true, false, false],
            'Staging in another case' => ['Staging', true, false, false],
        ];
    }

    #[DataProvider('environments')]
    public function test_exception_is_active_only_on_exact_staging_with_its_own_boolean_flag(string $environment, mixed $flag, mixed $visa, bool $active): void
    {
        $readiness = $this->exception($environment, $flag, $visa);
        // D-262: no release row is needed; a never released saved file is the test file.
        $file = (object) ['air_ticket_id' => 7, 'scan_status' => 'pending_scan', 'removed_at' => null, 'sha256' => self::SHA, 'released_sha256' => null];

        $this->assertSame($active, $readiness->exceptionActive());
        $this->assertSame($active, $readiness->unscannedTest($file));
        $this->assertSame($active, $readiness->usable($file));
    }

    public function test_unscanned_test_needs_an_active_pending_scan_air_ticket_file_and_is_never_a_scan_result(): void
    {
        $readiness = $this->exception('staging', true);
        $file = fn (array $values): object => (object) array_replace(['air_ticket_id' => 7, 'scan_status' => 'pending_scan', 'removed_at' => null, 'sha256' => self::SHA], $values);

        $this->assertTrue($readiness->unscannedTest($file([])));
        $this->assertTrue($readiness->unscannedTest($file(['released_sha256' => str_repeat('b', 64)])), 'a historical release never decides it');
        $this->assertFalse($readiness->unscannedTest($file(['air_ticket_id' => null])), 'a Ground file');
        $this->assertFalse($readiness->usable($file(['air_ticket_id' => null])), 'a Ground file');
        $this->assertFalse($readiness->unscannedTest((object) ['scan_status' => 'pending_scan', 'removed_at' => null]), 'no owning ticket proven');
        $this->assertFalse($readiness->unscannedTest($file(['removed_at' => '2026-10-28 08:00:00.000000'])), 'removed');
        $this->assertFalse($readiness->unscannedTest($file(['scan_status' => 'removed', 'removed_at' => '2026-10-28 08:00:00.000000'])), 'removed by correction');
        $this->assertFalse($readiness->unscannedTest($file(['scan_status' => 'quarantined'])), 'quarantined');
        $this->assertFalse($readiness->usable($file(['scan_status' => 'quarantined'])));
        $this->assertFalse($readiness->unscannedTest($file(['scan_status' => 'available'])), 'a scanned file is not labelled unscanned');
        $this->assertTrue($readiness->usable($file(['scan_status' => 'available'])), 'a genuinely scanned file');
        $this->assertFalse($readiness->usable($file(['scan_status' => 'available', 'removed_at' => '2026-10-28 08:00:00.000000'])));
        // A test file is never a scan result, so the availability rule of the sender still refuses it on its own.
        $this->assertFalse(FinanceMessage::ticketFileReady((object) ['scan_status' => 'pending_scan', 'scanned_at' => null, 'available_at' => null, 'created_at' => '2026-10-28 07:00:00',
            'removed_at' => null, 'checked_at' => '2026-10-28 09:00:00', 'notice_created_at' => '2026-10-28 07:00:00', 'released_sha256' => null]));
    }

    public static function notices(): array
    {
        return [
            'creation ar' => ['ar', []],
            'creation en' => ['en', []],
            'correction ar' => ['ar', ['event_type' => 'approved_change', 'record_version' => 2, 'previous_version' => 1, 'reason' => 'سبب', 'corrected_at' => '2026-10-28 08:00:00.000000',
                'corrected_by_user_id' => 9, 'changes' => ['pnr' => ['before' => 'AB12CD', 'after' => 'ZZ99YY']]]],
            'correction en' => ['en', ['event_type' => 'approved_change', 'record_version' => 2, 'previous_version' => 1, 'reason' => 'Reason', 'corrected_at' => '2026-10-28 08:00:00.000000',
                'corrected_by_user_id' => 9, 'changes' => ['pnr' => ['before' => 'AB12CD', 'after' => 'ZZ99YY']]]],
        ];
    }

    #[DataProvider('notices')]
    public function test_ticket_mail_names_released_unscanned_files_in_both_parts_and_nothing_otherwise(string $locale, array $overrides): void
    {
        $payload = array_replace([
            'module' => 'air_ticket', 'public_id' => 'TKT-2026-000007', 'event_type' => 'request', 'record_version' => 1, 'department_id' => 4,
            'creator_user_id' => 9, 'created_at' => '2026-10-26 07:00:00.000000', 'locale' => $locale,
            'record' => ['operation_type' => 'full_refund', 'passenger_name' => 'P', 'pnr' => 'AB12CD', 'customer_type' => 'cash_customer', 'currency_code' => 'USD',
                'payment_status' => 'cash_payment', 'refund_from_supplier' => '80.000', 'refund_to_customer' => '75.250', 'result_amount' => '4.750', 'fare_mode' => null],
            'files' => [['id' => 3, 'name' => 'ticket.pdf', 'sha256' => self::SHA]], 'display' => [],
        ], $overrides);
        $label = trans('finance_mail.unscanned', ['files' => 'ticket.pdf'], $locale);

        $plain = app(FinanceMessage::class)->render($payload, 1);
        $this->assertStringNotContainsString($label, $plain['text']);
        $this->assertStringNotContainsString(e($label), $plain['html']);

        $mail = app(FinanceMessage::class)->render($payload + ['unscanned_files' => ['ticket.pdf']], 1);
        $this->assertStringContainsString($label, $mail['text']);
        $this->assertStringContainsString(e($label), $mail['html']);
    }
}

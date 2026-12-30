<?php

namespace Tests\Unit;

use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** D-262 ticket detail: links only for usable files, an honest unscanned label, and no manual release form for anyone. */
class TicketReleaseViewTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function page(string $locale, string $role, bool $testMode, array $errors = [], bool $asOwner = false, ?object $finance = null, array $extra = []): string
    {
        app()->setLocale($locale);
        $file = fn (int $id, string $name, string $status, bool $unscanned, bool $downloadable): object => (object) ['id' => $id, 'original_name' => $name,
            'mime_type' => 'application/pdf', 'size_bytes' => 2048, 'scan_status' => $status, 'unscanned_test' => $unscanned, 'downloadable' => $downloadable];
        $ticket = (object) [
            'public_id' => 'TKT-2026-000007', 'operation_type' => 'full_refund', 'result_amount' => '4.750', 'is_loss' => false, 'currency' => 'USD',
            'creator_name_ar' => 'منشئ', 'creator_name_en' => null, 'finance' => $finance, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB12CD', 'flight_local' => '2026-11-01 14:30',
            'created_at' => '2026-10-28 09:00:00.000000', 'passenger_name' => 'راكب', 'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => null,
            'payment_status' => 'cash_payment', 'cash_location' => null, 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'refund_to_customer' => '75.250',
            'refund_from_supplier' => '80.000', 'total_sale_amount' => '0.000', 'total_cost_amount' => '0.000', 'fare_mode' => 'total_only', 'lines' => [], 'notes' => null,
            'unscanned_test_mode' => $testMode,
            'attachments' => [$file(12, 'test.pdf', 'pending_scan', $testMode, $testMode), $file(13, 'scanned.pdf', 'available', false, true),
                $file(14, 'held.pdf', 'quarantined', false, false), ...$extra],
        ];

        return view('reservations.tickets.show', [
            'user' => (object) ['id' => 1, 'display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'EMP-1'],
            'department' => (object) ['code' => 'RESERVATIONS', 'status' => 'active', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'asOwner' => $asOwner,
            'ticketRoutes' => $asOwner ? 'owner.reservation-tickets.' : 'staff.reservation-tickets.', 'ticket' => $ticket, 'history' => null,
            // The controller may still pass the old flag; the view ignores it.
            'releaseEnabled' => $testMode && $role === 'department_head',
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_staging_test_mode_labels_unscanned_files_says_automatic_and_offers_no_release_form(string $locale): void
    {
        $waiting = (object) ['id' => 5, 'status' => 'queued', 'next_attempt_at' => null];
        foreach ([['department_head', false], ['employee', false], ['owner', true]] as [$role, $owner]) {
            $html = $this->page($locale, $role, true, [], $owner, $waiting);
            $this->assertStringContainsString(e(__('ticket_file_policy.file_unscanned')), $html, $role);
            $this->assertStringContainsString(e(__('ticket_file_policy.files_note')), $html, $role);
            $this->assertStringContainsString(e(__('ticket_file_policy.waiting_files')), $html, $role);
            // No stale "waits for a scan" copy while test files are eligible.
            $this->assertStringNotContainsString(e(__('finance_recipients.ticket_finance.waiting_files')), $html, $role);
            $this->assertStringNotContainsString(e(__('reservation_ticket_ui.files_note')), $html, $role);
            $this->assertStringNotContainsString('name="attachment_ids[]"', $html, $role);
            $this->assertStringNotContainsString('files/release', $html, $role);
            $this->assertStringNotContainsString('<form method="post"', $html, $role);
            $this->assertStringNotContainsString(e(__('reservation_ticket_ui.release_help')), $html, $role);
            $routes = $owner ? 'owner.reservation-tickets.' : 'staff.reservation-tickets.';
            foreach ([12, 13] as $id) {
                $this->assertStringContainsString('href="'.route($routes.'file', ['publicId' => 'TKT-2026-000007', 'id' => $id, 'lang' => $locale]).'"', $html, $role);
            }
            $this->assertStringNotContainsString('/files/14"', $html, $role);
        }
        // A refusal of the retained compatibility endpoint is still shown to the head, without a form.
        $error = $this->page($locale, 'department_head', true, ['release' => [__('reservation_ticket_ui.release_unavailable')]]);
        $this->assertStringContainsString(e(__('reservation_ticket_ui.release_unavailable')), $error);
        $this->assertStringNotContainsString('name="attachment_ids[]"', $error);
    }

    #[DataProvider('locales')]
    public function test_outside_test_mode_pending_files_wait_for_a_scan_and_nothing_claims_unscanned_delivery(string $locale): void
    {
        $waiting = (object) ['id' => 5, 'status' => 'queued', 'next_attempt_at' => null];
        foreach ([['department_head', false], ['employee', false], ['owner', true]] as [$role, $owner]) {
            $html = $this->page($locale, $role, false, [], $owner, $waiting);
            $this->assertStringNotContainsString(e(__('ticket_file_policy.file_unscanned')), $html, $role);
            $this->assertStringNotContainsString(e(__('ticket_file_policy.files_note')), $html, $role);
            $this->assertStringNotContainsString(e(__('ticket_file_policy.waiting_files')), $html, $role);
            $this->assertStringContainsString(e(__('finance_recipients.ticket_finance.waiting_files')), $html, $role);
            $this->assertStringContainsString(e(__('reservation_ticket_ui.file_pending')), $html, $role);
            $this->assertStringNotContainsString('/files/12"', $html, $role);
            $this->assertStringNotContainsString('name="attachment_ids[]"', $html, $role);
        }
        // A due or delivered notice keeps its own state copy in test mode too.
        $html = $this->page($locale, 'department_head', true, [], false, (object) ['id' => 5, 'status' => 'delivered', 'next_attempt_at' => '2026-10-28 09:00:00']);
        $this->assertStringContainsString(e(__('finance_recipients.ticket_finance.delivered')), $html);
        $this->assertStringNotContainsString(e(__('ticket_file_policy.waiting_files')), $html);
    }

    #[DataProvider('locales')]
    public function test_a_file_removed_by_the_monthly_cleanup_stays_listed_as_unavailable_without_a_link(string $locale): void
    {
        $purged = (object) ['id' => 15, 'original_name' => 'old.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 2048, 'scan_status' => 'available',
            'unscanned_test' => false, 'downloadable' => false, 'purged' => true];
        $html = $this->page($locale, 'employee', false, [], false, null, [$purged]);
        $this->assertStringContainsString('old.pdf', $html);
        $this->assertStringContainsString(e(__('reservation_ticket_ui.file_purged')), $html);
        $this->assertStringNotContainsString('/files/15"', $html);
    }
}

<?php

namespace Tests\Unit;

use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** S-07-S1-T ticket detail: links only for usable files, an honest unscanned label, and the release form for the Staging head alone. */
class TicketReleaseViewTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function page(string $locale, string $role, bool $releaseEnabled, array $errors = [], bool $asOwner = false): string
    {
        app()->setLocale($locale);
        $file = fn (int $id, string $name, string $status, bool $released, bool $downloadable): object => (object) ['id' => $id, 'original_name' => $name,
            'mime_type' => 'application/pdf', 'size_bytes' => 2048, 'scan_status' => $status, 'released' => $released, 'downloadable' => $downloadable];
        $ticket = (object) [
            'public_id' => 'TKT-2026-000007', 'operation_type' => 'full_refund', 'result_amount' => '4.750', 'is_loss' => false, 'currency' => 'USD',
            'creator_name_ar' => 'منشئ', 'creator_name_en' => null, 'finance' => null, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB12CD', 'flight_local' => '2026-11-01 14:30',
            'created_at' => '2026-10-28 09:00:00.000000', 'passenger_name' => 'راكب', 'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => null,
            'payment_status' => 'cash_payment', 'cash_location' => null, 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'refund_to_customer' => '75.250',
            'refund_from_supplier' => '80.000', 'total_sale_amount' => '0.000', 'total_cost_amount' => '0.000', 'fare_mode' => 'total_only', 'lines' => [], 'notes' => null,
            'attachments' => [$file(11, 'pending.pdf', 'pending_scan', false, false), $file(12, 'released.pdf', 'pending_scan', true, $releaseEnabled),
                $file(13, 'scanned.pdf', 'available', false, true), $file(14, 'held.pdf', 'quarantined', false, false)],
        ];

        return view('reservations.tickets.show', [
            'user' => (object) ['id' => 1, 'display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'EMP-1'],
            'department' => (object) ['code' => 'RESERVATIONS', 'status' => 'active', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'asOwner' => $asOwner,
            'ticketRoutes' => $asOwner ? 'owner.reservation-tickets.' : 'staff.reservation-tickets.', 'ticket' => $ticket, 'history' => null, 'releaseEnabled' => $releaseEnabled,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_staging_head_sees_a_csrf_checkbox_release_form_for_unreleased_pending_files_only(string $locale): void
    {
        $html = $this->page($locale, 'department_head', true);

        $this->assertStringContainsString('action="'.route('staff.reservation-tickets.files-release', ['publicId' => 'TKT-2026-000007', 'lang' => $locale]).'"', $html);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="_token" value="[^"]*"/', $html);
        $this->assertSame(1, substr_count($html, 'name="attachment_ids[]"'));
        $this->assertStringContainsString('name="attachment_ids[]" value="11"', $html);
        $this->assertStringContainsString(e(__('reservation_ticket_ui.release_help')), $html);
        $this->assertStringContainsString(__('reservation_ticket_ui.file_unscanned'), $html);
        foreach ([12, 13] as $id) {
            $this->assertStringContainsString('href="'.route('staff.reservation-tickets.file', ['publicId' => 'TKT-2026-000007', 'id' => $id, 'lang' => $locale]).'"', $html);
        }
        foreach ([11, 14] as $id) {
            $this->assertStringNotContainsString('/files/'.$id.'"', $html);
        }
        $error = $this->page($locale, 'department_head', true, ['release' => [__('reservation_ticket_ui.release_bytes')]]);
        $this->assertStringContainsString(e(__('reservation_ticket_ui.release_bytes')), $error);
        // A refusal after the flag was turned off is still explained to the head, without a form.
        $off = $this->page($locale, 'department_head', false, ['release' => [__('reservation_ticket_ui.release_unavailable')]]);
        $this->assertStringContainsString(e(__('reservation_ticket_ui.release_unavailable')), $off);
        $this->assertStringNotContainsString('name="attachment_ids[]"', $off);
    }

    #[DataProvider('locales')]
    public function test_no_release_form_for_employees_owner_or_outside_staging_and_no_unscanned_claim_there(string $locale): void
    {
        foreach ([['employee', true, false], ['department_head', false, false], ['owner', false, true]] as [$role, $enabled, $owner]) {
            // The controller never enables the release for an employee or the Owner; the view also needs the flag passed.
            $html = $this->page($locale, $role, $enabled && $role === 'department_head', [], $owner);
            $this->assertStringNotContainsString('name="attachment_ids[]"', $html, $role);
            $this->assertStringNotContainsString('files/release', $html, $role);
            $this->assertStringNotContainsString('<form method="post"', $html, $role);
        }
        $html = $this->page($locale, 'department_head', false);
        $this->assertStringNotContainsString(__('reservation_ticket_ui.file_unscanned'), $html, 'Outside Staging a release is not usable, so it is not claimed.');
        $this->assertStringNotContainsString('/files/12"', $html);
        $owner = $this->page($locale, 'owner', false, [], true);
        $this->assertStringContainsString('href="'.route('owner.reservation-tickets.file', ['publicId' => 'TKT-2026-000007', 'id' => 13, 'lang' => $locale]).'"', $owner);
    }
}

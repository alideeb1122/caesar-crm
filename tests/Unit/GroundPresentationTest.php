<?php

namespace Tests\Unit;

use App\Reservations\GroundInput;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic rendering of the S-07-U1 ground screens in the real staff shell, without a database. Markup evidence only:
 * authorization, saving and reads are covered by GroundRequestHttpTest against MariaDB.
 */
class GroundPresentationTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $locale): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['id' => 1, 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'account_code' => 'EMP-1'],
            'department' => (object) ['code' => 'RESERVATIONS', 'status' => 'active', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations'],
            'role' => 'employee', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'asOwner' => false,
            'groundRoutes' => 'staff.reservation-ground.', 'catalogLanguageUrl' => '/x',
            'shellSearch' => ['action' => route('staff.reservation-ground.index'), 'label' => 'reservation_ground_ui.search_label', 'submit' => 'reservation_ground_ui.apply', 'max' => 100],
        ];
    }

    private function bag(array $errors): ViewErrorBag
    {
        return (new ViewErrorBag)->put('default', new MessageBag($errors));
    }

    private function keys(array $values, string $prefix = ''): array
    {
        $keys = [];
        foreach ($values as $key => $value) {
            $keys[] = $prefix.$key;
            if (is_array($value)) {
                $keys = [...$keys, ...$this->keys($value, $prefix.$key.'.')];
            }
        }

        return $keys;
    }

    public function test_both_languages_carry_the_same_keys(): void
    {
        $this->assertSame($this->keys(require lang_path('en/reservation_ground_ui.php')), $this->keys(require lang_path('ar/reservation_ground_ui.php')));
    }

    public function test_routes_are_named_and_the_owner_has_no_create_or_supplier_route(): void
    {
        $expected = [
            'staff.reservation-ground.index' => ['GET', 'staff/reservations/ground'], 'staff.reservation-ground.create' => ['GET', 'staff/reservations/ground/create'],
            'staff.reservation-ground.options' => ['GET', 'staff/reservations/ground/options'], 'staff.reservation-ground.store' => ['POST', 'staff/reservations/ground'],
            'staff.reservation-ground.show' => ['GET', 'staff/reservations/ground/{publicId}'],
            'owner.reservation-ground.index' => ['GET', 'owner/reservations/ground'], 'owner.reservation-ground.show' => ['GET', 'owner/reservations/ground/{publicId}'],
        ];
        foreach ($expected as $name => [$method, $uri]) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame($uri, $route->uri(), $name);
            $this->assertContains($method, $route->methods(), $name);
        }
        $ground = array_filter(array_keys(Route::getRoutes()->getRoutesByName()), fn (string $name): bool => str_contains($name, 'reservation-ground.'));
        $this->assertEqualsCanonicalizing(array_keys($expected), array_values($ground));
    }

    #[DataProvider('locales')]
    public function test_create_form_is_native_and_keeps_a_failed_draft(string $locale): void
    {
        $html = view('reservations.ground.create', $this->shell($locale) + [
            'chosen' => (object) ['id' => 7, 'name_ar' => 'مورد', 'name_en' => 'Supplier'], 'options' => null, 'searchError' => null, 'q' => '', 'notice' => null,
            'key' => str_repeat('a', 32), 'old' => ['passenger_name' => 'راكب', 'origin_location' => 'Erbil', 'loss_confirmed' => '1', 'customer_name' => ['x']],
            'outcome' => null, 'keyProblem' => false, 'failed' => true,
            'errors' => $this->bag(['loss_confirmed' => ['confirm'], 'form' => ['no recipients'], 'attachments' => ['File 1: bad']]),
        ])->render();

        foreach (GroundInput::FIELDS as $field) {
            $this->assertMatchesRegularExpression('/name="'.$field.'"/', $html, $field);
        }
        foreach (['name="pnr"', 'adult_count', 'fare_mode', 'refund_', 'arrival', 'correct'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString('name="idempotency_key" value="'.str_repeat('a', 32).'"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('value="راكب"', $html);
        $this->assertStringContainsString('id="ground-error-summary"', $html);
        $this->assertStringContainsString('no recipients', $html);
        $this->assertStringContainsString(__('reservation_ground_ui.files_reselect'), $html);
        $this->assertStringContainsString('<option value="7" selected>', $html);
        // An array old value is never echoed; the confirmed loss stays checked after a failure.
        $this->assertMatchesRegularExpression('/name="customer_name" data-ground-control value=""/', $html);
        $this->assertMatchesRegularExpression('/name="loss_confirmed" value="1" data-ground-loss-confirmed\s+checked/', $html);
        // Route text is uncapped by characters; the conditional and optional controls are not natively required.
        $this->assertDoesNotMatchRegularExpression('/name="(origin|destination)_location"[^>]*maxlength/', $html);
        $this->assertMatchesRegularExpression('/name="passenger_name"[^>]*maxlength="190"[^>]*required/', $html);
        foreach (['customer_name', 'agent_rep_name', 'cash_location', 'attachments\[\]', 'loss_confirmed'] as $field) {
            $this->assertDoesNotMatchRegularExpression('/name="'.$field.'"[^>]*\srequired/', $html, $field);
        }
        foreach (['supplier_id', 'trip_datetime', 'reminder_offset_hours', 'currency', 'total_sale_amount', 'total_cost_amount', 'customer_type', 'payment_status'] as $field) {
            $this->assertMatchesRegularExpression('/name="'.$field.'"[^>]*\srequired/', $html, $field);
        }
        $this->assertMatchesRegularExpression('/type="datetime-local"[^>]*name="trip_datetime"/', $html);
        $this->assertStringContainsString('accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf"', $html);
        // The reminder has no implicit default.
        $this->assertDoesNotMatchRegularExpression('/<option value="(12|24)" selected/', $html);
        $this->assertStringContainsString('action="'.route('staff.reservation-ground.index').'"', $html);
        $this->assertStringContainsString('js/reservation-ground-form.js', $html);
    }

    #[DataProvider('locales')]
    public function test_detail_shows_snapshot_damascus_time_amounts_and_a_textual_loss(string $locale): void
    {
        $order = (object) [
            'public_id' => 'GRD-2026-000001', 'payment_status' => 'cash_payment', 'cash_location' => 'uae', 'customer_type' => 'agent_representative',
            'customer_name' => null, 'agent_rep_name' => 'وكالة', 'passenger_name' => 'راكب', 'supplier_name_snapshot' => 'مورد محفوظ',
            'origin_location' => "Erbil\nAirport", 'destination_location' => 'Duhok', 'trip_at_utc' => '2026-11-01 11:30:00.000000', 'reminder_offset_hours' => 12,
            'currency' => 'IQD', 'total_sale_amount' => '100.000', 'total_cost_amount' => '120.500', 'result_amount' => '-20.500', 'notes' => null, 'version' => 1,
            'created_at' => '2026-10-28 09:00:00.000000', 'creator_name_ar' => 'منشئ', 'creator_name_en' => null,
            'attachments' => [(object) ['original_name' => 'a.pdf', 'size_bytes' => 2048, 'scan_status' => 'pending_scan']],
            'finance' => (object) ['status' => 'queued', 'next_attempt_at' => null],
        ];
        $html = view('reservations.ground.show', $this->shell($locale) + ['order' => $order, 'errors' => $this->bag([])])->render();
        foreach (['مورد محفوظ', '2026-11-01 14:30', '100.000 IQD', '120.500 IQD', '-20.500 IQD', 'وكالة', 'منشئ', 'a.pdf', __('reservation_ground_ui.file_pending'),
            __('reservation_ground_ui.loss_saved', ['amount' => '20.500 IQD']), 'data-ground-finance-status="waiting_files"', __('reservation_ground_ui.cash_locations.uae')] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        // No file link, download, correction, reminder or arrival action exists on the detail.
        // The shared administrative files entry of the staff menu is not a detail action.
        $this->assertDoesNotMatchRegularExpression('/(href|action)="[^"]*(files|download|correct|remind|arrival)/', str_replace('href="'.e(route('staff.department-files.index', ['lang' => $locale])).'"', '', $html));
        $this->assertStringNotContainsString('<form method="post"', $html);
    }

    public function test_list_keeps_filters_and_offers_create_only_to_staff(): void
    {
        $row = (object) ['public_id' => 'GRD-2026-000002', 'payment_status' => 'installment', 'customer_type' => 'cash_customer', 'customer_name' => 'زبون',
            'agent_rep_name' => null, 'passenger_name' => 'راكب', 'origin_location' => 'A', 'destination_location' => 'B', 'trip_at_utc' => '2026-11-01 11:30:00',
            'currency' => 'USD', 'result_amount' => '5.000', 'creator_name_ar' => 'منشئ', 'creator_name_en' => null];
        $items = new LengthAwarePaginator([$row], 1, 25, 1);
        $data = $this->shell('en') + ['items' => $items, 'filters' => ['q' => 'abc', 'currency' => 'USD', 'trip_from' => '2026-11-01'], 'errors' => $this->bag(['trip_to' => ['bad date']])];
        $html = view('reservations.ground.index', $data)->render();
        foreach (['value="abc"', '<option value="USD" selected>', 'value="2026-11-01"', 'bad date', '5.000 USD', '2026-11-01 14:30', route('staff.reservation-ground.create', ['lang' => 'en'])] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString(__('reservation_ground_ui.columns.created_by'), $html);
    }
}

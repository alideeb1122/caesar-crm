<?php

namespace Tests\Unit;

use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic rendering of the S-07-R1 notification center, home summary and ground reminder state in the real staff shell,
 * plus the route and schedule contract, without a database. Authorization, reads and the follow command are covered by
 * NotificationCenterHttpTest and GroundRemindersTest against MariaDB.
 */
class NotificationPresentationTest extends TestCase
{
    private const LONG = 'طريق طويل جداً من مطار أربيل الدولي مروراً بالمدينة القديمة وصولاً إلى فندق في دهوك بلا فواصل';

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
            'role' => 'employee', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x',
            'errors' => (new ViewErrorBag)->put('default', new MessageBag([])),
        ];
    }

    private function item(array $values): object
    {
        return (object) array_replace(['id' => 1, 'title_key' => 'notifications.ground_trip.title', 'summary' => 'Ground order GRD-2026-000001 departs at 2026-11-01 14:30 (Damascus time).',
            'created_at' => '2026-10-31 11:30:00.000000', 'followed_at' => null, 'open' => null, 'details' => null, 'type' => 'ground_trip', 'trip_local' => '2026-11-01 14:30',
            'offset_hours' => 24, 'timing' => 'upcoming', 'followable' => true], $values);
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
        $this->assertSame($this->keys(require lang_path('en/notifications.php')), $this->keys(require lang_path('ar/notifications.php')));
        $this->assertSame($this->keys(require lang_path('en/owner_notification_menu.php')), $this->keys(require lang_path('ar/owner_notification_menu.php')));
        $this->assertSame($this->keys(require lang_path('en/staff_notification_menu.php')), $this->keys(require lang_path('ar/staff_notification_menu.php')));
        $this->assertSame($this->keys(require lang_path('en/sound_cues.php')), $this->keys(require lang_path('ar/sound_cues.php')));
    }

    /** ANNOUNCEMENT-ALERTS: the menu badge, the muted-by-default toggle and the cue come only from what the server rendered. */
    #[DataProvider('locales')]
    public function test_staff_shell_carries_announcement_attention_and_a_muted_sound_toggle_with_only_flashed_outcomes(string $locale): void
    {
        $render = fn (): string => view('notifications.index', $this->shell($locale) + ['items' => new LengthAwarePaginator([], 0, 25, 1), 'filters' => []])->render();
        $html = $render();
        $this->assertSame(2, substr_count($html, 'data-nav-attention="announcements"'), 'Both navigation copies carry the announcements indicator.');
        $this->assertStringContainsString('data-attention-label="'.e(__('staff_notification_menu.announcements', ['count' => ':count'])).'"', $html);
        $this->assertSame(1, substr_count($html, 'data-sound-cues'));
        $this->assertMatchesRegularExpression('/<button[^>]+aria-pressed="false"[^>]+hidden data-sound-cues/', $html, 'Hidden without script and off until turned on.');
        foreach (['mixkit-clear-announce-tones-2861.wav', 'mixkit-positive-notification-951.wav', 'mixkit-click-error-1110.wav'] as $file) {
            $this->assertStringContainsString(asset('audio/mixkit/'.$file), $html);
            $this->assertFileExists(public_path('audio/mixkit/'.$file));
        }
        $this->assertStringContainsString('js/sound-cues.js?v=', $html);
        $this->assertLessThan(strpos($html, 'js/calendar-notification-badge.js?v='), strpos($html, 'js/sound-cues.js?v='), 'The cue listener loads before the poller.');
        $this->assertStringNotContainsString('data-sound-outcome', $html, 'A plain visit carries no outcome.');

        session()->flash('status', 'Saved');
        $this->assertStringContainsString('data-sound-outcome="success"', $render());
        session()->flush();
        session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag(['title' => ['Required']])));
        $this->assertStringContainsString('data-sound-outcome="error"', $render(), 'A flashed validation failure is an error cue.');
        session()->flush();
        session()->flash('notification_error', 'Not saved');
        session()->flash('status', 'Saved');
        $this->assertStringContainsString('data-sound-outcome="error"', $render(), 'An error is never announced as a success.');
        session()->flush();
    }

    public function test_shared_center_preserves_staff_follow_and_adds_owner_calendar_only_routes(): void
    {
        $index = Route::getRoutes()->getByName('staff.notifications.index');
        $follow = Route::getRoutes()->getByName('staff.notifications.follow');
        $this->assertSame(['staff/notifications', ['GET', 'HEAD']], [$index->uri(), $index->methods()]);
        $this->assertSame(['staff/notifications/{id}/follow', ['POST']], [$follow->uri(), $follow->methods()]);
        // D-268 adds a calendar-only Owner inbox, not finance/ground follow authority.
        $found = array_values(array_filter(array_keys(Route::getRoutes()->getRoutesByName()), fn (string $name): bool => str_contains($name, 'notification') && ! str_contains($name, 'finance')));
        sort($found);
        $this->assertSame(['owner.notifications.index', 'owner.notifications.menu', 'owner.notifications.read', 'owner.notifications.read-all', 'owner.notifications.summary', 'staff.notifications.follow', 'staff.notifications.index', 'staff.notifications.menu', 'staff.notifications.read', 'staff.notifications.read-all', 'staff.notifications.summary'], $found);
        foreach (['menu' => ['GET', 'HEAD'], 'read-all' => ['POST']] as $action => $methods) {
            $route = Route::getRoutes()->getByName('owner.notifications.'.$action);
            $this->assertSame(['owner/notifications/'.$action, $methods], [$route->uri(), $route->methods()]);
            $this->assertContains(EnsureOwnerSession::class, $route->gatherMiddleware());
        }
        foreach (['owner', 'staff'] as $scope) {
            $read = Route::getRoutes()->getByName($scope.'.notifications.read');
            $this->assertSame([$scope.'/notifications/{id}/read', ['POST']], [$read->uri(), $read->methods()]);
            $this->assertContains($scope === 'owner' ? EnsureOwnerSession::class : EnsureStaffSession::class, $read->gatherMiddleware());
        }
    }

    #[DataProvider('locales')]
    public function test_center_renders_supported_rows_escaped_with_follow_only_on_unfollowed_reminders(string $locale): void
    {
        $items = new LengthAwarePaginator([
            $this->item(['id' => 11, 'open' => ['staff.reservation-ground.show', ['publicId' => 'GRD-2026-000001']],
                'details' => ['public_id' => 'GRD-2026-000001', 'passenger' => '<script>alert(1)</script>', 'origin' => self::LONG, 'destination' => 'دهوك']]),
            $this->item(['id' => 12, 'timing' => 'trip_passed', 'followable' => false]),
            $this->item(['id' => 13, 'timing' => 'outdated', 'followed_at' => '2026-10-31 12:00:00.000000', 'followable' => false]),
            $this->item(['id' => 14, 'type' => 'finance_failure', 'title_key' => 'finance_alerts.delivery_failed', 'state' => 'open', 'followable' => false,
                'summary' => 'تعذر الإرسال <i>x</i>', 'open' => ['staff.finance-delivery.show', ['id' => 5]]]),
            $this->item(['id' => 15, 'type' => 'finance_failure', 'title_key' => 'finance_alerts.delivery_failed', 'state' => 'resolved', 'followable' => false]),
        ], 30, 25, 1);
        $items->withPath('/staff/notifications')->appends(['lang' => $locale, 'type' => 'ground_trip']);
        $html = view('notifications.index', $this->shell($locale) + ['items' => $items, 'filters' => ['type' => 'ground_trip']])->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString(e('<script>alert(1)</script>'), $html);
        $this->assertStringContainsString(e('تعذر الإرسال <i>x</i>'), $html);
        $this->assertStringContainsString(self::LONG, $html);
        $this->assertSame(5, substr_count($html, 'class="notification-item"'));
        $this->assertSame(2, substr_count($html, 'data-nav-attention="calendar"'), 'Both navigation copies carry the same indicator.');
        $this->assertStringContainsString('data-menu-scope="staff"', $html);
        $this->assertStringContainsString('id="staff-notifications-panel"', $html);
        $this->assertStringContainsString('data-owner-menu-panel>', $html);
        // The header quick action sits outside the closed panel and reuses the staff read-all route and wording.
        $this->assertSame(1, substr_count($html, 'data-owner-quick-read-all>'));
        $this->assertStringContainsString('aria-label="'.e(__('staff_notification_menu.read_all')).'"', $html);
        $this->assertStringContainsString('data-read-all-url="'.e(route('staff.notifications.read-all', ['lang' => $locale])).'"', $html);
        $this->assertStringContainsString('id="staff-notifications-quick-status" role="status"', $html);
        $this->assertStringNotContainsString(route('owner.notifications.read-all'), $html);
        $this->assertSame(1, substr_count($html, 'data-busy-form>'), 'Only the current upcoming reminder can be followed.');
        foreach ([11] as $id) {
            $this->assertStringContainsString('action="'.route('staff.notifications.follow', ['id' => $id, 'lang' => $locale]).'"', $html);
        }
        foreach ([12, 13, 14, 15] as $id) {
            $this->assertStringNotContainsString(route('staff.notifications.follow', ['id' => $id, 'lang' => $locale]), $html);
        }
        $this->assertSame(2, substr_count($html, 'data-notification-hidden'), 'Both reminders without fresh access show only the stored summary.');
        $this->assertStringContainsString('href="'.route('staff.reservation-ground.show', ['publicId' => 'GRD-2026-000001', 'lang' => $locale]).'"', $html);
        $this->assertStringContainsString('href="'.route('staff.finance-delivery.show', ['id' => 5, 'lang' => $locale]).'"', $html);
        foreach (['upcoming', 'trip_passed', 'outdated'] as $timing) {
            $this->assertStringContainsString('data-notification-timing="'.$timing.'"', $html);
        }
        $this->assertStringContainsString('data-notification-state="open"', $html);
        $this->assertStringContainsString('data-notification-state="resolved"', $html);
        $this->assertStringContainsString('data-notification-followed', $html);
        $this->assertStringContainsString('2026-10-31 15:00', $html, 'Follow time is shown in Damascus time.');
        $this->assertStringContainsString('<option value="ground_trip" selected>', $html);
        $this->assertStringContainsString('name="type" value="ground_trip"', $html, 'Following returns to the same filter.');
        $this->assertStringContainsString('css/notifications.css', $html);
        $this->assertStringNotContainsString('<script>', preg_replace('#<script[^>]*src=[^>]*></script>#', '', $html), 'No inline script.');
        $this->assertStringContainsString('page=2', $html);
        $this->assertDoesNotMatchRegularExpression('/class="[^"]*modal/', $html);
    }

    #[DataProvider('locales')]
    public function test_center_empty_filtered_and_unavailable_states_are_distinct(string $locale): void
    {
        $empty = new LengthAwarePaginator([], 0, 25, 1);
        $none = view('notifications.index', $this->shell($locale) + ['items' => $empty, 'filters' => []])->render();
        $this->assertStringContainsString(__('notifications.empty'), $none);
        $filtered = view('notifications.index', $this->shell($locale) + ['items' => $empty, 'filters' => ['status' => 'open']])->render();
        $this->assertStringContainsString(__('notifications.empty_filtered'), $filtered);
        $failed = view('notifications.index', $this->shell($locale) + ['items' => null, 'filters' => []])->render();
        $this->assertStringContainsString('data-notification-unavailable', $failed);
        $this->assertStringNotContainsString(__('notifications.empty'), $failed, 'A failed read is never shown as an empty inbox.');
    }

    #[DataProvider('locales')]
    public function test_home_summary_is_one_calm_line_with_a_link_and_absent_when_null(string $locale): void
    {
        $data = $this->shell($locale) + ['visaSummary' => null];
        $html = view('staff.home', $data + ['reminderSummary' => 2])->render();
        $this->assertStringContainsString(__('notifications.home_pending', ['count' => 2]), $html);
        $this->assertStringContainsString(e(route('staff.notifications.index', ['lang' => $locale, 'type' => 'ground_trip', 'status' => 'open'])), $html);
        $this->assertStringContainsString('href="'.route('staff.notifications.index', ['lang' => $locale]).'"', $html, 'The header bell.');
        $this->assertStringContainsString(__('notifications.home_unavailable'), view('staff.home', $data + ['reminderSummary' => 'unavailable'])->render());
        $this->assertStringNotContainsString('data-reminder-summary', view('staff.home', $data + ['reminderSummary' => null])->render());
    }

    #[DataProvider('locales')]
    public function test_ground_detail_states_never_claim_delivery_before_the_inbox_row(string $locale): void
    {
        $order = (object) [
            'public_id' => 'GRD-2026-000001', 'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer',
            'customer_name' => 'زبون', 'agent_rep_name' => null, 'passenger_name' => 'راكب', 'supplier_name_snapshot' => 'مورد', 'origin_location' => 'A', 'destination_location' => 'B',
            'trip_at_utc' => '2026-11-01 11:30:00.000000', 'reminder_offset_hours' => 24, 'currency' => 'USD', 'total_sale_amount' => '1.000', 'total_cost_amount' => '1.000',
            'result_amount' => '0.000', 'notes' => null, 'version' => 1, 'created_at' => '2026-10-28 09:00:00.000000', 'creator_name_ar' => 'منشئ', 'creator_name_en' => null,
            'attachments' => [], 'finance' => null,
        ];
        $shell = $this->shell($locale) + ['asOwner' => false, 'groundRoutes' => 'staff.reservation-ground.', 'order' => $order];
        $states = [
            'pending' => [['status' => 'pending', 'due_at_utc' => '2026-10-31 11:30:00.000000', 'notified_at' => null, 'cancel_reason' => null], '2026-10-31 14:30', false],
            'notified' => [['status' => 'notified', 'due_at_utc' => '2026-10-31 11:30:00.000000', 'notified_at' => '2026-10-31 11:31:00.000000', 'cancel_reason' => null], '2026-10-31 14:31', true],
            'trip_passed' => [['status' => 'cancelled', 'due_at_utc' => '2026-10-31 11:30:00.000000', 'notified_at' => null, 'cancel_reason' => 'trip_passed'], null, false],
            'superseded' => [['status' => 'cancelled', 'due_at_utc' => '2026-10-31 11:30:00.000000', 'notified_at' => null, 'cancel_reason' => 'superseded'], null, false],
            'unplanned' => [['status' => 'unplanned'], null, false],
            'unavailable' => [['status' => 'unavailable'], null, false],
        ];
        foreach ($states as $key => [$reminder, $time, $link]) {
            $html = view('reservations.ground.show', $shell + ['reminder' => $reminder])->render();
            $this->assertStringContainsString('data-ground-reminder-state="'.$key.'"', $html, $key);
            if ($time !== null) {
                $this->assertStringContainsString($time, $html, $key);
            }
            $this->assertSame($link, str_contains($html, e(route('staff.notifications.index', ['lang' => $locale, 'type' => 'ground_trip']))), $key);
            $this->assertDoesNotMatchRegularExpression('/(href|action)="[^"]*(files|download|correct|remind|arrival)/', str_replace('href="'.e(route('staff.department-files.index', ['lang' => $locale])).'"', '', $html), $key);
            $this->assertStringNotContainsString('<form method="post"', $html, $key);
        }
        // The Owner reads the state without a link to a personal inbox it does not have.
        $owner = view('reservations.ground.show', array_replace($shell, ['role' => 'owner']) + ['reminder' => $states['notified'][0]])->render();
        $this->assertStringContainsString('data-ground-reminder-state="notified"', $owner);
        $this->assertStringNotContainsString(e(route('staff.notifications.index', ['lang' => $locale, 'type' => 'ground_trip'])), $owner);
    }

    public function test_reminders_run_every_minute_on_staging_only_with_a_bounded_limit(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $events = array_values(array_filter(app(Schedule::class)->events(), fn ($event) => str_contains($event->command ?? '', 'reservations:ground-reminders')));
        $this->assertCount(1, $events);
        $this->assertStringContainsString('--limit=25', $events[0]->command);
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertTrue($events[0]->runsInEnvironment('staging'));
        $this->assertFalse($events[0]->runsInEnvironment('production'));
        $this->assertFalse($events[0]->runsInEnvironment('local'));
    }

    public static function invalidLimits(): array
    {
        return [['0'], ['101'], ['invalid'], ['1.5'], ['-1']];
    }

    #[DataProvider('invalidLimits')]
    public function test_invalid_limit_refuses_without_database_work(string $limit): void
    {
        DB::shouldReceive('connection')->never();
        $this->artisan('reservations:ground-reminders', ['--limit' => $limit])->expectsOutputToContain('limit must be 1-100')->assertExitCode(1);
    }
}

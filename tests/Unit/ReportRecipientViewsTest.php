<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CRM-V5-22 with synthetic data and no database: the Owner's recipients page keeps the Owner's address fixed, offers only the
 * commands of each state and says what is empty or unverified; a report's copies are counted without an address. Access,
 * private deliveries and retries are proven over HTTP in DepartmentDailyReportsHttpTest and HrWorkspaceHttpTest on MariaDB.
 */
class ReportRecipientViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function page(string $locale, array $page): string
    {
        app()->setLocale($locale);
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'OWN-TEST'];

        return view('owner.report-recipients', OwnerController::presentation($locale, $owner, 'settings') + ['errors' => new ViewErrorBag, 'languageUrl' => '/x', 'pageTitle' => 'x',
            'page' => $page + ['owner' => 'owner@example.test', 'verified' => true, 'recipients' => []]])->render();
    }

    #[DataProvider('locales')]
    public function test_settings_keeps_its_own_route_and_links_to_report_recipients(string $locale): void
    {
        app()->setLocale($locale);
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'OWN-TEST'];
        $shell = OwnerController::presentation($locale, $owner, 'settings');
        $this->assertSame(route('owner.page', ['page' => 'settings', 'lang' => $locale]), $shell['workspaceUrls']['settings']);
        $html = view('owner.workspace', $shell + ['errors' => new ViewErrorBag, 'languageUrl' => '/x'])->render();
        $this->assertStringContainsString('href="'.route('owner.report-recipients.index', ['lang' => $locale]).'"', $html);
    }

    #[DataProvider('locales')]
    public function test_the_owner_address_is_fixed_and_an_empty_or_unverified_list_says_so(string $locale): void
    {
        $empty = $this->page($locale, []);
        $this->assertStringContainsString('owner@example.test', $empty);
        $this->assertStringContainsString('data-report-recipients-empty', $empty);
        $this->assertStringNotContainsString('data-report-owner-unverified', $empty);
        $this->assertStringNotContainsString('report_recipients.', strip_tags($empty), 'Every text is translated.');
        $this->assertSame(1, substr_count($empty, 'action="'.route('owner.report-recipients.store').'"'), 'Only the add form exists; the Owner has no command.');
        $this->assertStringNotContainsString(route('owner.report-recipients.index').'/', $empty);
        $this->assertStringContainsString('data-report-owner-unverified', $this->page($locale, ['owner' => null, 'verified' => false]));
    }

    #[DataProvider('locales')]
    public function test_each_state_offers_its_own_commands_and_the_latest_outcome(string $locale): void
    {
        $row = fn (int $id, string $status, ?string $state, ?string $error = null): object => (object) ['id' => $id, 'email_address' => "copy$id@example.test", 'status' => $status,
            'created_at' => '2026-12-22 07:00:00', 'attempted_at' => $state === null ? null : '2026-12-22 08:00:00', 'delivery_error' => $error, 'last_state' => $state];
        $html = $this->page($locale, ['recipients' => [$row(1, 'active', 'delivered'), $row(2, 'active', 'failed', 'smtp_rejected'), $row(3, 'disabled', null)]]);
        $url = fn (int $id, string $command): string => 'action="'.route('owner.report-recipients.change', ['id' => $id, 'command' => $command]).'"';
        foreach ([[1, 'disable'], [1, 'remove'], [3, 'enable'], [3, 'remove']] as [$id, $command]) {
            $this->assertStringContainsString($url($id, $command), $html);
        }
        $this->assertStringNotContainsString($url(1, 'enable'), $html);
        $this->assertStringNotContainsString($url(3, 'disable'), $html);
        $this->assertStringContainsString(e(__('department_reports.errors.smtp_rejected')), $html);
        $this->assertStringContainsString('data-report-recipient-last="failed"', $html);
        $this->assertStringContainsString(e(__('report_recipients.never')), $html);
        // Every glyph of the page is bundled.
        $bundled = file_get_contents(public_path('ui/vuexy/icons.css'));
        preg_match_all('/tabler-([a-z0-9-]+)/', strstr($html, 'data-report-owner'), $icons);
        foreach (array_unique($icons[1]) as $icon) {
            $this->assertStringContainsString('.tabler-'.$icon.' {', $bundled, $icon);
        }
    }

    public function test_copies_show_counts_only_and_the_commands_are_owner_posts(): void
    {
        app()->setLocale('en');
        $this->assertSame('', trim(preg_replace('/\{\{--.*?--\}\}/s', '', view('report-recipients._copies', ['copies' => null])->render())));
        $html = view('report-recipients._copies', ['copies' => ['total' => 3, 'delivered' => 1, 'uncertain' => 1, 'retryable' => 1]])->render();
        $this->assertStringContainsString('Additional copies sent: 1 of 3. Uncertain: 1.', $html);
        foreach (['index' => 'GET', 'store' => 'POST', 'change' => 'POST'] as $name => $method) {
            $this->assertContains($method, Route::getRoutes()->getByName('owner.report-recipients.'.$name)->methods());
        }
        $this->assertSame(['enable', 'disable', 'remove'], explode('|', Route::getRoutes()->getByName('owner.report-recipients.change')->wheres['command']));
    }
}

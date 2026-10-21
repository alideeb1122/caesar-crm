<?php

namespace Tests\Unit;

use App\Finance\FinanceRoutes;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of the finance recipient screens: markup, escaping and view contracts only. Neither a
 * browser check nor authorization evidence (see FinanceRoutesHttpTest on MariaDB).
 */
class FinanceRecipientsViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function row(int $id, string $event, ?string $until = null): object
    {
        return (object) ['id' => $id, 'department_id' => 1, 'event_type' => $event, 'email_address' => "finance{$id}@example.test",
            'effective_from' => '2026-10-21 10:00:00.000000', 'effective_until' => $until, 'created_name_ar' => '<b>رئيس</b>', 'created_name_en' => '<b>Head</b>',
            'ended_name_ar' => $until === null ? null : 'رئيس', 'ended_name_en' => $until === null ? null : 'Head',
            'department_name_ar' => 'قسم <i>الفيزا</i>', 'department_name_en' => 'Visa <i>dept</i>'];
    }

    private function headPage(string $locale, array $old = [], array $errors = [], ?string $outcome = null): string
    {
        app()->setLocale($locale);
        $open = array_fill_keys(FinanceRoutes::EVENTS, []);
        $open['request'] = [$this->row(5, 'request')];

        return view('finance.recipients.index', [
            'user' => (object) ['display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa'],
            'role' => 'department_head', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x',
            'open' => $open, 'perPage' => 25, 'keys' => ['add' => str_repeat('a', 32), 'end' => [5 => str_repeat('e', 32)]], 'old' => $old, 'outcome' => $outcome,
            'history' => new LengthAwarePaginator([$this->row(5, 'request'), $this->row(4, 'void', '2026-10-21 10:00:00.000000')], 30, 25, 1, ['path' => '/staff/finance/recipients']),
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_head_page_shows_per_event_lists_empty_warnings_end_forms_history_and_no_sending_claim(string $locale): void
    {
        $html = $this->headPage($locale);
        $this->assertStringContainsString(e(__('finance_recipients.not_sending')), $html);
        $this->assertSame(3, substr_count($html, e(__('finance_recipients.empty_warning'))), 'Three event kinds have no recipient.');
        foreach (FinanceRoutes::EVENTS as $event) {
            $this->assertStringContainsString('<option value="'.$event.'"', $html);
        }
        $this->assertStringContainsString('/staff/finance/recipients/5/end', $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.str_repeat('e', 32).'"', $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.str_repeat('a', 32).'"', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('rel="next"', $html);
        $this->assertStringNotContainsString('name="department', $html, 'The department is never sent by the client.');
        $this->assertStringNotContainsString('name="effective', $html, 'No caller-provided effective time.');
    }

    #[DataProvider('locales')]
    public function test_failed_add_keeps_its_key_event_and_typed_email_and_uncertain_is_not_success(string $locale): void
    {
        $old = ['command' => 'add', 'key' => str_repeat('a', 32), 'event_type' => 'void', 'email' => 'bad "<x>"'];
        $html = $this->headPage($locale, $old, ['email' => ['invalid']], 'uncertain');
        $this->assertMatchesRegularExpression('/<option value="void"\s+selected/', $html);
        $this->assertStringContainsString('value="'.e('bad "<x>"').'"', $html);
        $this->assertStringContainsString(e(__('finance_recipients.uncertain')), $html);
        $this->assertStringNotContainsString(e(__('finance_recipients.done.add')), $html);
    }

    #[DataProvider('locales')]
    public function test_owner_page_is_read_only_with_department_names_escaped(string $locale): void
    {
        app()->setLocale($locale);
        $html = view('owner.finance-recipients', [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'owner' => (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'O-1'],
            'current' => 'finance-recipients', 'overviewUrl' => '/owner', 'sessionsUrl' => '/owner/sessions', 'departmentsUrl' => '/owner/departments',
            'workspaceUrls' => array_fill_keys([...array_merge(...array_values(config('owner_workspace'))), 'employees'], '/owner/x'),
            'financeRecipientsUrl' => '/owner/finance-recipients', 'languageUrl' => '/owner/finance-recipients?lang=x', 'errors' => new ViewErrorBag,
            'routes' => new LengthAwarePaginator([$this->row(4, 'void', '2026-10-21 10:00:00.000000')], 1, 25, 1), 'perPage' => 25,
        ])->render();
        $this->assertStringNotContainsString('method="post" data-busy-form action="'.e('/staff/finance'), $html);
        $this->assertStringNotContainsString('/end', $html);
        $this->assertStringContainsString(e($locale === 'ar' ? 'قسم <i>الفيزا</i>' : 'Visa <i>dept</i>'), $html);
        $this->assertStringContainsString('href="/owner/finance-recipients"', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
    }
}

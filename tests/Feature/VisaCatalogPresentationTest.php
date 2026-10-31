<?php

namespace Tests\Feature;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of the catalog screens. This proves markup, escaping and view contracts only;
 * it is neither a real browser check nor authorization evidence (see VisaCatalogHttpTest on MariaDB).
 */
class VisaCatalogPresentationTest extends TestCase
{
    private const XSS = '<script>alert("x")</script>';

    private function shell(string $locale, array $department = []): array
    {
        return [
            'user' => (object) ['display_name_ar' => 'رئيس القسم', 'display_name_en' => 'Head', 'account_code' => 'S-000123'],
            'department' => (object) ($department + ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa department']),
            'role' => 'department_head', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'errors' => new ViewErrorBag,
        ];
    }

    private function row(int $id, array $overrides = []): object
    {
        return (object) ($overrides + ['id' => $id, 'name_ar' => 'مصر '.$id, 'name_en' => 'Egypt '.$id, 'status' => 'active', 'display_order' => $id,
            'created_at' => '2026-10-17 08:00:00.000000', 'updated_at' => '2026-10-17 08:00:00.000000']);
    }

    private function page(array $rows, int $total = 0, int $page = 1, string $path = '/staff/visa/catalog/country'): LengthAwarePaginator
    {
        return new LengthAwarePaginator($rows, max($total, count($rows)), 25, $page, ['path' => $path]);
    }

    private function index(string $locale, array $data): string
    {
        app()->setLocale($locale);

        return view('visa.catalog.index', $data + $this->shell($locale) + [
            'kind' => 'country', 'listKind' => 'country', 'country' => null, 'filters' => [], 'draft' => [], 'similar' => null,
            'items' => $this->page([]), 'catalogLanguageUrl' => '/staff/visa/catalog/country?lang='.($locale === 'ar' ? 'en' : 'ar'),
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_country_list_uses_vuexy_pills_responsive_rows_and_escaped_names(string $locale): void
    {
        $html = $this->index($locale, ['items' => $this->page([$this->row(1, ['name_ar' => self::XSS, 'name_en' => null]), $this->row(2, ['status' => 'inactive'])], 60, 2)]);

        $this->assertStringContainsString('dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"', $html);
        $this->assertStringContainsString('class="nav nav-pills', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"') - substr_count($html, 'class="page-link" aria-current="page"'));
        $this->assertStringNotContainsString('role="tab"', $html);
        $this->assertStringNotContainsString('data-bs-toggle', $html);
        foreach (['country', 'supplier', 'type', 'service'] as $kind) {
            $this->assertStringContainsString('/staff/visa/catalog/'.$kind.'?lang='.$locale, $html);
        }
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertStringContainsString(e(self::XSS), $html);
        $this->assertMatchesRegularExpression('#css/visa-catalog\.css\?v=[0-9a-f]{12}#', $html);
        $this->assertStringContainsString('data-label="'.trans('visa_catalog.actions', [], $locale).'"', $html);
        $this->assertStringContainsString('class="visa-catalog-actions"', $html);
        $this->assertStringNotContainsString('table-responsive visa-catalog-table-wrap', $html);
        $this->assertMatchesRegularExpression('#class="btn btn-sm btn-outline-primary" href="[^"]+/type\?country_id=2&amp;lang='.$locale.'"#', $html);
        $this->assertStringNotContainsString('class="page-link" aria-current="page"', $html);
        $this->assertStringContainsString(trans('visa_catalog.statuses.inactive', [], $locale), $html);
        $this->assertStringContainsString('/staff/visa/catalog/country/2/edit?lang='.$locale, $html);
        $this->assertStringContainsString('/staff/visa/catalog/country/2/activity?lang='.$locale, $html);
        $this->assertStringContainsString('/staff/visa/catalog/type?country_id=2&amp;lang='.$locale, $html);
        $this->assertStringContainsString(trans('visa_catalog.page_of', ['current' => 2, 'last' => 3, 'total' => 60], $locale), $html);
        $this->assertStringContainsString('rel="prev"', $html);
        // Menu link for the active VISA head; the server still authorizes every request independently.
        $this->assertStringContainsString('tabler-e-passport', $html);
        $this->assertStringContainsString('/staff/visa/catalog/country?lang='.($locale === 'ar' ? 'en' : 'ar'), $html);
        $this->assertStringContainsString('name="_token"', $html);
        preg_match_all('/type="hidden" name="([^"]+)"/', $html, $hidden);
        $this->assertEqualsCanonicalizing(['lang', '_token'], array_values(array_unique($hidden[1])));
        $this->assertStringNotContainsString('normalized_name', $html);
        $this->assertStringContainsString('data-busy-form', $html);
        $this->assertStringContainsString('formnovalidate', $html);
    }

    #[DataProvider('locales')]
    public function test_child_tab_without_country_is_a_paginated_country_picker_without_create_form(string $locale): void
    {
        $html = $this->index($locale, ['kind' => 'type', 'listKind' => 'country', 'items' => $this->page([$this->row(7)], 30, 1, '/staff/visa/catalog/type')]);

        $this->assertStringContainsString(trans('visa_catalog.choose_country', [], $locale), $html);
        $this->assertStringContainsString('/staff/visa/catalog/type?country_id=7&amp;lang='.$locale, $html);
        $this->assertStringNotContainsString('name="name_ar"', $html);
        $this->assertStringNotContainsString('name="country_id"', $html);
        $this->assertStringContainsString('rel="next"', $html);
    }

    #[DataProvider('locales')]
    public function test_service_create_under_inactive_country_needs_explicit_route_choice(string $locale): void
    {
        $country = $this->row(4, ['status' => 'inactive']);
        $html = $this->index($locale, ['kind' => 'service', 'listKind' => 'service', 'country' => $country, 'filters' => ['country_id' => '4'],
            'items' => $this->page([$this->row(9, ['country_id' => 4, 'requires_transport_route' => 1])], 1, 1, '/staff/visa/catalog/service')]);

        $this->assertSame(1, substr_count($html, '<option value="4" selected>'));
        $this->assertStringContainsString(trans('visa_catalog.country_inactive_help', [], $locale), $html);
        $this->assertStringContainsString(trans('visa_catalog.route_values.1', [], $locale), $html);
        $this->assertSame(2, substr_count($html, 'name="requires_transport_route"'));
        $this->assertDoesNotMatchRegularExpression('#<input[^>]*\schecked#', $html);
        $this->assertMatchesRegularExpression('#<option value="inactive" selected#', $html);
        $this->assertStringContainsString('type="hidden" name="country_id" value="4"', $html);
        $this->assertStringContainsString('/staff/visa/catalog/service/check?lang='.$locale.'&amp;country_id=4', $html);
    }

    #[DataProvider('locales')]
    public function test_similarity_check_shows_advisory_candidates_and_preserves_the_draft(string $locale): void
    {
        $html = $this->index($locale, ['draft' => ['name_ar' => self::XSS, 'name_en' => 'Egypt', 'status' => 'inactive', 'display_order' => '5'],
            'similar' => [$this->row(3, ['name_ar' => 'مصر <b>قديمة</b>'])]]);

        $this->assertStringContainsString(trans('visa_catalog.similar_help', [], $locale), $html);
        $this->assertStringContainsString(e('مصر <b>قديمة</b>'), $html);
        $this->assertStringNotContainsString('<b>قديمة</b>', $html);
        $this->assertStringContainsString('value="'.e(self::XSS).'"', $html);
        $this->assertStringContainsString('value="5"', $html);
        $this->assertMatchesRegularExpression('#<option value="inactive" selected#', $html);
        $this->assertStringContainsString(trans('visa_catalog.similar_none', [], $locale), $this->index($locale, ['similar' => []]));
    }

    #[DataProvider('locales')]
    public function test_empty_and_filtered_empty_states_are_honest(string $locale): void
    {
        $this->assertStringContainsString(trans('visa_catalog.empty', [], $locale), $this->index($locale, []));
        $html = $this->index($locale, ['filters' => ['search' => 'zz', 'status' => 'inactive']]);
        $this->assertStringContainsString(trans('visa_catalog.empty_filtered', [], $locale), $html);
        $this->assertStringContainsString(trans('visa_catalog.clear', [], $locale), $html);
        $this->assertStringContainsString('value="zz"', $html);
    }

    #[DataProvider('locales')]
    public function test_edit_shows_fixed_parent_inline_errors_and_retained_input(string $locale): void
    {
        app()->setLocale($locale);
        request()->setLaravelSession($session = app('session.store'));
        $session->put('_old_input', ['name_ar' => 'اسم <i>محفوظ</i>', 'requires_transport_route' => '0']);
        $errors = (new ViewErrorBag)->put('default', new MessageBag(['name_ar' => ['خطأ الاسم'], 'status' => ['Status error']]));
        $html = view('visa.catalog.edit', ['errors' => $errors] + $this->shell($locale) + [
            'kind' => 'service', 'item' => $this->row(9, ['country_id' => 4, 'requires_transport_route' => 1]), 'country' => $this->row(4),
            'catalogLanguageUrl' => '/x',
        ])->render();

        $this->assertStringNotContainsString('name="country_id"', $html);
        $this->assertStringContainsString(trans('visa_catalog.country_fixed_help', [], $locale), $html);
        $this->assertStringContainsString('value="'.e('اسم <i>محفوظ</i>').'"', $html);
        $this->assertMatchesRegularExpression('#id="edit-name_ar"[^>]*aria-invalid="true"[^>]*aria-describedby="edit-name_ar-error"#s', $html);
        $this->assertStringContainsString('id="edit-name_ar-error"', $html);
        $this->assertStringContainsString('id="edit-status-error"', $html);
        $this->assertMatchesRegularExpression('#value="0" required checked#', $html);
        $this->assertStringContainsString('data-error-summary', $html);
        $this->assertStringContainsString('/staff/visa/catalog/service/9?lang='.$locale, $html);
        $this->assertStringContainsString('/staff/visa/catalog/service/9/activity?lang='.$locale, $html);
        $this->assertStringNotContainsString('name="_method"', $html);
    }

    #[DataProvider('locales')]
    public function test_activity_uses_vuexy_timeline_with_translated_allowlisted_changes(string $locale): void
    {
        app()->setLocale($locale);
        $events = $this->page([
            (object) ['id' => 1, 'action' => 'created', 'occurred_at' => '2026-10-17 08:00:00.000000', 'actor_name_ar' => self::XSS, 'actor_name_en' => self::XSS,
                'changes' => ['name_ar' => ['before' => null, 'after' => '<img src=x>'], 'country_id' => ['before' => null, 'after' => 4], 'requires_transport_route' => ['before' => null, 'after' => 1]]],
            (object) ['id' => 2, 'action' => 'updated', 'occurred_at' => '2026-10-17 09:30:00.000000', 'actor_name_ar' => null, 'actor_name_en' => null,
                'changes' => ['status' => ['before' => 'active', 'after' => 'inactive']]],
        ], 2, 1, '/staff/visa/catalog/service/9/activity');
        $html = view('visa.catalog.activity', $this->shell($locale) + ['kind' => 'service', 'item' => $this->row(9, ['country_id' => 4]),
            'country' => $this->row(4), 'events' => $events, 'catalogLanguageUrl' => '/x'])->render();

        foreach (['class="timeline mb-0', 'timeline-item timeline-item-transparent', 'timeline-point timeline-point-success', 'timeline-point timeline-point-primary', 'class="timeline-event"', 'timeline-header'] as $class) {
            $this->assertStringContainsString($class, $html);
        }
        $this->assertStringContainsString('datetime="2026-10-17T09:30:00Z"', $html);
        $this->assertStringContainsString(trans('visa_catalog.utc', [], $locale), $html);
        $this->assertStringContainsString(trans('visa_catalog.activity_help', [], $locale), $html);
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertStringNotContainsString('<img src=x>', $html);
        $this->assertStringContainsString(e('<img src=x>'), $html);
        $this->assertStringContainsString(trans('visa_catalog.unknown_actor', [], $locale), $html);
        $this->assertStringContainsString(trans('visa_catalog.statuses.inactive', [], $locale), $html);
        $this->assertStringContainsString(trans('visa_catalog.route_values.1', [], $locale), $html);
        $this->assertStringContainsString('مصر 4', $html);
        $this->assertStringNotContainsString('stepper', $html);
        $this->assertStringNotContainsString('{&quot;', $html);

        $empty = view('visa.catalog.activity', $this->shell($locale) + ['kind' => 'country', 'item' => $this->row(4), 'country' => null,
            'events' => $this->page([]), 'catalogLanguageUrl' => '/x'])->render();
        $this->assertStringContainsString(trans('visa_catalog.activity_empty', [], $locale), $empty);
    }

    #[DataProvider('locales')]
    public function test_denied_view_and_navigation_only_for_active_visa_head(string $locale): void
    {
        app()->setLocale($locale);
        $html = view('visa.catalog.forbidden', array_replace($this->shell($locale, ['code' => 'HR']), ['role' => 'hr', 'catalogLanguageUrl' => '/x']))->render();
        $this->assertStringContainsString(trans('visa_catalog.forbidden_title', [], $locale), $html);
        $this->assertStringContainsString(trans('visa_catalog.forbidden', [], $locale), $html);
        $this->assertStringNotContainsString('/staff/visa/catalog', $html);
        $this->assertDoesNotMatchRegularExpression('#/owner[/?\x22]#', $html);

        $home = fn (array $department, string $role = 'department_head'): string => view('staff.home', array_replace($this->shell($locale, $department), ['role' => $role, 'catalogLanguageUrl' => '/x']))->render();
        // Catalogue access remains in desktop/mobile navigation, not duplicated as a home shortcut.
        $this->assertSame(2, substr_count($home([]), '/staff/visa/catalog/country?lang='.$locale));
        $this->assertStringNotContainsString('/staff/visa/catalog', $home(['status' => 'inactive']));
        $this->assertStringNotContainsString('/staff/visa/catalog', $home(['code' => 'HR']));
        $this->assertStringNotContainsString('/staff/visa/catalog', $home([], 'employee'));
        $missingCode = $this->shell($locale);
        unset($missingCode['department']->code);
        $this->assertStringNotContainsString('/staff/visa/catalog', view('staff.home', $missingCode + ['catalogLanguageUrl' => '/x'])->render());
    }

    public function test_routes_constrain_kind_and_id_and_require_session_and_csrf(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'array');
        $this->app->instance('env', 'local');
        foreach (['/staff/visa/catalog/users', '/staff/visa/catalog/audit_events', '/staff/visa/catalog/country/0/edit', '/staff/visa/catalog/country/abc/activity', '/staff/visa/catalog/country/12345678901/edit'] as $path) {
            $this->get($path)->assertNotFound();
        }
        foreach (['/staff/visa/catalog/country', '/staff/visa/catalog/service?lang=en', '/staff/visa/catalog/type/1/edit', '/staff/visa/catalog/supplier/1/activity'] as $path) {
            $this->get($path)->assertRedirect(route('login', ['lang' => str_contains($path, 'lang=en') ? 'en' : 'ar']));
        }
        foreach (['/staff/visa/catalog/country', '/staff/visa/catalog/country/check', '/staff/visa/catalog/country/1'] as $path) {
            $this->post($path, ['name_ar' => 'مصر'])->assertStatus(419);
        }
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}

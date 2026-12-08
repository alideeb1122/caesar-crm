<?php

namespace Tests\Feature;

use App\Organization\Departments;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\StaffSetupTestCase;

/** Real HTTP catalog screens over MariaDB: real staff login, real session/CSRF and the real CatalogManagement service. */
#[RequiresPhpExtension('intl')]
class VisaCatalogHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
    }

    protected function tearDown(): void
    {
        // Catalog rows go first; the shared fixture then removes audit, sessions, users and departments.
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    /** Activation alone never authenticates: sign in through the real unified login form. */
    private function signIn(string $role = 'department_head', string $locale = 'ar'): void
    {
        $this->activeStaff($role);
        $this->enableHttp();
        $this->httpRequest('/login?lang='.$locale)->assertOk();
        $this->httpRequest('/login?lang='.$locale, ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => $locale]));
    }

    private function visaHead(string $locale = 'ar'): void
    {
        $this->signIn('department_head', $locale);
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
    }

    private function counts(): array
    {
        return [...array_map(fn (string $table): int => $this->database->table($table)->count(), self::TABLES), $this->database->table('audit_events')->where('subject_type', 'like', 'visa\_%')->count()];
    }

    private function country(array $overrides = []): array
    {
        return array_replace(['name_ar' => 'مِصْر', 'name_en' => '<b>Egypt</b>', 'status' => 'active', 'display_order' => '1'], $overrides);
    }

    private function countryId(string $name): int
    {
        return (int) $this->database->table('visa_countries')->where('name_ar', $name)->value('id');
    }

    #[DataProvider('locales')]
    public function test_visa_head_lists_checks_creates_edits_and_reads_history_with_fixed_redirects(string $locale): void
    {
        $this->visaHead($locale);
        $q = '?lang='.$locale;
        $index = route('staff.visa-catalog.index', ['kind' => 'country', 'lang' => $locale]);
        $this->httpRequest('/staff'.$q)->assertOk()->assertSee('/staff/visa/catalog/country?lang='.$locale, false);
        $this->httpRequest('/staff/visa/catalog/country'.$q)->assertOk()->assertSee(trans('visa_catalog.catalog_title', [], $locale))
            ->assertSee(trans('visa_catalog.empty', [], $locale))->assertSee('aria-current="page"', false)->assertDontSee('role="tab"', false)
            ->assertSee('css/visa-catalog.css?v=', false)->assertSee('class="vuexy-workspace"', false)->assertHeader('Referrer-Policy', 'no-referrer');

        // Check is advisory and performs no write; the draft comes back without a redirect.
        $before = $this->counts();
        $this->httpRequest('/staff/visa/catalog/country/check'.$q, $this->country())->assertOk()
            ->assertSee(trans('visa_catalog.similar_none', [], $locale))->assertSee('value="مِصْر"', false)->assertSee(e('<b>Egypt</b>'), false);
        $this->assertSame($before, $this->counts());

        // CSRF is enforced and not a catalog attribute; unknown keys are never forwarded to the service.
        $this->httpRequest('/staff/visa/catalog/country'.$q, $this->country(['_token' => 'invalid']))->assertStatus(419);
        $this->assertSame($before, $this->counts());
        $this->httpRequest('/staff/visa/catalog/country'.$q, $this->country(['normalized_name' => 'LEAK', 'id' => '77', 'return' => 'https://evil.test']))
            ->assertRedirect($index);
        $id = $this->countryId('مِصْر');
        $this->assertNotSame(77, $id);
        $this->assertSame('مصر', $this->database->table('visa_countries')->where('id', $id)->value('normalized_name'));
        $list = $this->httpRequest('/staff/visa/catalog/country'.$q)->assertOk()->assertSee(trans('visa_catalog.created', [], $locale))
            ->assertSee(e('<b>Egypt</b>'), false)->assertDontSee('<b>Egypt</b>', false)->assertDontSee('LEAK');
        $list->assertSee('/staff/visa/catalog/country/'.$id.'/edit?lang='.$locale, false);

        $before = $this->counts();
        $this->httpRequest('/staff/visa/catalog/country/check'.$q, $this->country(['name_en' => '']))->assertOk()
            ->assertSee(trans('visa_catalog.similar_help', [], $locale))->assertSee('/staff/visa/catalog/country/'.$id.'/edit', false);
        $this->assertSame($before, $this->counts());

        // Exact duplicate is the backend's existing uniqueness rule; the draft is retained on the list.
        $this->httpRequest('/staff/visa/catalog/country'.$q, $this->country(['name_en' => 'Duplicate draft']))->assertRedirect($index);
        $this->httpRequest('/staff/visa/catalog/country'.$q)->assertOk()->assertSee(trans('visa_catalog.duplicate', [], $locale))
            ->assertSee('value="Duplicate draft"', false)->assertSee('data-error-summary', false);
        $this->assertSame($before, $this->counts());

        $edit = route('staff.visa-catalog.edit', ['kind' => 'country', 'id' => $id, 'lang' => $locale]);
        $this->httpRequest('/staff/visa/catalog/country/'.$id.'/edit'.$q)->assertOk()->assertDontSee('name="country_id"', false)->assertSee('value="مِصْر"', false);
        $this->httpRequest('/staff/visa/catalog/country/'.$id.$q, $this->country(['status' => 'inactive', 'display_order' => '5', 'country_id' => '9']))->assertRedirect($edit);
        $this->assertSame(['inactive', 5], [(string) $this->database->table('visa_countries')->where('id', $id)->value('status'), (int) $this->database->table('visa_countries')->where('id', $id)->value('display_order')]);
        $this->httpRequest('/staff/visa/catalog/country/'.$id.'/edit'.$q)->assertOk()->assertSee(trans('visa_catalog.updated', [], $locale));
        $this->httpRequest('/staff/visa/catalog/country/'.$id.$q, $this->country(['status' => 'inactive', 'display_order' => '5']))->assertRedirect($edit);
        $this->httpRequest('/staff/visa/catalog/country/'.$id.'/edit'.$q)->assertOk()->assertSee(trans('visa_catalog.unchanged', [], $locale));

        $before = $this->counts();
        $this->httpRequest('/staff/visa/catalog/country/'.$id.$q, $this->country(['name_ar' => 'اسم محفوظ', 'display_order' => 'abc']))->assertRedirect($edit);
        $this->httpRequest('/staff/visa/catalog/country/'.$id.'/edit'.$q)->assertOk()->assertSee('value="اسم محفوظ"', false)
            ->assertSee('aria-invalid="true"', false)->assertSee('id="edit-display_order-error"', false)->assertDontSee('SQLSTATE');
        $this->assertSame($before, $this->counts());

        // History: actual creation then update, translated and allowlisted, labelled UTC; never the normalized key.
        $this->httpRequest('/staff/visa/catalog/country/'.$id.'/activity'.$q)->assertOk()
            ->assertSee('timeline-point-success', false)->assertSee('timeline-point-primary', false)
            ->assertSee(trans('visa_catalog.events.created', [], $locale))->assertSee(trans('visa_catalog.events.updated', [], $locale))
            ->assertSee(trans('visa_catalog.statuses.inactive', [], $locale))->assertSee(trans('visa_catalog.utc', [], $locale))
            ->assertSee(trans('visa_catalog.by', ['name' => $locale === 'ar' ? 'أ. موظف' : 'Staff'], $locale))->assertDontSee('مصر')->assertDontSee('normalized_name')->assertDontSee('{&quot;', false);

        // The language switch keeps validated filter context.
        $this->httpRequest('/staff/visa/catalog/country'.$q.'&search=Egy&status=inactive')->assertOk()
            ->assertSee('search=Egy&amp;status=inactive&amp;lang='.($locale === 'ar' ? 'en' : 'ar'), false)->assertSee(e('<b>Egypt</b>'), false);
        $this->httpRequest('/staff/visa/catalog/country'.$q.'&status=deleted')->assertRedirect($index);
        $this->httpRequest('/staff/visa/catalog/country/999999/edit'.$q)->assertRedirect($index);
    }

    public function test_service_needs_selected_country_explicit_route_choice_and_inactive_parent_rules(): void
    {
        $this->visaHead();
        $this->httpRequest('/staff/visa/catalog/country', $this->country(['status' => 'inactive']))->assertRedirect();
        $this->httpRequest('/staff/visa/catalog/country', $this->country(['name_ar' => 'الأردن', 'name_en' => 'Jordan']))->assertRedirect();
        $parent = $this->countryId('مِصْر');
        $other = $this->countryId('الأردن');

        $this->httpRequest('/staff/visa/catalog/service')->assertOk()->assertSee(trans('visa_catalog.choose_country', [], 'ar'))
            ->assertSee('/staff/visa/catalog/service?country_id='.$parent.'&amp;lang=ar', false)->assertDontSee('name="name_ar"', false);
        $this->httpRequest('/staff/visa/catalog/service?country_id='.$parent)->assertOk()->assertSee('<option value="'.$parent.'" selected>', false)
            ->assertSee(trans('visa_catalog.country_inactive_help', [], 'ar'))->assertSee(trans('visa_catalog.route_help', [], 'ar'));
        $context = route('staff.visa-catalog.index', ['kind' => 'service', 'lang' => 'ar', 'country_id' => (string) $parent]);
        $service = ['name_ar' => 'سياحية', 'name_en' => '', 'status' => 'inactive', 'display_order' => '1', 'country_id' => (string) $parent];

        $before = $this->counts();
        $this->httpRequest('/staff/visa/catalog/service', $service)->assertRedirect($context);
        $this->httpRequest('/staff/visa/catalog/service?country_id='.$parent)->assertOk()->assertSee('id="create-requires_transport_route-error"', false)->assertSee('value="سياحية"', false);
        $this->httpRequest('/staff/visa/catalog/service', [...$service, 'status' => 'active', 'requires_transport_route' => '0'])->assertRedirect($context);
        $this->httpRequest('/staff/visa/catalog/service?country_id='.$parent)->assertOk()->assertSee(trans('visa_catalog.country_inactive', [], 'ar'));
        $this->assertSame($before, $this->counts());

        $this->httpRequest('/staff/visa/catalog/service', [...$service, 'requires_transport_route' => '1'])->assertRedirect($context);
        $row = $this->database->table('visa_services')->first();
        $this->assertSame([$parent, 1, 'inactive'], [(int) $row->country_id, (int) $row->requires_transport_route, $row->status]);
        $this->httpRequest('/staff/visa/catalog/service/'.$row->id.'/edit')->assertOk()->assertDontSee('name="country_id"', false)->assertSee('value="1" required checked', false);
        // A posted country is not an allowlisted update field, so no move happens.
        $this->httpRequest('/staff/visa/catalog/service/'.$row->id, [...$service, 'country_id' => (string) $other, 'requires_transport_route' => '0'])
            ->assertRedirect(route('staff.visa-catalog.edit', ['kind' => 'service', 'id' => $row->id, 'lang' => 'ar']));
        $this->assertSame([$parent, 0], [(int) $this->database->table('visa_services')->value('country_id'), (int) $this->database->table('visa_services')->value('requires_transport_route')]);
        $this->httpRequest('/staff/visa/catalog/service?country_id=abc')->assertRedirect(route('staff.visa-catalog.index', ['kind' => 'service', 'lang' => 'ar']));
        $this->httpRequest('/staff/visa/catalog/service?country_id=999999')->assertRedirect(route('staff.visa-catalog.index', ['kind' => 'service', 'lang' => 'ar']));
    }

    public function test_history_is_scoped_to_exact_subject_and_catalog_events_with_allowlisted_fields(): void
    {
        $this->visaHead();
        $this->httpRequest('/staff/visa/catalog/country', $this->country())->assertRedirect();
        $id = $this->countryId('مِصْر');
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $event = fn (string $type, string $subject, array $after, string $result = 'success') => $this->database->table('audit_events')->insert([
            'event_type' => $type, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id, 'actor_department_id' => $user->current_department_id,
            'subject_type' => $subject, 'subject_id' => $id, 'department_id' => null, 'before_json' => null,
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR), 'result' => $result, 'ip_address' => '10.9.8.7', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $event('visa_supplier.updated', 'visa_supplier', ['name_ar' => 'OTHER-SUBJECT']);
        $event('visa_supplier.updated', 'visa_country', ['name_ar' => 'MISMATCHED-PAIR']);
        $event('identity.login_failed', 'visa_country', ['name_ar' => 'SECURITY-EVENT']);
        $event('visa_country.updated', 'visa_country', ['name_ar' => 'FAILED-RESULT'], 'failure');
        $event('visa_country.updated', 'visa_country', ['name_ar' => 'ALLOWED-NAME', 'normalized_name' => 'LEAK-KEY', 'error' => 'LEAK-ERROR', 'session' => ['nested' => ['deep' => ['value' => 'LEAK-SESSION']]]]);

        $page = $this->httpRequest('/staff/visa/catalog/country/'.$id.'/activity')->assertOk()->assertSee('ALLOWED-NAME');
        foreach (['OTHER-SUBJECT', 'MISMATCHED-PAIR', 'SECURITY-EVENT', 'FAILED-RESULT', 'LEAK-KEY', 'LEAK-ERROR', 'LEAK-SESSION', '10.9.8.7'] as $hidden) {
            $page->assertDontSee($hidden);
        }
        // The same numeric id under another kind is not this subject; missing entries never reach the audit table.
        $index = route('staff.visa-catalog.index', ['kind' => 'supplier', 'lang' => 'ar']);
        $this->httpRequest('/staff/visa/catalog/supplier/'.$id.'/activity')->assertRedirect($index);
        $this->httpRequest('/staff/visa/catalog/supplier')->assertOk()->assertSee(trans('visa_catalog.not_found', [], 'ar'))->assertDontSee('OTHER-SUBJECT');
    }

    #[DataProvider('locales')]
    public function test_non_visa_inactive_and_stale_department_get_branded_denial_without_writes(string $locale): void
    {
        $this->signIn('department_head', $locale);
        $q = '?lang='.$locale;
        // Head of a not-yet-active VISA department: no link, server denial for reads and writes.
        $this->httpRequest('/staff'.$q)->assertOk()->assertDontSee('/staff/visa/catalog', false);
        $before = $this->counts();
        $this->httpRequest('/staff/visa/catalog/country'.$q)->assertForbidden()->assertSee(trans('visa_catalog.forbidden_title', [], $locale))
            ->assertSee(trans('visa_catalog.forbidden', [], $locale))->assertDontSee('name="name_ar"', false);
        $this->httpRequest('/staff/visa/catalog/country'.$q, $this->country())->assertForbidden();
        $this->httpRequest('/staff/visa/catalog/country/check'.$q, $this->country())->assertForbidden();
        $this->httpRequest('/staff/visa/catalog/country/check'.$q, $this->country(['name_ar' => '']))->assertForbidden();
        $this->assertSame($before, $this->counts());

        // Activation then a later current-read department change: authority is re-read, never trusted from the session.
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->httpRequest('/staff/visa/catalog/supplier'.$q)->assertOk();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $this->httpRequest('/staff/visa/catalog/supplier'.$q, $this->country())->assertForbidden();
        $this->assertSame($before, $this->counts());

        // Logged-out or stale sessions return to sign-in before any catalog read or write.
        $this->httpRequest('/staff/logout'.$q, [])->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/staff/visa/catalog/country'.$q)->assertRedirect(route('login', ['lang' => $locale]));
        $this->httpRequest('/staff/visa/catalog/country'.$q, $this->country())->assertRedirect(route('login', ['lang' => $locale]));
        $this->assertSame($before, $this->counts());
    }

    public function test_hr_and_owner_sessions_cannot_use_the_catalog(): void
    {
        $this->signIn('hr');
        $this->httpRequest('/staff')->assertOk()->assertDontSee('/staff/visa/catalog', false);
        $before = $this->counts();
        $this->httpRequest('/staff/visa/catalog/type')->assertForbidden()->assertSee(trans('visa_catalog.forbidden', [], 'ar'));
        $this->httpRequest('/staff/visa/catalog/country/1/activity')->assertForbidden();
        $this->httpRequest('/staff/visa/catalog/country', $this->country())->assertForbidden();
        $this->assertSame($before, $this->counts());
        $this->httpRequest('/staff/logout', [])->assertRedirect(route('login', ['lang' => 'ar']));

        $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password])->assertRedirect(route('owner.home', ['lang' => 'ar']));
        $this->httpRequest('/staff/visa/catalog/country')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/staff/visa/catalog/country', $this->country())->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame($before, $this->counts());
    }

    public function test_empty_similarity_and_array_fields_return_actionable_validation_without_writes(): void
    {
        $this->visaHead();
        $index = route('staff.visa-catalog.index', ['kind' => 'country', 'lang' => 'ar']);
        $before = $this->counts();
        $this->httpRequest('/staff/visa/catalog/country/check', $this->country(['name_ar' => '']))->assertRedirect($index);
        $this->httpRequest('/staff/visa/catalog/country')->assertOk()->assertSee('id="create-name_ar-error"', false)
            ->assertDontSee(trans('visa_catalog.similar_none', [], 'ar'));
        $this->httpRequest('/staff/visa/catalog/country', $this->country(['name_ar' => ['nested' => 'مصر']]))->assertRedirect($index);
        $this->httpRequest('/staff/visa/catalog/country')->assertOk()->assertSee('id="create-name_ar-error"', false)->assertDontSee('SQLSTATE');
        $this->assertSame($before, $this->counts());
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}

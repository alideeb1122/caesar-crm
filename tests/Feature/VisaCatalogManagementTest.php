<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use App\Organization\Departments;
use App\Visa\CatalogManagement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

#[RequiresPhpExtension('intl')]
class VisaCatalogManagementTest extends StaffSetupTestCase
{
    private const TABLES = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private CatalogManagement $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
        $this->catalog = app(CatalogManagement::class);
    }

    protected function tearDown(): void
    {
        // Catalog rows go first; the shared fixture then removes audit, users and departments.
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            DB::purge('mariadb_peer');
        }
        parent::tearDown();
    }

    /** Activation alone grants no operational session; sign in through the real staff login. */
    private function signedInStaff(string $role = 'department_head'): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    private function visaHead(): void
    {
        $this->signedInStaff();
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
    }

    /** One-shot fault at the connection boundary; it disarms itself so fixture cleanup never fails. */
    private function failNextAuditInsert(): void
    {
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('Injected audit failure.'));
            }
        });
    }

    private function assertInjectedFailure(callable $action): void
    {
        try {
            $action();
            $this->fail('An audit failure must propagate.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Injected audit failure.', $error->getMessage());
        }
        $this->assertSame(0, $this->database->transactionLevel());
    }

    private function item(array $overrides = []): array
    {
        return array_replace(['name_ar' => 'مصر', 'name_en' => 'Egypt', 'status' => 'active', 'display_order' => 1], $overrides);
    }

    private function country(array $overrides = []): int
    {
        return $this->catalog->create($this->staffSession, 'country', $this->item($overrides));
    }

    private function service(int $country, array $overrides = []): int
    {
        return $this->catalog->create($this->staffSession, 'service', $this->item(['name_ar' => 'تأشيرة سياحية', 'name_en' => 'Tourist visa',
            'country_id' => $country, 'requires_transport_route' => 0, ...$overrides]));
    }

    private function invalid(callable $action, string $field): void
    {
        $audits = $this->database->table('audit_events')->count();
        $rows = array_map(fn (string $table): int => $this->database->table($table)->count(), self::TABLES);
        try {
            $action();
            $this->fail('Catalog input must be rejected.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            $this->assertStringNotContainsStringIgnoringCase('sql', implode(' ', $error->errors()[$field]));
        }
        $this->assertSame($audits, $this->database->table('audit_events')->count());
        $this->assertSame($rows, array_map(fn (string $table): int => $this->database->table($table)->count(), self::TABLES));
        $this->assertSame(0, $this->database->transactionLevel());
    }

    private function audits(string $type): array
    {
        return $this->database->table('audit_events')->where('event_type', $type)->orderBy('id')->get()->all();
    }

    public function test_country_create_stores_cleaned_names_and_key_with_global_audit_snapshot(): void
    {
        $this->visaHead();
        $id = $this->country(['name_ar' => "  جُمهورية\u{00A0}\u{00A0}مـصر ", 'name_en' => ' Egypt ', 'display_order' => '7']);

        $row = $this->database->table('visa_countries')->where('id', $id)->first();
        $this->assertSame('جُمهورية مـصر', $row->name_ar);
        $this->assertSame('Egypt', $row->name_en);
        $this->assertSame('جمهورية مصر', $row->normalized_name);
        $this->assertSame(['active', 7], [$row->status, (int) $row->display_order]);
        [$audit] = $this->audits('visa_country.created');
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $this->assertSame(['visa_country', $id, null], [$audit->subject_type, (int) $audit->subject_id, $audit->department_id]);
        $this->assertSame([(int) $user->id, (int) $user->current_role_id, $this->staff['department']],
            [(int) $audit->actor_user_id, (int) $audit->actor_role_id, (int) $audit->actor_department_id]);
        $this->assertNull($audit->before_json);
        $this->assertSame(['name_ar' => 'جُمهورية مـصر', 'name_en' => 'Egypt', 'status' => 'active', 'display_order' => 7,
            'normalized_name' => 'جمهورية مصر'], json_decode($audit->after_json, true));
        $this->assertStringNotContainsString('password', $audit->after_json);
        $this->assertStringNotContainsString('token', $audit->after_json);
    }

    public function test_english_name_is_optional_and_never_a_uniqueness_rule(): void
    {
        $this->visaHead();
        $this->country(['name_en' => null]);
        $this->country(['name_ar' => 'الأردن', 'name_en' => '   ']);
        $this->catalog->create($this->staffSession, 'supplier', $this->item(['name_ar' => 'مورد أول', 'name_en' => 'Same']));
        $this->catalog->create($this->staffSession, 'supplier', $this->item(['name_ar' => 'مورد ثان', 'name_en' => 'Same']));

        $this->assertSame([null, null], $this->database->table('visa_countries')->orderBy('id')->pluck('name_en')->all());
        $this->assertSame(2, $this->database->table('visa_suppliers')->where('name_en', 'Same')->count());
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'supplier', ['name_ar' => 'مورد', 'status' => 'active', 'display_order' => 1]), 'name_en');
    }

    public function test_normalized_duplicates_are_refused_in_the_correct_scope(): void
    {
        $this->visaHead();
        $egypt = $this->country();
        $jordan = $this->country(['name_ar' => 'الأردن', 'name_en' => 'Jordan']);
        $this->invalid(fn () => $this->country(['name_ar' => "مِـصْر\u{00A0}", 'name_en' => 'Other']), 'name_ar');
        $this->service($egypt);
        $this->service($jordan);
        $this->catalog->create($this->staffSession, 'type', $this->item(['name_ar' => 'تأشيرة سياحية', 'country_id' => $egypt]));
        $this->invalid(fn () => $this->service($egypt, ['name_ar' => 'تأشيرةٌ سياحيّة']), 'name_ar');
        $this->catalog->create($this->staffSession, 'supplier', $this->item(['name_ar' => 'مصر']));
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'supplier', $this->item(['name_ar' => 'مـصر'])), 'name_ar');
        $other = $this->country(['name_ar' => 'قطر', 'name_en' => 'Qatar']);
        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'country', $other, $this->item(['name_ar' => 'مصر', 'name_en' => 'Qatar'])), 'name_ar');
    }

    public function test_input_contract_rejects_unsafe_unexpected_and_out_of_range_values(): void
    {
        $this->visaHead();
        $country = $this->country();
        foreach ([
            'name_ar' => ['name_ar' => "مصر\u{202E}"], 'name_en' => ['name_en' => "Egypt\u{200B}"],
            'status' => ['status' => 'Active'], 'display_order' => ['display_order' => 65536],
        ] as $field => $override) {
            $this->invalid(fn () => $this->country(['name_ar' => 'ليبيا', ...$override]), $field);
        }
        $this->invalid(fn () => $this->country(['name_ar' => str_repeat('م', 121)]), 'name_ar');
        $this->invalid(fn () => $this->country(['name_ar' => "\u{0640}\u{064E}"]), 'name_ar');
        $this->invalid(fn () => $this->country(['name_ar' => " \u{00A0}"]), 'name_ar');
        $this->invalid(fn () => $this->country(['name_ar' => str_repeat("\u{FDFA}", 10)]), 'name_ar');
        $this->invalid(fn () => $this->country(['display_order' => -1]), 'display_order');
        foreach (['normalized_name' => 'x', 'id' => 99, 'created_at' => '2026-01-01', 'country_id' => $country, 'requires_transport_route' => 1] as $field => $value) {
            $this->invalid(fn () => $this->country(['name_ar' => 'ليبيا', $field => $value]), 'input');
        }
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'type', $this->item(['name_ar' => 'عمل'])), 'country_id');
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'type', $this->item(['name_ar' => 'عمل', 'country_id' => $country + 1000])), 'country_id');
        $this->expectException(InvalidArgumentException::class);
        $this->catalog->create($this->staffSession, 'departments', $this->item());
    }

    public function test_service_requires_an_explicit_route_flag(): void
    {
        $this->visaHead();
        $country = $this->country();
        $input = $this->item(['name_ar' => 'نقل', 'country_id' => $country]);
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'service', $input), 'requires_transport_route');
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'service', [...$input, 'requires_transport_route' => null]), 'requires_transport_route');
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'service', [...$input, 'requires_transport_route' => 2]), 'requires_transport_route');
        $this->invalid(fn () => $this->catalog->create($this->staffSession, 'type', [...$input, 'requires_transport_route' => 1]), 'input');
        $with = $this->catalog->create($this->staffSession, 'service', [...$input, 'requires_transport_route' => '1']);
        $without = $this->service($country, ['name_ar' => 'بدون نقل', 'requires_transport_route' => 0]);

        $this->assertSame([1, 0], [
            (int) $this->database->table('visa_services')->where('id', $with)->value('requires_transport_route'),
            (int) $this->database->table('visa_services')->where('id', $without)->value('requires_transport_route'),
        ]);
    }

    public function test_updates_audit_only_changes_and_no_op_writes_nothing(): void
    {
        $this->visaHead();
        $country = $this->country();
        $service = $this->service($country);
        $updated = $this->database->table('visa_services')->where('id', $service)->value('updated_at');
        $this->clock(1790800900);
        $current = ['name_ar' => 'تأشيرة سياحية', 'name_en' => 'Tourist visa', 'status' => 'active', 'display_order' => 1, 'requires_transport_route' => 0];

        $this->assertFalse($this->catalog->update($this->staffSession, 'service', $service, [...$current, 'name_ar' => ' تأشيرة  سياحية ', 'display_order' => '1']));
        $this->assertSame([], $this->audits('visa_service.updated'));
        $this->assertSame($updated, $this->database->table('visa_services')->where('id', $service)->value('updated_at'));

        $this->assertTrue($this->catalog->update($this->staffSession, 'service', $service, [...$current, 'display_order' => 4, 'requires_transport_route' => 1]));
        [$audit] = $this->audits('visa_service.updated');
        $this->assertSame(['display_order' => 1, 'requires_transport_route' => 0], json_decode($audit->before_json, true));
        $this->assertSame(['display_order' => 4, 'requires_transport_route' => 1], json_decode($audit->after_json, true));
        $this->assertSame([null, 'visa_service', $service], [$audit->department_id, $audit->subject_type, (int) $audit->subject_id]);
        $this->assertNotSame($updated, $this->database->table('visa_services')->where('id', $service)->value('updated_at'));

        $this->assertTrue($this->catalog->update($this->staffSession, 'country', $country, $this->item(['name_ar' => 'مِصر'])));
        $this->assertSame('مصر', $this->database->table('visa_countries')->where('id', $country)->value('normalized_name'));
        $this->assertSame(['name_ar' => 'مِصر'], json_decode($this->audits('visa_country.updated')[0]->after_json, true));
    }

    public function test_country_cannot_be_reassigned_and_missing_items_are_not_found(): void
    {
        $this->visaHead();
        $egypt = $this->country();
        $jordan = $this->country(['name_ar' => 'الأردن']);
        $service = $this->service($egypt);
        $current = $this->item(['name_ar' => 'تأشيرة سياحية', 'name_en' => 'Tourist visa', 'requires_transport_route' => 0]);

        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'service', $service, [...$current, 'country_id' => $jordan]), 'country_id');
        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'service', $service, [...$current, 'country_id' => $egypt]), 'country_id');
        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'service', $service + 1000, $current), 'catalog');
        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'supplier', 1, $this->item()), 'catalog');
        $this->assertSame($egypt, (int) $this->database->table('visa_services')->where('id', $service)->value('country_id'));
    }

    public function test_country_with_active_children_cannot_be_deactivated_and_inactive_country_admits_no_active_child(): void
    {
        $this->visaHead();
        $country = $this->country();
        $service = $this->service($country);
        $type = $this->catalog->create($this->staffSession, 'type', $this->item(['name_ar' => 'عمل', 'country_id' => $country, 'status' => 'inactive']));
        $serviceInput = ['name_ar' => 'تأشيرة سياحية', 'name_en' => 'Tourist visa', 'display_order' => 1, 'requires_transport_route' => 0];

        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'country', $country, $this->item(['status' => 'inactive'])), 'status');
        $this->catalog->update($this->staffSession, 'service', $service, [...$serviceInput, 'status' => 'inactive']);
        $this->assertTrue($this->catalog->update($this->staffSession, 'country', $country, $this->item(['status' => 'inactive'])));

        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'service', $service, [...$serviceInput, 'status' => 'active']), 'status');
        $this->invalid(fn () => $this->catalog->update($this->staffSession, 'type', $type, $this->item(['name_ar' => 'عمل'])), 'status');
        $this->invalid(fn () => $this->service($country, ['name_ar' => 'جديدة']), 'status');
        $this->service($country, ['name_ar' => 'جديدة', 'status' => 'inactive']);
        $this->catalog->update($this->staffSession, 'type', $type, $this->item(['name_ar' => 'عمل وإقامة', 'status' => 'inactive']));

        $this->assertSame(0, $this->database->table('visa_services')->where('status', 'active')->count()
            + $this->database->table('visa_types')->where('status', 'active')->count());
    }

    public function test_child_mutation_waits_for_the_parent_country_lock(): void
    {
        $this->visaHead();
        $country = $this->country();
        $service = $this->service($country);
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        $peer->beginTransaction();
        $peer->table('visa_countries')->where('id', $country)->lockForUpdate()->first();
        $this->database->statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            foreach ([
                fn () => $this->service($country, ['name_ar' => 'جديدة']),
                fn () => $this->catalog->update($this->staffSession, 'service', $service, ['name_ar' => 'أخرى', 'name_en' => null,
                    'status' => 'active', 'display_order' => 1, 'requires_transport_route' => 0]),
            ] as $action) {
                try {
                    $action();
                    $this->fail('Child mutation must wait for the parent country lock.');
                } catch (QueryException $error) {
                    $this->assertSame(1205, (int) $error->errorInfo[1]);
                }
            }
        } finally {
            $peer->rollBack();
            $this->database->statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        $this->assertSame(1, $this->database->table('visa_services')->count());
        $this->assertSame('تأشيرة سياحية', $this->database->table('visa_services')->value('name_ar'));
        $this->assertSame([], $this->audits('visa_service.updated'));
    }

    public function test_audit_failure_rolls_back_create_and_update(): void
    {
        $this->visaHead();
        $country = $this->country();
        $before = (array) $this->database->table('visa_countries')->where('id', $country)->first();
        $audits = $this->database->table('audit_events')->count();
        $this->clock(1790800900);

        $this->failNextAuditInsert();
        $this->assertInjectedFailure(fn () => $this->country(['name_ar' => 'الأردن', 'name_en' => 'Jordan']));
        $this->assertNull($this->database->table('visa_countries')->where('normalized_name', 'الأردن')->first());

        $this->failNextAuditInsert();
        $this->assertInjectedFailure(fn () => $this->catalog->update($this->staffSession, 'country', $country,
            $this->item(['name_ar' => 'جمهورية مصر', 'name_en' => null, 'status' => 'inactive', 'display_order' => 5])));
        $this->assertSame($before, (array) $this->database->table('visa_countries')->where('id', $country)->first());
        $this->assertSame(1, $this->database->table('visa_countries')->count());
        $this->assertSame($audits, $this->database->table('audit_events')->count());

        // Disarmed: the next mutation succeeds normally.
        $this->assertTrue($this->catalog->update($this->staffSession, 'country', $country, $this->item(['display_order' => 2])));
    }

    public function test_revoked_or_stale_operational_sessions_are_rejected_before_catalog_access(): void
    {
        $this->visaHead();
        $second = $this->store();
        $this->assertSame('authenticated', app(StaffLogin::class)->start($second, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->catalog->list($second, 'country');
        app(StaffSessions::class)->revokeOwn($this->staffSession, $second->get('staff_session')['user_session_id']);
        $this->reject(fn () => $this->catalog->create($second, 'country', $this->item()));

        $this->database->table('users')->where('id', $this->staff['id'])->update(['password_hash' => password_hash('changed elsewhere', PASSWORD_BCRYPT)]);
        $this->reject(fn () => $this->catalog->list($this->staffSession, 'country'));
        $this->assertSame(0, $this->database->table('visa_countries')->count());
    }

    public function test_role_or_account_changes_invalidate_the_operational_session(): void
    {
        $this->visaHead();
        $this->country();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->reject(fn () => $this->country(['name_ar' => 'الأردن']));
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'active']);
        // The stamp binds the fingerprint, so the session stays invalid after the account is restored.
        $this->reject(fn () => $this->catalog->list($this->staffSession, 'country'));

        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->catalog->list($this->staffSession, 'country');
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $this->database->table('users')
            ->where('account_code', $this->credentials['account_code'])->value('current_role_id')]);
        $this->reject(fn () => $this->catalog->update($this->staffSession, 'country', 1, $this->item()));
        $this->assertSame(1, $this->database->table('visa_countries')->count());
    }

    public function test_only_the_active_visa_department_head_is_authorized(): void
    {
        $this->signedInStaff();
        $this->assertDenied();
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل']);
        $this->country();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RES']);
        $this->assertDenied();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA', 'status' => 'inactive']);
        $this->assertDenied();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active']);
        $this->country(['name_ar' => 'الأردن']);
        $this->assertSame(2, $this->database->table('visa_countries')->count());
    }

    public function test_employee_and_owner_sessions_are_denied(): void
    {
        $this->signedInStaff('employee');
        $this->assertDenied();
        // The Owner has no staff session; StaffSessions rejects it before any catalog read or write.
        $this->reject(fn () => $this->catalog->create($this->session, 'country', $this->item()));
        $this->reject(fn () => $this->catalog->list($this->session, 'country'));
        $this->assertSame(0, $this->database->table('visa_countries')->count());
    }

    public function test_hr_head_is_denied(): void
    {
        $this->signedInStaff('hr');
        $this->assertDenied();
    }

    private function assertDenied(): void
    {
        $audits = $this->database->table('audit_events')->count();
        $countries = $this->database->table('visa_countries')->count();
        foreach ([
            fn () => $this->country(['name_ar' => 'محظور']),
            fn () => $this->catalog->update($this->staffSession, 'country', 1, $this->item()),
            fn () => $this->catalog->list($this->staffSession, 'country'),
            fn () => $this->catalog->similar($this->staffSession, 'country', ['name' => 'مصر']),
        ] as $action) {
            try {
                $action();
                $this->fail('Catalog access must be denied.');
            } catch (AuthorizationException $error) {
                $this->assertSame(__('visa_catalog.forbidden'), $error->getMessage());
            }
        }
        $this->assertSame($audits, $this->database->table('audit_events')->count());
        $this->assertSame($countries, $this->database->table('visa_countries')->count());
    }

    public function test_list_is_paginated_ordered_filtered_and_searches_literally(): void
    {
        $this->visaHead();
        $first = $this->country(['name_ar' => 'نسبة 100% مضمونة', 'name_en' => 'Under_score', 'display_order' => 3]);
        $second = $this->country(['name_ar' => 'نسبة 1000 مضمونة', 'name_en' => 'Underxscore', 'display_order' => 1, 'status' => 'inactive']);
        $third = $this->country(['name_ar' => 'علامة!تعجب', 'name_en' => 'Bang', 'display_order' => 3]);
        $other = $this->country(['name_ar' => 'الأردن', 'name_en' => 'Jordan', 'display_order' => 2]);
        foreach (range(1, 26) as $index) {
            $this->catalog->create($this->staffSession, 'type', $this->item(['name_ar' => 'نوع '.$index, 'country_id' => $other, 'display_order' => 1]));
        }
        $this->catalog->create($this->staffSession, 'type', $this->item(['name_ar' => 'نوع آخر', 'country_id' => $first]));

        $ids = fn (array $filters, string $kind = 'country'): array => array_map(fn (object $row): int => (int) $row->id, $this->catalog->list($this->staffSession, $kind, $filters)->items());
        $this->assertSame([$second, $other, $first, $third], $ids([]));
        $this->assertSame([$first], $ids(['search' => '100%']));
        $this->assertSame([$first], $ids(['search' => 'under_']));
        $this->assertSame([$third], $ids(['search' => '!']));
        $this->assertSame([$second], $ids(['search' => 'مضمونة', 'status' => 'inactive']));
        $this->assertSame([$second, $first], $ids(['search' => 'نِسبة 100']));
        $this->assertSame([$other], $ids(['search' => 'JORDAN']));

        $page = $this->catalog->list($this->staffSession, 'type', ['country_id' => $other]);
        $this->assertSame([26, 25, 2], [$page->total(), $page->perPage(), $page->lastPage()]);
        $this->assertSame(['id', 'country_id', 'name_ar', 'name_en', 'status', 'display_order', 'created_at', 'updated_at'], array_keys((array) $page->items()[0]));
        $this->assertSame(1, $this->catalog->list($this->staffSession, 'type', ['country_id' => $first])->total());

        $this->invalid(fn () => $this->catalog->list($this->staffSession, 'country', ['status' => 'deleted']), 'status');
        $this->invalid(fn () => $this->catalog->list($this->staffSession, 'country', ['search' => str_repeat('a', 121)]), 'search');
        $this->invalid(fn () => $this->catalog->list($this->staffSession, 'country', ['country_id' => $other]), 'input');
        $this->invalid(fn () => $this->catalog->list($this->staffSession, 'country', ['order' => 'id desc']), 'input');
        $this->invalid(fn () => $this->catalog->list($this->staffSession, 'country', ['search' => "مصر\u{2066}"]), 'search');
    }

    public function test_similar_names_are_advisory_bounded_and_include_inactive_items(): void
    {
        $this->visaHead();
        $exact = $this->country(['name_ar' => 'مصر', 'status' => 'inactive', 'display_order' => 9]);
        $contains = $this->country(['name_ar' => 'مصر الجديدة', 'name_en' => 'New Egypt', 'display_order' => 1]);
        $this->country(['name_ar' => 'الأردن', 'name_en' => 'Jordan']);
        foreach (range(1, 12) as $index) {
            $this->catalog->create($this->staffSession, 'supplier', $this->item(['name_ar' => 'مورد '.$index, 'name_en' => null]));
        }

        $similar = $this->catalog->similar($this->staffSession, 'country', ['name' => 'مِـصْر']);
        $this->assertSame([$exact, $contains], array_map('intval', array_column($similar, 'id')));
        $this->assertSame('inactive', $similar[0]['status']);
        $this->assertArrayNotHasKey('normalized_name', $similar[0]);
        $this->assertCount(10, $this->catalog->similar($this->staffSession, 'supplier', ['name' => 'مورد']));
        $this->assertSame([], $this->catalog->similar($this->staffSession, 'supplier', ['name' => '%']));
        $this->assertSame([], $this->catalog->similar($this->staffSession, 'country', ['name' => '_']));

        $this->invalid(fn () => $this->catalog->similar($this->staffSession, 'country', ['name' => ' ']), 'name');
        $this->invalid(fn () => $this->catalog->similar($this->staffSession, 'country', ['name' => 'مصر', 'status' => 'active']), 'input');
        $this->invalid(fn () => $this->catalog->similar($this->staffSession, 'country', ['name' => str_repeat('م', 121)]), 'name');
        $egypt = $this->catalog->similar($this->staffSession, 'type', ['name' => 'سياحة', 'country_id' => $exact]);
        $this->assertSame([], $egypt);
    }
}

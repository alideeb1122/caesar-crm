<?php

namespace Tests\Unit;

use App\ArgoWorkspace\ClientFields;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ARGO-SPACE-2 client profile rules without a database: the original 22 fields, order and options, required name, select
 * defaults and custom values, dates and issue order, email, lengths, the separate agency code and activity status, and
 * bilingual option labels. Scope fields and uniqueness are ArgoSpaceClientsTest's on MariaDB.
 */
class ArgoSpaceClientFieldsTest extends TestCase
{
    private function refused(array $input, string $field, ?object $old = null): void
    {
        try {
            ClientFields::values($input, $old);
            $this->fail('Accepted an invalid '.$field);
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    public function test_the_original_twenty_two_fields_keep_their_order_keys_and_options(): void
    {
        $this->assertSame(['name', 'externalId', 'type', 'stage', 'country', 'city', 'branch', 'owner', 'assignedTo', 'source', 'parentId', 'contact', 'phone', 'email',
            'priority', 'registered', 'contracted', 'firstIssue', 'lastIssue', 'followup', 'reason', 'notes'], array_column(ClientFields::FIELDS, 0));
        $this->assertSame(['وكالة سفر', 'موزّع رئيسي', 'وكالة فرعية', 'شركة / مؤسسة', 'عميل مباشر', 'شريك API'], ClientFields::OPTIONS['type']);
        $this->assertSame(['عميل محتمل', 'تم التواصل', 'تفاوض', 'تم التعاقد', 'تدريب / ديمو', 'تمويل الرصيد', 'أول إصدار', 'متابعة الاستخدام', 'مفقود'], ClientFields::OPTIONS['stage']);
        $this->assertSame(['الإمارات', 'سوريا', 'العراق', 'تركيا', 'ماليزيا', 'إندونيسيا', 'جورجيا'], ClientFields::OPTIONS['country']);
        $this->assertSame(['تسجيل المنصة', 'اتصال مباشر', 'إحالة', 'زيارة ميدانية', 'حملة تسويقية'], ClientFields::OPTIONS['source']);
        $this->assertSame(['عادية', 'عالية', 'منخفضة'], ClientFields::OPTIONS['priority']);
        $this->assertNotContains('Completed', ClientFields::OPTIONS['stage']);
    }

    public function test_a_new_client_needs_a_name_and_takes_the_first_type_and_stage(): void
    {
        $this->refused(['name' => '  '], 'name');
        $values = ClientFields::values(['name' => ' وكالة النور ', 'external_id' => '00123', 'agency_code' => 'AG-7', 'city' => ''], null);
        $this->assertSame('وكالة النور', $values['name']);
        $this->assertSame('00123', $values['external_id'], 'the client number keeps its zeros');
        $this->assertSame('AG-7', $values['agency_code']);
        $this->assertSame('وكالة سفر', $values['type']);
        $this->assertSame('عميل محتمل', $values['stage']);
        $this->assertNull($values['city']);
        $this->assertNull($values['activity_status']);
        $this->assertArrayNotHasKey('branch_id', $values, 'scope fields are checked with the grants');
    }

    public function test_selects_accept_listed_options_or_the_value_already_held(): void
    {
        $this->refused(['name' => 'A', 'stage' => 'Completed'], 'stage');
        $this->refused(['name' => 'A', 'country' => 'Egypt'], 'country');
        $old = (object) ['type' => 'وكالة سفر', 'stage' => 'Completed Active', 'country' => null, 'source' => null, 'priority' => null];
        $this->assertSame('Completed Active', ClientFields::values(['name' => 'A', 'stage' => 'Completed Active'], $old)['stage'], 'a custom stage survives an edit');
        $this->assertSame('Completed Active', ClientFields::values(['name' => 'A', 'stage' => ''], $old)['stage']);
        $this->assertSame('Completed Active', ClientFields::option('stage', '', (object) ['stage' => 'Completed Active']));
        $this->expectException(ValidationException::class);
        ClientFields::option('stage', 'Completed', (object) ['stage' => 'مفقود']);
    }

    public function test_dates_issue_order_email_activity_and_lengths_are_checked(): void
    {
        $this->refused(['name' => 'A', 'registered_on' => '2026-02-30'], 'registered_on');
        $this->refused(['name' => 'A', 'followup_on' => '18/12/2026'], 'followup_on');
        $this->refused(['name' => 'A', 'first_issue_on' => '2026-12-10', 'last_issue_on' => '2026-12-09'], 'last_issue_on');
        $this->assertSame('2026-12-10', ClientFields::values(['name' => 'A', 'first_issue_on' => '2026-12-10', 'last_issue_on' => '2026-12-10'], null)['last_issue_on']);
        $this->refused(['name' => 'A', 'email' => 'not-an-email'], 'email');
        $this->refused(['name' => 'A', 'activity_status' => 'paused'], 'activity_status');
        $this->refused(['name' => str_repeat('a', 201)], 'name');
        $this->refused(['name' => 'A', 'notes' => str_repeat('n', 4001)], 'notes');
        $this->refused(['name' => "A\u{0007}"], 'name');
        $this->assertSame("سطر\nسطر", ClientFields::values(['name' => 'A', 'reason' => "سطر\r\nسطر"], null)['reason'], 'long text keeps its lines');
    }

    /** ARGO-CLOSE-20: today and earlier are accepted, tomorrow is refused, and a stored future date left unchanged does not block an edit. */
    public function test_issue_dates_cannot_be_in_the_future_but_a_stored_one_is_never_silently_changed(): void
    {
        $today = '2026-12-19';
        foreach (['first_issue_on', 'last_issue_on'] as $column) {
            $this->assertSame($today, ClientFields::values(['name' => 'A', $column => $today], null, $today)[$column]);
            try {
                ClientFields::values(['name' => 'A', $column => '2026-12-20'], null, $today);
                $this->fail('Accepted a future '.$column);
            } catch (ValidationException $error) {
                $this->assertArrayHasKey($column, $error->errors());
            }
        }
        $old = (object) ['type' => 'وكالة سفر', 'stage' => 'أول إصدار', 'country' => null, 'source' => null, 'priority' => null, 'last_issue_on' => '2099-01-01', 'first_issue_on' => null,
            'followup_on' => null];
        $this->assertSame('2099-01-01', ClientFields::values(['name' => 'A', 'last_issue_on' => '2099-01-01'], $old, $today)['last_issue_on'], 'kept as stored');
        $this->refused(['name' => 'A', 'last_issue_on' => '2099-02-01'], 'last_issue_on', $old);
        $this->assertSame('2026-12-01', ClientFields::values(['name' => 'A', 'contracted_on' => '2026-12-01', 'registered_on' => '2026-12-05'], null, $today)['contracted_on'],
            'a contract before registration stays allowed');
    }

    /** ARGO-CLOSE-20: a new client's date is checked (it becomes a task); an edit keeps the stored legacy date whatever is posted. */
    public function test_the_follow_up_date_is_checked_on_creation_and_kept_on_edit(): void
    {
        $this->assertSame('2026-12-20', ClientFields::values(['name' => 'A', 'followup_on' => '2026-12-20'], null)['followup_on']);
        $old = (object) ['type' => 'وكالة سفر', 'stage' => 'عميل محتمل', 'country' => null, 'source' => null, 'priority' => null, 'last_issue_on' => null, 'first_issue_on' => null,
            'followup_on' => '2026-12-01'];
        $this->assertSame('2026-12-01', ClientFields::values(['name' => 'A', 'followup_on' => '2027-01-05'], $old)['followup_on']);
        $this->assertSame('2026-12-01', ClientFields::values(['name' => 'A', 'followup_on' => 'bad'], $old)['followup_on'], 'an edit never writes the profile date');
    }

    public function test_option_labels_are_translated_only_in_english(): void
    {
        app()->setLocale('en');
        $this->assertSame('Travel agency', ClientFields::label('type', 'وكالة سفر'));
        $this->assertSame('Completed Active', ClientFields::label('stage', 'Completed Active'), 'a legacy value shows its label');
        $this->assertSame('Custom stage', ClientFields::label('stage', 'Custom stage'), 'a custom value shows as stored');
        app()->setLocale('ar');
        $this->assertSame('وكالة سفر', ClientFields::label('type', 'وكالة سفر'));
        $this->assertSame('مكتمل ونشط', ClientFields::label('stage', ' completed active '), 'ARGO-CLOSE-20: the legacy stages read in Arabic; the stored value stays');
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ([...array_keys(ClientFields::FIELDS), 'team_id', 'agency_code', 'activity_status'] as $column) {
                $this->assertStringNotContainsString('argo_clients.', __('argo_clients.fields.'.$column), $column);
            }
        }
    }

    /**
     * ARGO-CLOSE-20: both languages carry the same client and home keys, and Arabic shows no English status words. English
     * alone labels the stored Arabic options and daily templates.
     */
    public function test_arabic_and_english_texts_match_and_arabic_labels_are_arabic(): void
    {
        foreach (['argo_clients', 'argo_home'] as $file) {
            $ar = Arr::dot(require lang_path('ar/'.$file.'.php'));
            $en = array_filter(Arr::dot(require lang_path('en/'.$file.'.php')),
                fn (string $key): bool => ! str_starts_with($key, 'options.') && ! str_starts_with($key, 'daily.templates.'), ARRAY_FILTER_USE_KEY);
            $this->assertSame([], array_values(array_diff(array_keys($ar), array_keys($en))), $file.' keys missing in English');
            $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($ar))), $file.' keys missing in Arabic');
        }
        app()->setLocale('ar');
        foreach (['argo_clients.fields.agency_code', 'argo_clients.scopes.completed', 'argo_clients.scopes.completedActive', 'argo_clients.scopes.inactive',
            'argo_clients.activity_filters.Active', 'argo_clients.activity_filters.Inactive', 'argo_clients.activity.active', 'argo_clients.activity_labels.active_issue'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z]/', __($key), $key);
        }
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z]/', __('argo_home.cards.completed')[0].__('argo_home.cards.completedActive')[0]);
    }
}

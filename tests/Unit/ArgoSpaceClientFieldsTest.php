<?php

namespace Tests\Unit;

use App\ArgoWorkspace\ClientFields;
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

    public function test_option_labels_are_translated_only_in_english(): void
    {
        app()->setLocale('en');
        $this->assertSame('Travel agency', ClientFields::label('type', 'وكالة سفر'));
        $this->assertSame('Completed Active', ClientFields::label('stage', 'Completed Active'), 'a custom value shows as stored');
        app()->setLocale('ar');
        $this->assertSame('وكالة سفر', ClientFields::label('type', 'وكالة سفر'));
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (array_keys(ClientFields::FIELDS) as $column) {
                $this->assertStringNotContainsString('argo_clients.', __('argo_clients.fields.'.$column), $column);
            }
        }
    }
}

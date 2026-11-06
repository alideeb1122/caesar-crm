<?php

namespace Tests\Feature;

use App\Calendar\CalendarChanges;
use App\Calendar\CalendarEvents;
use Tests\Support\CalendarTestCase;

class OwnerNotificationMenuTest extends CalendarTestCase
{
    private function ownerId(): int
    {
        return (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
    }

    public function test_menu_is_bounded_read_only_and_contains_only_the_current_owners_calendar(): void
    {
        $this->publisher('hr');
        for ($number = 1; $number <= 6; $number++) {
            $this->createEvent(['title' => 'موعد <script>bad()</script> '.$number, 'audience' => 'users',
                'department_ids' => [], 'user_ids' => [$this->ownerId()]], (string) $number);
        }
        app(CalendarEvents::class)->createForOwner($this->session, str_repeat('o', 32), $this->draft([
            'title' => 'خاص بالموظف', 'audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']],
        ]));
        $this->signInHttp();
        $this->withHeaders(['Accept' => 'application/json']);
        $response = $this->httpRequest('/owner/notifications/menu?lang=ar')->assertOk();
        $response->assertJsonCount(5, 'items')->assertJsonPath('items.0.unread', true);
        foreach ($response->json('items') as $notice) {
            $this->assertSame(['title', 'text', 'time', 'unread', 'url', 'inbox_url'], array_keys($notice));
            $this->assertStringContainsString('موعد <script>bad()</script>', $notice['text']);
            $this->assertStringStartsWith(route('owner.calendar.index'), $notice['url']);
        }
        $this->assertStringNotContainsString('خاص بالموظف', $response->getContent());
        $this->assertSame(0, $this->database->table('user_notifications')->whereNotNull('read_at')->count());
    }

    public function test_read_all_requires_csrf_and_marks_only_personal_calendar_without_resolving_events(): void
    {
        $this->publisher('hr');
        $this->createEvent(['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->ownerId()]]);
        app(CalendarEvents::class)->createForOwner($this->session, str_repeat('o', 32), $this->draft([
            'audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']],
        ]));
        $this->signInHttp();
        $this->withHeaders(['Accept' => 'application/json']);
        $this->httpRequest('/owner/notifications/read-all', ['_token' => 'invalid'])->assertStatus(419);
        $this->assertSame(0, $this->database->table('user_notifications')->whereNotNull('read_at')->count());
        $this->httpRequest('/owner/notifications/read-all', [])->assertOk()->assertJsonPath('marked', 1);
        $this->httpRequest('/owner/notifications/read-all', [])->assertOk()->assertJsonPath('marked', 0);
        $this->assertSame(1, $this->database->table('user_notifications')->where('recipient_user_id', $this->ownerId())->whereNotNull('read_at')->count());
        $this->assertSame(0, $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->whereNotNull('read_at')->count());
        $this->assertSame(0, $this->database->table('notification_events')->whereNotNull('resolved_at')->count());
        $this->httpRequest('/owner/notifications/summary')->assertOk()->assertJsonPath('unread_calendar', 0);
    }

    public function test_owner_removal_notice_stays_generic_without_revoking_owner_calendar_oversight(): void
    {
        $this->publisher('hr');
        $event = $this->createEvent(['title' => 'عنوان لا يظهر بعد الاستبعاد', 'audience' => 'users',
            'department_ids' => [], 'user_ids' => [$this->ownerId()]]);
        app(CalendarChanges::class)->updateForStaff($this->staffSession, $event['id'], [
            'idempotency_key' => str_repeat('u', 32), 'expected_version' => 1, 'reason' => 'تغيير نطاق الإدراج',
            'event' => $this->draft(['title' => 'عنوان جديد خاص', 'audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']]]),
        ]);
        $this->signInHttp();
        $this->withHeaders(['Accept' => 'application/json']);
        $response = $this->httpRequest('/owner/notifications/menu?lang=en')->assertOk();
        $response->assertJsonCount(2, 'items');
        $removed = collect($response->json('items'))->sole(fn (array $notice): bool => $notice['title'] === __('calendar_inbox.removed_title', [], 'en'));
        $this->assertNull($removed['url']);
        $this->assertStringNotContainsString('عنوان لا يظهر بعد الاستبعاد', $removed['text']);
        $this->assertStringNotContainsString('عنوان جديد خاص', $removed['text']);
        $this->assertNotEmpty($removed['inbox_url']);
        // The old creation notice still resolves through the Owner's unchanged global calendar oversight.
        $original = collect($response->json('items'))->sole(fn (array $notice): bool => $notice['title'] === __('calendar_inbox.title', [], 'en'));
        $this->assertSame('عنوان جديد خاص', $original['text']);
        $this->assertSame(route('owner.calendar.show', ['id' => $event['id'], 'lang' => 'en']), $original['url']);
        $response->assertHeader('Cache-Control', 'no-store, private');
    }
}

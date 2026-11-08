<?php

namespace Tests\Feature;

use App\Calendar\CalendarChanges;
use App\Calendar\CalendarEvents;
use App\Notifications\CalendarInbox;
use App\Notifications\NotificationCenter;
use Illuminate\Validation\ValidationException;
use Tests\Support\CalendarTestCase;

class CalendarInboxTest extends CalendarTestCase
{
    public function test_staff_menu_is_bounded_and_read_all_is_personal_without_resolving_events(): void
    {
        $this->publisher();
        for ($number = 1; $number <= 6; $number++) {
            app(CalendarEvents::class)->createForOwner($this->session, str_repeat((string) $number, 32), $this->draft([
                'title' => 'Menu '.$number, 'audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']],
            ]));
        }
        $this->staffHttp();
        $this->withHeaders(['Accept' => 'application/json']);
        $items = $this->httpRequest('/staff/notifications/menu?lang=en')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('items');
        $this->assertCount(5, $items);
        $this->assertSame(['Menu 6', 'Menu 5', 'Menu 4', 'Menu 3', 'Menu 2'], array_column($items, 'text'));
        $this->assertSame([true], array_values(array_unique(array_column($items, 'unread'))));
        $this->httpRequest('/staff/notifications/read-all', [])->assertOk()->assertExactJson(['marked' => 6]);
        $this->httpRequest('/staff/notifications/read-all', [])->assertOk()->assertExactJson(['marked' => 0]);
        $this->assertSame(0, $this->database->table('notification_events')->where('state', '<>', 'open')->count());
        $this->assertSame(0, $this->database->table('user_notifications')->whereNotNull('acknowledged_at')->count());
    }

    public function test_reading_is_personal_idempotent_and_does_not_resolve_the_shared_calendar_event(): void
    {
        $this->publisher();
        $this->ownerEvent();
        $inbox = app(CalendarInbox::class);
        $center = app(NotificationCenter::class);
        $this->assertSame(1, $inbox->unreadForStaff($this->staffSession));
        $page = $center->page($this->staffSession, $this->filters());
        $notice = $page->sole();
        $this->assertSame('calendar', $notice->type);
        $this->assertSame('staff.calendar.show', $notice->open[0]);
        $this->assertNull($notice->read_at, 'GET listing must not mark an inbox row read.');
        $this->assertSame('read', $inbox->readForStaff($this->staffSession, $notice->id));
        $first = $this->database->table('user_notifications')->where('id', $notice->id)->value('read_at');
        $this->assertSame('already', $inbox->readForStaff($this->staffSession, $notice->id));
        $this->assertSame($first, $this->database->table('user_notifications')->where('id', $notice->id)->value('read_at'));
        $this->assertSame(0, $inbox->unreadForStaff($this->staffSession));
        $this->assertSame(0, $center->page($this->staffSession, $this->filters(['status' => 'open']))->total());
        $this->assertSame(1, $center->page($this->staffSession, $this->filters(['status' => 'done']))->total());
        $this->assertSame('open', $this->database->table('notification_events')->where('kind', 'calendar_event')->value('state'));
        $this->assertNull($this->database->table('user_notifications')->where('id', $notice->id)->value('acknowledged_at'));
    }

    public function test_old_normal_rows_lose_content_and_removal_rows_never_reveal_it_even_after_readding(): void
    {
        $this->publisher();
        $event = $this->ownerEvent();
        $this->retarget($event['id'], [$this->ownerId()], 1, '2');
        $page = app(NotificationCenter::class)->page($this->staffSession, $this->filters());
        $this->assertSame(2, $page->total());
        foreach ($page as $notice) {
            $this->assertNull($notice->open);
            $this->assertNull($notice->details);
            $this->assertStringNotContainsString('سرّي', $notice->summary);
        }
        $this->staffHttp();
        $this->withHeaders(['Accept' => 'application/json']);
        foreach ($this->httpRequest('/staff/notifications/menu?lang=en')->assertOk()->json('items') as $notice) {
            $this->assertNull($notice['url']);
            $this->assertStringNotContainsString('سرّي', $notice['text']);
        }
        $removedId = $page->firstWhere('action', 'removed')->id;
        $this->retarget($event['id'], [$this->staff['id']], 2, '3');
        $page = app(NotificationCenter::class)->page($this->staffSession, $this->filters());
        $removed = $page->firstWhere('id', $removedId);
        $this->assertNull($removed->open);
        $this->assertNull($removed->details);
        $this->assertSame('سرّي <script>bad()</script>', $page->firstWhere('action', 'updated')->details['title']);
    }

    public function test_owner_has_only_own_actual_calendar_recipients_and_cannot_read_someone_elses_mark(): void
    {
        $this->publisher('hr');
        $this->createEvent(['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->ownerId()]]);
        $ownerInbox = app(CalendarInbox::class);
        $page = $ownerInbox->pageForOwner($this->session, $this->filters());
        $this->assertSame(1, $page->total());
        $this->assertSame('owner.calendar.show', $page->sole()->open[0]);
        $this->assertSame(0, $ownerInbox->pageForOwner($this->session, $this->filters(['type' => 'finance_failure']))->total());
        $this->assertSame('not_found', $ownerInbox->readForStaff($this->staffSession, $page->sole()->id));
        $this->assertSame(1, $ownerInbox->unreadForOwner($this->session));
        $this->assertSame('read', $ownerInbox->readForOwner($this->session, $page->sole()->id));
        $this->assertSame(0, $ownerInbox->unreadForOwner($this->session));
        $this->ownerEvent();
        $this->assertSame(1, $ownerInbox->pageForOwner($this->session, $this->filters())->total(), 'Owner oversight is not an event subscription.');
    }

    public function test_owner_inbox_rejects_the_staff_session_entry(): void
    {
        $this->publisher();
        $this->expectException(ValidationException::class);
        app(CalendarInbox::class)->pageForOwner($this->staffSession, $this->filters());
    }

    public function test_staff_http_center_escapes_current_title_and_read_post_requires_csrf(): void
    {
        $this->publisher();
        $this->ownerEvent();
        $this->staffHttp();
        $this->httpRequest('/staff/notifications?lang=ar&type=calendar')->assertOk()
            ->assertSee('سرّي &lt;script&gt;bad()&lt;/script&gt;', false)
            ->assertDontSee('<script>bad()</script>', false);
        $id = (int) $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->value('id');
        $this->httpRequest('/staff/notifications/'.$id.'/read?lang=ar', ['_token' => 'invalid'])->assertStatus(419);
        $this->assertNull($this->database->table('user_notifications')->where('id', $id)->value('read_at'));
        $this->httpRequest('/staff/notifications/'.$id.'/read?lang=en', ['type' => 'calendar'])->assertStatus(303);
        $this->httpRequest('/staff/notifications?lang=en&type=calendar')->assertOk()->assertSee(trans('calendar_inbox.read_saved', [], 'en'));
        $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        $this->httpRequest('/staff/notifications/summary')->assertOk()->assertJsonPath('unread_calendar', 0);
    }

    public function test_owner_http_center_is_calendar_only_and_staff_route_is_not_an_owner_shortcut(): void
    {
        $this->publisher('hr');
        $this->createEvent(['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->ownerId()]]);
        $this->signInHttp();
        $this->httpRequest('/owner/notifications?lang=en')->assertOk()->assertSee(trans('calendar_inbox.type', [], 'en'));
        $this->httpRequest('/owner/notifications?lang=en&type=finance_failure')->assertOk()
            ->assertSee(trans('notifications.filter_invalid', [], 'en'))->assertDontSee('value="finance_failure"', false);
        $id = (int) $this->database->table('user_notifications')->where('recipient_user_id', $this->ownerId())->value('id');
        $this->httpRequest('/owner/notifications/'.$id.'/read?lang=en', [])->assertStatus(303);
        $this->httpRequest('/staff/notifications')->assertRedirect();
        $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        $this->httpRequest('/owner/notifications/summary')->assertOk()->assertJsonPath('unread_calendar', 0);
    }

    private function ownerEvent(): array
    {
        return app(CalendarEvents::class)->createForOwner($this->session, str_repeat('o', 32), $this->draft([
            'title' => 'سرّي <script>bad()</script>', 'audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']],
        ]));
    }

    private function retarget(int $id, array $users, int $version, string $key): array
    {
        return app(CalendarChanges::class)->updateForOwner($this->session, $id, [
            'idempotency_key' => str_repeat($key, 32), 'expected_version' => $version, 'reason' => 'تغيير الجمهور',
            'event' => $this->draft(['title' => 'سرّي <script>bad()</script>', 'audience' => 'users', 'department_ids' => [], 'user_ids' => $users]),
        ]);
    }

    private function ownerId(): int
    {
        return (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
    }

    private function filters(array $overrides = []): array
    {
        return $overrides + ['type' => null, 'status' => null, 'page' => 1];
    }

    private function staffHttp(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }
}

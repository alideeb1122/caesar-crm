<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/** The export screens alone, inside a bare stub layout: every state is labelled, actions are exactly the allowed ones. */
class AttendanceExportViewTest extends TestCase
{
    private string $stub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stub = sys_get_temp_dir().'/caesar-att6-view-'.bin2hex(random_bytes(4));
        mkdir($this->stub);
        file_put_contents($this->stub.'/layout.blade.php', '@yield(\'content\')');
        View::addNamespace('att6stub', $this->stub);
    }

    protected function tearDown(): void
    {
        @unlink($this->stub.'/layout.blade.php');
        @rmdir($this->stub);
        parent::tearDown();
    }

    private function shell(string $locale = 'en', bool $asOwner = false): array
    {
        app()->setLocale($locale);

        return ['shellLayout' => 'att6stub::layout', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'otherLocale' => $locale === 'ar' ? 'en' : 'ar',
            'routes' => $asOwner ? 'owner.attendance.' : 'staff.attendance.', 'asOwner' => $asOwner, 'reference' => null, 'errors' => new ViewErrorBag];
    }

    private function export(array $changes): array
    {
        return $changes + ['id' => 7, 'kind' => 'monthly', 'period' => '2026-10', 'subject' => ['id' => 5, 'row' => null], 'format' => 'xlsx', 'locale' => 'en',
            'state' => 'ready', 'attempts' => 0, 'retries' => 0, 'failure' => null, 'created_at' => '2026-10-04 14:00:00.000000', 'read_at_utc' => '2026-10-04 14:00:00.000000',
            'rows' => 4, 'ready_at' => '2026-10-04 14:00:01.000000', 'expires_at' => '2026-10-11 14:00:01.000000', 'current' => true, 'downloadable' => true,
            'retryable' => false, 'name' => 'caesar-attendance-monthly-2026-10.xlsx'];
    }

    public function test_each_state_shows_only_its_allowed_action(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $ready = view('attendance.exports.show', $this->shell($locale) + ['export' => $this->export([])])->render();
            $this->assertStringContainsString('data-export-download', $ready);
            $this->assertStringContainsString(e(route('staff.attendance.exports.download', ['id' => 7, 'lang' => $locale])), $ready);
            $this->assertStringContainsString(e(trans('attendance_exports.states.ready', [], $locale)), $ready);
            $this->assertStringContainsString(e(trans('attendance_exports.unknown_person', ['id' => 5], $locale)), $ready);
            $this->assertStringNotContainsString('data-export-refresh', $ready);
        }
        $queued = view('attendance.exports.show', $this->shell() + ['export' => $this->export(['state' => 'processing', 'attempts' => 2, 'downloadable' => false,
            'read_at_utc' => null, 'rows' => null, 'ready_at' => null, 'expires_at' => null])])->render();
        $this->assertStringContainsString('data-export-refresh', $queued);
        $this->assertStringContainsString('2 of 3', $queued);
        $this->assertStringNotContainsString('data-export-download', $queued);
        $failed = view('attendance.exports.show', $this->shell() + ['export' => $this->export(['state' => 'failed', 'failure' => 'access_changed', 'current' => false,
            'downloadable' => false, 'read_at_utc' => null, 'rows' => null, 'ready_at' => null, 'expires_at' => null])])->render();
        $this->assertStringContainsString(e(__('attendance_exports.failures.access_changed')), $failed);
        $this->assertStringContainsString(e(__('attendance_exports.not_current')), $failed);
        $this->assertStringNotContainsString('exports/7/retry', $failed);
        $retry = view('attendance.exports.show', $this->shell('en', true) + ['export' => $this->export(['state' => 'failed', 'failure' => 'export_failed', 'downloadable' => false,
            'retryable' => true, 'retries' => 1, 'read_at_utc' => null, 'rows' => null, 'ready_at' => null, 'expires_at' => null])])->render();
        $this->assertStringContainsString(e(route('owner.attendance.exports.retry', ['id' => 7, 'lang' => 'en'])), $retry);
        $this->assertStringContainsString('Manual retries left: 2', $retry);
        $this->assertStringContainsString(e(__('attendance_exports.owner_note')), $retry);
        $expired = view('attendance.exports.show', $this->shell() + ['export' => $this->export(['state' => 'expired', 'downloadable' => false])])->render();
        $this->assertStringContainsString(e(__('attendance_exports.state_help.expired')), $expired);
        $this->assertStringNotContainsString('data-export-download', $expired);
        $down = view('attendance.exports.show', ['export' => null, 'reference' => 'ref-9'] + $this->shell())->render();
        $this->assertStringContainsString('data-attendance-export="unavailable"', $down);
        $this->assertStringContainsString('ref-9', $down);
    }

    public function test_the_list_and_the_report_disclosure(): void
    {
        $list = view('attendance.exports.index', $this->shell() + ['list' => ['rows' => [$this->export([]), $this->export(['id' => 8, 'state' => 'queued', 'kind' => 'daily',
            'period' => '2026-10-04', 'subject' => null])], 'page' => 1, 'has_more' => true]])->render();
        $this->assertStringContainsString('data-export-id="7" data-export-state="ready"', $list);
        $this->assertStringContainsString('data-export-id="8" data-export-state="queued"', $list);
        $this->assertStringContainsString(e(route('staff.attendance.exports.index', ['lang' => 'en', 'page' => 2])), $list);
        $empty = view('attendance.exports.index', $this->shell() + ['list' => ['rows' => [], 'page' => 1, 'has_more' => false]])->render();
        $this->assertStringContainsString('data-attendance-exports-empty', $empty);
        $employeeList = view('attendance.exports.index', ['role' => 'employee'] + $this->shell()
            + ['list' => ['rows' => [], 'page' => 1, 'has_more' => false]])->render();
        $this->assertStringContainsString(e(route('staff.attendance.month', ['lang' => 'en'])), $employeeList);
        $this->assertStringNotContainsString(e(route('staff.attendance.report', ['lang' => 'en'])), $employeeList);
        $this->assertStringContainsString('data-attendance-exports="unavailable"', view('attendance.exports.index', $this->shell() + ['list' => null])->render());

        $form = ['kind' => 'monthly', 'fields' => ['kind' => 'monthly', 'month' => '2026-10', 'user' => '5', 'view' => 'team'], 'idempotency_key' => str_repeat('a', 32),
            'format' => 'pdf', 'errors' => new MessageBag(['export' => ['Refused "<x>"']])];
        $html = view('attendance.partials.export', $this->shell() + ['exportForm' => $form, 'exportErrors' => $form['errors']])->render();
        foreach (['name="idempotency_key" value="'.str_repeat('a', 32).'"', 'name="user" value="5"', 'name="view" value="team"', 'value="pdf" required checked',
            'Refused &quot;&lt;x&gt;&quot;', 'data-busy-form', e(route('staff.attendance.exports.store', ['lang' => 'en']))] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('<x>', $html);
    }

    public function test_the_workbook_form_has_one_period_choice_and_one_excel_action(): void
    {
        $list = ['list' => ['rows' => [], 'page' => 1, 'has_more' => false]];
        foreach (['en' => false, 'ar' => true] as $locale => $asOwner) {
            $workbook = ['mode' => 'custom', 'month' => '2026-10', 'start' => '2026-09-28', 'end' => '2026-10-03', 'errors' => new MessageBag(['workbook' => ['Refused "<x>"']])];
            $html = view('attendance.exports.index', ['role' => $asOwner ? 'owner' : 'hr', 'workbook' => $workbook] + $this->shell($locale, $asOwner) + $list)->render();
            foreach (['id="attendance-workbook"', e(route(($asOwner ? 'owner' : 'staff').'.attendance.exports.workbook', ['lang' => $locale])), 'name="mode" id="attendance-workbook-custom" value="custom" required checked',
                'type="month" name="month" value="2026-10"', 'type="date" name="start" value="2026-09-28"', 'type="date" name="end" value="2026-10-03"',
                'Refused &quot;&lt;x&gt;&quot;', e(trans('attendance_exports.workbook.submit', [], $locale))] as $expected) {
                $this->assertStringContainsString($expected, $html);
            }
            // No person, department or format filter, and no busy state that a download would leave stuck.
            $this->assertSame(1, preg_match('/id="attendance-workbook".*?<\/section>/s', $html, $section));
            foreach (['name="user"', 'name="department"', 'name="format"', 'data-busy-form', '<x>'] as $absent) {
                $this->assertStringNotContainsString($absent, $section[0]);
            }
        }
        $this->assertStringNotContainsString('data-attendance-workbook', view('attendance.exports.index', ['role' => 'department_head', 'workbook' => null] + $this->shell() + $list)->render());
    }
}

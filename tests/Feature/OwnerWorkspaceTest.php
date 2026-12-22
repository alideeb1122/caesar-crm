<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveOwnerTestCase;

class OwnerWorkspaceTest extends ActiveOwnerTestCase
{
    #[DataProvider('pages')]
    public function test_signed_in_owner_can_browse_bilingual_read_only_workspaces(string $page, string $locale): void
    {
        $this->signInHttp();
        $html = $this->httpRequest('/owner/workspace/'.$page.'?lang='.$locale.'&state=loading')->assertOk()->getContent();
        preg_match('/<h1\b[^>]*>(.*?)<\/h1>/s', $html, $heading);
        $this->assertCount(2, $heading);
        $this->assertSame(trans('owner_preview.'.$page), html_entity_decode(trim(strip_tags($heading[1])), ENT_QUOTES, 'UTF-8'));
        $this->assertStringContainsString(e(route('owner.page', ['page' => $page, 'lang' => $locale === 'ar' ? 'en' : 'ar'])), $html);
        $this->assertStringNotContainsString('/preview/owner', $html);
        $this->assertStringNotContainsString('aria-busy="true"', $html);
        $this->assertStringNotContainsString('<input name="reason"', $html);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($dom);
        // Vuexy shares one top-bar logout across desktop/mobile, never workspace mutations. V-UX3b adds exactly one read-only GET
        // request search to the toolbar, and the visa page its own GET filter form; nothing else, and no other POST.
        $forms = $xpath->query('//form');
        $this->assertSame($page === 'visa' ? 3 : 2, $forms->length);
        $logout = $xpath->query('//form[@id="workspace-logout"]');
        $this->assertSame(1, $logout->length);
        $this->assertSame(route('owner.logout', ['lang' => $locale]), $logout->item(0)->getAttribute('action'));
        $this->assertSame('post', $logout->item(0)->getAttribute('method'));
        $this->assertSame(['_token'], array_map(fn ($input) => $input->getAttribute('name'), iterator_to_array($xpath->query('.//input', $logout->item(0)))));
        $this->assertSame(1, $xpath->query('//form[@method="post"]')->length);
        $search = $xpath->query('//header//form[contains(@class,"workspace-request-search")]');
        $this->assertSame(1, $search->length);
        $this->assertSame(match ($page) {
            'reservations' => route('owner.reservation-tickets.index'),
            'transport' => route('owner.reservation-ground.index'),
            default => route('owner.page', ['page' => 'visa']),
        }, $search->item(0)->getAttribute('action'));
        $this->assertSame('get', $search->item(0)->getAttribute('method'));
        $this->assertSame(['lang', 'q'], array_map(fn ($input) => $input->getAttribute('name'), iterator_to_array($xpath->query('.//input', $search->item(0)))));
        $this->assertSame($locale, $xpath->query('.//input[@name="lang"]', $search->item(0))->item(0)->getAttribute('value'));
        $this->assertSame('', $xpath->query('.//button', $search->item(0))->item(0)->getAttribute('name'));
        if ($page === 'visa') {
            $filters = $xpath->query('//main//form[@method="get"]');
            $this->assertSame(1, $filters->length);
            $this->assertSame(route('owner.page', ['page' => 'visa']), $filters->item(0)->getAttribute('action'));
            $this->assertSame(0, $xpath->query('.//input[@name="_token"]', $filters->item(0))->length);
        }
        if ($page === 'settings') {
            $links = $xpath->query('//main//a[@href="'.route('owner.report-recipients.index', ['lang' => $locale]).'"]');
            $this->assertSame(1, $links->length);
        }
        $currentLinks = $xpath->query($page === 'notifications'
            ? '//header[contains(@class,"layout-navbar")]//a[@aria-current="page"]'
            : '//aside[@id="layout-menu"]//a[@aria-current="page"]');
        $this->assertSame(1, $currentLinks->length);
        // HR-WORKSPACE: the HR entry opens the real read-only HR area instead of its status page.
        $this->assertSame(match ($page) {
            'notifications' => route('owner.notifications.index', ['lang' => $locale]),
            'hr' => route('owner.hr.summaries.index', ['lang' => $locale]),
            default => route('owner.page', ['page' => $page, 'lang' => $locale]),
        }, $currentLinks->item(0)->getAttribute('href'));
    }

    public static function pages(): array
    {
        $cases = [];
        foreach (['visa', 'reservations', 'transport', 'hr', 'reports', 'assignments', 'audit', 'conversations', 'notifications', 'settings'] as $page) {
            foreach (['ar', 'en'] as $locale) {
                $cases[$page.'-'.$locale] = [$page, $locale];
            }
        }

        return $cases;
    }

    public function test_workspace_needs_real_session_and_rejects_unknown_pages_and_writes(): void
    {
        $this->enableHttp();
        $this->httpRequest('/owner/workspace/reservations')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->signInHttp();
        $this->httpRequest('/owner/workspace/employees?lang=en')->assertRedirect(route('owner.accounts', ['lang' => 'en']));
        // FIN-WORKSPACE: the files entry is the real read-only department files page now.
        $this->httpRequest('/owner/workspace/files?lang=en')->assertRedirect(route('owner.department-files.index', ['lang' => 'en']));
        // ADMIN-ANNOUNCEMENTS: the announcements entry is the real announcements page now.
        $this->httpRequest('/owner/workspace/announcements?lang=en')->assertRedirect(route('owner.announcements.index', ['lang' => 'en']));
        $this->httpRequest('/owner/workspace/sessions')->assertNotFound();
        $this->httpRequest('/owner/workspace/reservations', [])->assertStatus(405);
    }

    public function test_real_home_has_vuexy_summary_and_department_links_without_fictional_metrics(): void
    {
        $this->signInHttp();
        $this->httpRequest('/owner')->assertOk()
            ->assertSeeInOrder([
                'data-owner-panel="visa"', 'data-owner-panel="reservations"', 'data-owner-panel="hr"',
                'data-owner-finance-panel="ready"', 'data-owner-quick-access', 'data-owner-details',
            ], false)
            ->assertSeeInOrder([trans('executive_dashboard.attendance_help', [], 'ar'), trans('executive_dashboard.attendance_unknown', [], 'ar')])
            ->assertSee('لا تعني البيانات غير المتاحة أن عدد العمليات صفر.')
            ->assertSee('data-executive-dashboard="ready"', false)
            ->assertSee('data-dashboard-attendance="connected"', false)
            ->assertSee('data-dashboard-attendance-unknown', false)
            ->assertDontSee('data-dashboard-attendance="not_connected"', false)
            // Without dated eligibility, no missing-day count is proven. Unknown must not become zero.
            ->assertDontSee('data-dashboard-count="attendance.not_recorded_days"', false)
            ->assertSee('data-dashboard-unknown="attendance.current.no_registration.known_not_recorded_days">'.trans('executive_dashboard.attendance_missing.unknown', [], 'ar').'</span>', false)
            ->assertSee('data-dashboard-unknown="attendance.comparison.no_registration.known_not_recorded_days">'.trans('executive_dashboard.attendance_missing.unknown', [], 'ar').'</span>', false)
            ->assertDontSee('data-dashboard-count="attendance.current.no_registration.known_not_recorded_days">0', false)
            ->assertDontSee('data-dashboard-count="attendance.comparison.no_registration.known_not_recorded_days">0', false)
            ->assertSee('css/vuexy-workspace.css', false)
            ->assertSee(e(route('owner.departments', ['lang' => 'ar'])), false)
            ->assertSee(e(route('owner.accounts', ['lang' => 'ar'])), false)
            ->assertDontSee('ui-reference/', false)
            ->assertDontSee('data-count=', false)
            ->assertDontSee('أمثلة حالات العرض')
            ->assertDontSee('/preview/owner');
    }
}

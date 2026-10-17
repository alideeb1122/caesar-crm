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
        // Vuexy shares one top-bar logout across desktop/mobile, never workspace mutations.
        $forms = $xpath->query('//form');
        $this->assertSame(1, $forms->length);
        $this->assertSame('workspace-logout', $forms->item(0)->getAttribute('id'));
        foreach ($forms as $form) {
            $this->assertSame(route('owner.logout', ['lang' => $locale]), $form->getAttribute('action'));
            $this->assertSame('post', $form->getAttribute('method'));
            $this->assertSame(1, $xpath->query('.//input[@name="_token"]', $form)->length);
        }
        $currentLinks = $xpath->query($page === 'notifications'
            ? '//header[contains(@class,"layout-navbar")]//a[@aria-current="page"]'
            : '//aside[@id="layout-menu"]//a[@aria-current="page"]');
        $this->assertSame(1, $currentLinks->length);
        $this->assertSame(route('owner.page', ['page' => $page, 'lang' => $locale]), $currentLinks->item(0)->getAttribute('href'));
    }

    public static function pages(): array
    {
        $cases = [];
        foreach (['visa', 'reservations', 'transport', 'hr', 'reports', 'announcements', 'assignments', 'files', 'audit', 'conversations', 'notifications', 'settings'] as $page) {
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
        $this->httpRequest('/owner/workspace/sessions')->assertNotFound();
        $this->httpRequest('/owner/workspace/reservations', [])->assertStatus(405);
    }

    public function test_real_home_has_vuexy_summary_and_department_links_without_fictional_metrics(): void
    {
        $this->signInHttp();
        $this->httpRequest('/owner')->assertOk()
            ->assertSeeInOrder(['الملخص التنفيذي', trans('ui_reference.unavailable', [], 'ar'), 'الأقسام والتشغيل', 'مساحة الإدارة'])
            ->assertSee('لا تعني البيانات غير المتاحة أن عدد العمليات صفر.')
            ->assertSee('بانتظار ربط البيانات')
            ->assertSee('css/vuexy-workspace.css', false)
            ->assertSee(e(route('owner.departments', ['lang' => 'ar'])), false)
            ->assertSee(e(route('owner.accounts', ['lang' => 'ar'])), false)
            ->assertDontSee('ui-reference/', false)
            ->assertDontSee('data-count=', false)
            ->assertDontSee('أمثلة حالات العرض')
            ->assertDontSee('/preview/owner');
    }
}

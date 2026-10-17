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
        // Desktop and native mobile More each expose logout, never workspace mutations.
        $forms = $xpath->query('//form');
        $this->assertSame(2, $forms->length);
        foreach ($forms as $form) {
            $this->assertSame(route('owner.logout', ['lang' => $locale]), $form->getAttribute('action'));
            $this->assertSame('post', $form->getAttribute('method'));
            $this->assertSame(1, $xpath->query('.//input[@name="_token"]', $form)->length);
        }
        $currentLinks = $xpath->query($page === 'notifications'
            ? '//header[contains(@class,"topbar")]//a[@aria-current="page"]'
            : '//div[@class="rail-options"]/a[@aria-current="page"]');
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

    public function test_real_home_contains_the_complete_executive_sections_and_no_preview_tools(): void
    {
        $this->signInHttp();
        $this->httpRequest('/owner')->assertOk()
            ->assertSeeInOrder(['الملخص التنفيذي', 'اتجاه حركة الشركة', 'الفيز الأكثر طلبًا', 'أداء الأقسام', 'المتابعة التنفيذية', 'الحركة المهمة', 'التقارير والتصدير', 'مساحة الإدارة'])
            ->assertSee('البيع والتكلفة والنتيجة، لكل عملة بشكل مستقل.')
            ->assertSee('بانتظار ربط البيانات')
            ->assertDontSee('أمثلة حالات العرض')
            ->assertDontSee('/preview/owner');
    }
}

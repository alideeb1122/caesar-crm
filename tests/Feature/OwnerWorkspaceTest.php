<?php

namespace Tests\Feature;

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
        $this->assertSame(1, substr_count($html, '<form '));
        $this->assertStringContainsString('action="'.e(route('owner.logout', ['lang' => $locale])).'"', $html);
        preg_match('/<div class="desktop-navigation">(.*?)<\/nav>/s', $html, $navigation);
        $this->assertCount(2, $navigation);
        $this->assertSame(1, substr_count($navigation[1], 'aria-current="page"'));
        $this->assertMatchesRegularExpression('/<a[^>]+href="'.preg_quote(e(route('owner.page', ['page' => $page, 'lang' => $locale])), '/').'"[^>]+aria-current="page"/', $navigation[1]);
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
            ->assertSeeInOrder(['الملخص التنفيذي', 'أداء الأقسام', 'وصول سريع', 'تفاصيل المتابعة', 'حركة الشركة', 'التنبيهات الحرجة', 'أحدث الحركة المهمة', 'التقارير الجاهزة'])
            ->assertSee('دون جمع عملات مختلفة')
            ->assertDontSee('أمثلة حالات العرض')
            ->assertDontSee('/preview/owner');
    }
}

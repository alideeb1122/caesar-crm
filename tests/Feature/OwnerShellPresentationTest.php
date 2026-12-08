<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OwnerShellPresentationTest extends TestCase
{
    #[DataProvider('locales')]
    public function test_compact_home_has_named_icons_one_language_switch_and_closed_details(string $locale, string $other): void
    {
        $html = $this->get('/preview/owner?lang='.$locale)->assertOk()->getContent();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($dom);

        $this->assertSame(1, $xpath->query('//nav[@class="languages"]/a')->length);
        $this->assertSame($other, $xpath->query('//nav[@class="languages"]/a')->item(0)->getAttribute('lang'));
        $this->assertSame(4, $xpath->query('//a[@class="operation-tile"]')->length);
        $this->assertSame(4, $xpath->query('//a[@class="operation-tile"]//span[@class="department-icon"]/svg')->length);
        $this->assertSame(0, $xpath->query('//details[@class="follow-up-details"]/@open')->length);
        $this->assertSame(0, $xpath->query('//span[@class="notification-dot"]')->length);
        foreach ($xpath->query('//a[contains(@class,"nav-item")]') as $link) {
            $this->assertNotSame('', trim($link->textContent));
            $this->assertSame(1, $xpath->query('.//svg[@aria-hidden="true"]', $link)->length);
        }
    }

    public static function locales(): array
    {
        return [['ar', 'en'], ['en', 'ar']];
    }

    public function test_welcome_uses_current_owner_name_and_escapes_markup(): void
    {
        app()->setLocale('ar');
        $html = view('owner.partials.welcome', [
            'locale' => 'ar', 'owner' => (object) ['display_name_ar' => '<b>نور</b>', 'display_name_en' => 'Noor', 'account_code' => 'OWN-0001'],
        ])->render();
        $this->assertStringContainsString('أهلًا، أ. &lt;b&gt;نور&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>نور</b>', $html);
        $this->assertStringContainsString('<span dir="ltr">OWN-0001</span>', $html);
    }

    #[DataProvider('unreadStates')]
    public function test_notification_marker_only_appears_for_positive_unread_count(?int $count, bool $marked): void
    {
        $html = view('owner.partials.header-tools', [
            'workspaceUrls' => ['notifications' => '/owner/workspace/notifications'],
            'locale' => 'ar', 'languageUrl' => '/owner?lang=en', 'unreadNotifications' => $count,
        ])->render();
        $this->assertSame($marked, str_contains($html, 'class="notification-dot"'));
    }

    public static function unreadStates(): array
    {
        return [[null, false], [0, false], [1, true], [12, true]];
    }
}

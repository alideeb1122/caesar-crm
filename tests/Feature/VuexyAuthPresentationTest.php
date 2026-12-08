<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VuexyAuthPresentationTest extends TestCase
{
    #[DataProvider('locales')]
    public function test_team_entry_uses_local_vuexy_assets_and_a_single_private_form(string $locale, string $direction): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'array');
        config()->set('session.http_only', true);
        $response = $this->get('/login?lang='.$locale)->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $html = $response->getContent();
        $response->assertSee('dir="'.$direction.'"', false)
            ->assertSee(trans('vuexy.welcome', [], $locale))
            ->assertSee('data-busy-form', false)->assertSee('data-submit-spinner', false)
            ->assertSee('data-password-toggle="password"', false)
            ->assertDontSee('OWN-DEMO')->assertDontSee('fonts.googleapis.com')
            ->assertDontSee('ui-reference/')->assertDontSee('readonly', false);
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query('//main//form[@method="post"]/input[@name="_token"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="account_code"][@autocomplete="username"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="password"][@type="password"][@autocomplete="current-password"]')->length);
        $this->assertSame(0, $xpath->query('//select[@name="role"] | //input[@name="role"]')->length);
        // The password-manager explanation is gone without leaving a dangling description; remembering the account stays.
        $this->assertSame(1, $xpath->query('//input[@name="remember"][@type="checkbox"]')->length);
        $this->assertSame(0, $xpath->query('//input[@name="password"][@aria-describedby]')->length);
        foreach ($xpath->query('//*[@aria-describedby]/@aria-describedby') as $described) {
            foreach (preg_split('/\s+/', trim($described->nodeValue)) as $id) {
                $this->assertSame(1, $xpath->query('//*[@id="'.$id.'"]')->length, $id);
            }
        }
        // Only the emblem is drawn for the brand mark; the full artwork with its lettering is not.
        $this->assertStringContainsString('brand/emblem.webp', file_get_contents(public_path('css/vuexy-auth.css')));
        $this->assertStringNotContainsString('brand/logo.webp', file_get_contents(public_path('css/vuexy-auth.css')));
        $this->assertSame(0, $xpath->query('//main//a[contains(@href,"staff/login") or contains(@href,"onboarding/login") or contains(@href,"register")]')->length);
        $this->assertSame(1, $xpath->query('//main//a[contains(@href,"/password/forgot")]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(@class,"authentication-inner")]/div[contains(@class,"authentication-bg")]/following-sibling::aside')->length);
        foreach ($xpath->query('//script[@src]/@src | //link[@rel="stylesheet"]/@href | //img/@src') as $url) {
            $assetPath = parse_url($url->nodeValue, PHP_URL_PATH);
            $this->assertFileExists(public_path(ltrim($assetPath, '/')));
            $this->assertContains(parse_url($url->nodeValue, PHP_URL_HOST), ['localhost', '127.0.0.1']);
        }
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_vendored_assets_match_the_recorded_purchased_source_and_font_copy(): void
    {
        $manifest = json_decode(file_get_contents(base_path('docs/00-context/VUEXY_ASSET_PROVENANCE.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['files'] as $asset => $fingerprint) {
            $this->assertSame($fingerprint['sha256'], hash_file('sha256', public_path('ui/vuexy/'.$asset)), $asset);
        }
        $this->assertSame(array_keys(require base_path('lang/ar/vuexy.php')), array_keys(require base_path('lang/en/vuexy.php')));
    }

    public static function locales(): array
    {
        return [['ar', 'rtl'], ['en', 'ltr']];
    }
}

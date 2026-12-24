<?php

namespace Tests\Feature;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class IdentityMailPresentationTest extends TestCase
{
    #[DataProvider('messages')]
    public function test_branded_mail_retains_plain_alternative_exact_link_and_inline_logo(string $locale, string $kind, string $translation): void
    {
        config()->set('mail.default', 'array');
        $link = in_array($kind, ['notice', 'change_notice'], true) ? null : 'https://crm.example.test/password/reset#token=SYNTHETIC_ONLY-abc_123';
        $plain = trans($translation, ['link' => $link], $locale);
        $sent = Mail::mailer('array')->send(['html' => 'mail.identity', 'raw' => $plain], [
            'emailLocale' => $locale, 'emailKind' => $kind, 'actionUrl' => $link,
        ], fn (Message $message) => $message->to('synthetic@example.test')->subject('Presentation test'));
        $this->assertNotNull($sent);
        $mime = $sent->getSymfonySentMessage()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $mime);
        $this->assertSame($plain, $mime->getTextBody());
        $html = $mime->getHtmlBody();
        $this->assertStringContainsString('lang="'.$locale.'" dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"', $html);
        $this->assertStringContainsString(trans('identity_mail.'.$kind.'.title', [], $locale), $html);
        $this->assertStringContainsString('src="cid:', $html);
        $this->assertCount(1, $mime->getAttachments());
        $this->assertSame('inline', $mime->getAttachments()[0]->getDisposition());
        $this->assertDoesNotMatchRegularExpression('/<(script|iframe|form)\b|https?:\/\/[^"\s]+\.(css|js|png|webp)/i', $html);
        if ($link === null) {
            $this->assertStringNotContainsString('href=', $html);
            $this->assertStringNotContainsString('#token=', $html);
        } else {
            $this->assertSame(2, substr_count($html, 'href="'.$link.'"'));
            $this->assertStringContainsString('15', $html);
        }
        // MIME generation, not delivery to a real inbox.
        $this->assertStringContainsString('multipart/alternative', $mime->toString());
    }

    public function test_mail_escapes_link_and_translated_text_in_html(): void
    {
        app('translator')->addLines(['identity_mail.verification.title' => '<script>synthetic</script>'], 'en');
        $link = 'https://crm.example.test/#token=synthetic" onmouseover="alert(1)';
        $sent = Mail::mailer('array')->send(['html' => 'mail.identity', 'raw' => 'Synthetic plain text'], [
            'emailLocale' => 'en', 'emailKind' => 'verification', 'actionUrl' => $link,
        ], fn (Message $message) => $message->to('synthetic@example.test'));
        $html = $sent->getSymfonySentMessage()->getOriginalMessage()->getHtmlBody();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;synthetic&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('" onmouseover="', $html);
        $this->assertStringContainsString(e($link), $html);
    }

    public static function messages(): array
    {
        $cases = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (['verification' => 'email_verification.message', 'reset' => 'password_recovery.message', 'notice' => 'password_recovery.notice_message', 'change_notice' => 'account_password.notice_message'] as $kind => $translation) {
                $cases[$locale.'-'.$kind] = [$locale, $kind, $translation];
            }
        }

        return $cases;
    }
}

<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ARGO-INCIDENT-TICKETS screens with synthetic data and no database, in Arabic and English: the menu and popup script for
 * the RESERVATIONS heads only, the Argo theme on Argo screens only, the list's orange overdue mark, honest mail outcomes
 * with retries only where they are safe, the compose form's fail-closed state, the settings form that never renders a
 * password, and the reminder dialog. Access and persistence are ArgoTicketsHttpTest's on MariaDB.
 */
class ArgoViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $role, string $code, string $locale, array $errors = []): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['id' => 7, 'display_name_ar' => 'رئيس الحجوزات', 'display_name_en' => 'Reservations head', 'account_code' => 'CR-000007'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x',
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ];
    }

    /** The current request as the router matched it, so routeIs() in the shell sees the real route name. */
    private function on(string $uri): void
    {
        $request = Request::create($uri, 'GET');
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);
    }

    private function ticket(array $values = []): object
    {
        return (object) ($values + [
            'id' => 5, 'reference' => 'ARG-ABCDEFGH', 'title' => 'تعطل شاشة الحجز', 'description' => "سطر أول\nسطر ثانٍ", 'status' => 'open', 'overdue' => false,
            'submitted_at' => '2026-12-01 07:00:00.000000', 'submitter_ar' => 'رئيس الحجوزات', 'submitter_en' => 'Reservations head', 'status_changed_at' => null,
            'changed_ar' => null, 'changed_en' => null, 'sender_user_id' => 7, 'sender_email' => 'head@caesar-road.com', 'recipients' => ['dev@argo.example'],
            'smtp' => 'accepted', 'smtp_error' => null, 'smtp_attempts' => 1, 'copy' => 'saved', 'copy_error' => null, 'copy_attempts' => 1,
            'attachments' => [(object) ['id' => 3, 'original_name' => 'screen.png', 'mime_type' => 'image/png', 'size_bytes' => 2048]],
            'mine' => true, 'can_resend' => false, 'can_save_copy' => false,
        ]);
    }

    #[DataProvider('locales')]
    public function test_only_the_reservations_head_gets_the_menu_and_the_theme_stays_on_argo_screens(string $locale): void
    {
        $this->on('/staff/argo');
        $html = view('argo.index', $this->shell('department_head', 'RESERVATIONS', $locale) + ['items' => new LengthAwarePaginator([], 0, 25)])->render();
        foreach (['workspace-theme-argo', 'data-argo-nav', 'css/argo.css', 'js/argo-reminder.js', 'name="argo-reminder"', e(__('argo.menu')), e(__('argo.settings_menu'))] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertMatchesRegularExpression('/<li class="menu-item active"><a class="menu-link" href="[^"]*staff\/argo\?lang='.$locale.'"[^>]*aria-current="page"/', $html);

        // Elsewhere in the CRM the head keeps the menu and the popup, never the theme.
        $this->on('/staff/announcements');
        $html = view('argo.forbidden', $this->shell('department_head', 'RESERVATIONS', $locale))->render();
        $this->assertStringContainsString('data-argo-nav', $html);
        $this->assertStringContainsString('js/argo-reminder.js', $html);
        $this->assertStringNotContainsString('workspace-theme-argo', $html);

        // Anyone else has no menu, no popup and no theme, even on an Argo address.
        $this->on('/staff/argo');
        foreach ([['employee', 'RESERVATIONS'], ['department_head', 'VISA'], ['department_head', 'FINANCE'], ['hr', 'HR']] as [$role, $code]) {
            $html = view('argo.forbidden', $this->shell($role, $code, $locale))->render();
            foreach (['data-argo-nav', 'css/argo.css', 'argo-reminder', 'workspace-theme-argo'] as $needle) {
                $this->assertStringNotContainsString($needle, $html, $role.' '.$code.' '.$needle);
            }
            $this->assertStringContainsString('data-argo-forbidden', $html);
        }
    }

    #[DataProvider('locales')]
    public function test_the_list_shows_the_columns_and_marks_only_overdue_follow_up_in_orange(string $locale): void
    {
        $this->on('/staff/argo');
        $items = new LengthAwarePaginator([
            $this->ticket(['reference' => 'ARG-OVERDUE2', 'status' => 'under_review', 'overdue' => true, 'smtp' => 'unknown']),
            $this->ticket(['reference' => 'ARG-RECENT22', 'overdue' => false, 'smtp' => 'failed']),
            $this->ticket(['reference' => 'ARG-CLOSED22', 'status' => 'closed', 'overdue' => false]),
        ], 3, 25);
        $html = view('argo.index', $this->shell('department_head', 'RESERVATIONS', $locale) + ['items' => $items])->render();
        foreach (['argo.reference', 'fields.title', 'argo.submitter', 'argo.submitted_at', 'argo.status'] as $key) {
            $this->assertStringContainsString(e(__(str_starts_with($key, 'argo.') ? $key : 'argo.'.$key)), $html, $key);
        }
        $this->assertSame(1, substr_count($html, 'data-argo-overdue'));
        $this->assertSame(1, substr_count($html, 'argo-overdue-row'));
        $this->assertStringContainsString('2026-12-01 10:00', $html, 'Damascus time.');
        $this->assertStringContainsString('data-argo-smtp="unknown">'.e(__('argo.smtp.unknown')), $html);
        foreach (['under_review', 'open', 'closed'] as $status) {
            $this->assertStringContainsString('data-argo-status="'.$status.'">'.e(__('argo.statuses.'.$status)), $html);
        }
    }

    #[DataProvider('locales')]
    public function test_mail_outcomes_are_honest_and_retries_appear_only_where_safe(string $locale): void
    {
        $this->on('/staff/argo/ARG-ABCDEFGH');
        $shell = $this->shell('department_head', 'RESERVATIONS', $locale);
        $cases = [
            'accepted and saved' => [[], false, false, false],
            'certain failure' => [['smtp' => 'failed', 'smtp_error' => 'smtp_rejected', 'copy' => null, 'can_resend' => true], true, false, false],
            'uncertain' => [['smtp' => 'unknown', 'smtp_error' => 'smtp_outcome_unknown', 'copy' => null], false, false, false],
            'accepted, copy failed' => [['copy' => 'failed', 'copy_error' => 'append_refused', 'can_save_copy' => true], false, true, false],
            'another head' => [['smtp' => 'failed', 'smtp_error' => 'smtp_rejected', 'copy' => null, 'mine' => false], false, false, true],
        ];
        foreach ($cases as $case => [$values, $resend, $copy, $onlySender]) {
            $ticket = $this->ticket($values);
            $html = view('argo.show', $shell + ['ticket' => $ticket])->render();
            $this->assertSame($resend, str_contains($html, 'data-argo-resend'), $case);
            $this->assertSame($copy, str_contains($html, 'data-argo-save-copy'), $case);
            $this->assertSame($onlySender, str_contains($html, 'data-argo-only-sender'), $case);
            $this->assertStringContainsString('data-argo-outcome="smtp" data-state="'.$ticket->smtp.'"', $html, $case);
            $this->assertStringContainsString('data-argo-outcome="copy" data-state="'.($ticket->copy ?? 'none').'"', $html, $case);
        }
        $html = view('argo.show', $shell + ['ticket' => $this->ticket(['smtp' => 'unknown', 'smtp_error' => 'smtp_outcome_unknown', 'copy' => null])])->render();
        $this->assertStringContainsString(e(__('argo.smtp_help.unknown')), $html);
        $this->assertStringContainsString(e(__('argo.errors.smtp_outcome_unknown')), $html);
        $html = view('argo.show', $shell + ['ticket' => $this->ticket()])->render();
        $this->assertStringContainsString('staff/argo/ARG-ABCDEFGH/files/3', $html);
        $this->assertStringContainsString(e(__('argo.copy.saved')), $html);
        $this->assertStringContainsString('head@caesar-road.com', $html);
        $this->assertStringContainsString('dev@argo.example', $html);
    }

    #[DataProvider('locales')]
    public function test_the_compose_form_fails_closed_until_ready(string $locale): void
    {
        $this->on('/staff/argo/create');
        $shell = $this->shell('department_head', 'RESERVATIONS', $locale);
        $mailbox = ['enabled' => true, 'identity' => 'head@caesar-road.com', 'corporate' => true, 'linked' => null, 'connected_at' => null, 'usable' => false];
        $html = view('argo.create', $shell + ['idempotencyKey' => str_repeat('a', 32), 'readiness' => ['ready' => false, 'reasons' => ['mailbox_missing', 'no_recipients'],
            'recipients' => [], 'mailbox' => $mailbox]])->render();
        $this->assertStringContainsString('data-argo-reason="mailbox_missing"', $html);
        $this->assertStringContainsString('data-argo-reason="no_recipients"', $html);
        $this->assertMatchesRegularExpression('/<button class="btn btn-primary" type="submit" disabled/', $html);
        $this->assertStringNotContainsString('data-argo-send-note', $html);

        $html = view('argo.create', $shell + ['idempotencyKey' => str_repeat('a', 32), 'readiness' => ['ready' => true, 'reasons' => [],
            'recipients' => ['dev@argo.example', 'qa@argo.example'], 'mailbox' => ['usable' => true, 'linked' => 'head@caesar-road.com'] + $mailbox]])->render();
        $this->assertStringContainsString('data-argo-send-note', $html);
        $this->assertStringContainsString('head@caesar-road.com', $html);
        $this->assertStringContainsString('dev@argo.example, qa@argo.example', $html);
        $this->assertStringContainsString('name="attachments[]" multiple', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('value="'.str_repeat('a', 32).'"', $html);
    }

    #[DataProvider('locales')]
    public function test_the_settings_never_render_a_password_and_the_username_is_the_verified_email(string $locale): void
    {
        $this->on('/staff/argo/settings');
        $html = view('argo.settings', $this->shell('department_head', 'RESERVATIONS', $locale, ['mailbox' => [__('argo.mailbox.check_failed.imap_login_failed')]]) + [
            'open' => [(object) ['id' => 4, 'email_address' => 'dev@argo.example', 'effective_from' => '2026-12-01 07:00:00.000000', 'created_name_ar' => 'رئيس', 'created_name_en' => 'Head']],
            'history' => new LengthAwarePaginator([], 0, 25), 'perPage' => 25, 'keys' => ['add' => str_repeat('b', 32), 'end' => str_repeat('c', 32)],
            'mailbox' => ['enabled' => true, 'identity' => 'head@caesar-road.com', 'corporate' => true, 'linked' => 'head@caesar-road.com',
                'connected_at' => '2026-12-01 07:00:00.000000', 'usable' => true],
        ])->render();
        $this->assertMatchesRegularExpression('/<input class="form-control\s*" id="argo-mailbox-password" name="mailbox_password" type="password" required/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="mailbox_password"[^>]*value=/', $html);
        $this->assertMatchesRegularExpression('/id="argo-mailbox-username" type="text" value="head@caesar-road.com" readonly/', $html);
        $this->assertStringContainsString('data-argo-mailbox="usable"', $html);
        $this->assertStringContainsString('data-argo-recipient="dev@argo.example"', $html);
        $this->assertStringContainsString('mail.caesar-road.com', $html);
        $this->assertStringNotContainsString('finance', strtolower(implode(' ', array_filter(explode('"', $html), fn (string $part): bool => str_contains($part, 'staff/argo/recipients')))));
    }

    #[DataProvider('locales')]
    public function test_the_reminder_dialog_links_each_ticket_and_counts_the_rest(string $locale): void
    {
        app()->setLocale($locale);
        $tickets = [(object) ['reference' => 'ARG-OVERDUE2', 'title' => 'تعطل', 'status' => 'open', 'submitted_at' => '2026-12-01 07:00:00.000000']];
        $html = view('argo._reminder', ['locale' => $locale, 'reminder' => ['date' => '2026-12-02', 'count' => 3, 'tickets' => $tickets]])->render();
        $this->assertStringContainsString('<dialog class="argo-reminder"', $html);
        $this->assertStringContainsString('aria-labelledby="argo-reminder-title"', $html);
        $this->assertStringContainsString('staff/argo/ARG-OVERDUE2?lang='.$locale, $html);
        $this->assertStringContainsString(e(__('argo.reminder.more', ['count' => 2])), $html);
        $this->assertStringContainsString('data-argo-reminder-close', $html);
    }

    public function test_the_theme_is_scoped_respects_reduced_motion_and_keeps_orange_for_overdue_only(): void
    {
        $css = (string) file_get_contents(public_path('css/argo.css'));
        foreach (['#1e78d2', '#65a3e0', '#92bde9', '#f3f6f8'] as $colour) {
            $this->assertStringContainsStringIgnoringCase($colour, $css, $colour);
        }
        $this->assertStringContainsString('prefers-reduced-motion:reduce', $css);
        $rules = preg_split('/}/', (string) preg_replace('~/\*.*?\*/~s', '', $css));
        foreach ($rules as $rule) {
            if (! str_contains($rule, '{')) {
                continue;
            }
            $rule = (string) preg_replace('/\A\s*@media\([^)]*\)\{/', '', $rule);
            $selector = trim((string) strstr($rule, '{', true));
            if (str_starts_with($selector, '@keyframes') || in_array($selector, ['from', 'to'], true) || $selector === '') {
                continue;
            }
            // Every rule is either scoped to the Argo theme or to an Argo-only element.
            $this->assertMatchesRegularExpression('/workspace-theme-argo|\.argo-/', $selector, $selector);
            if (preg_match('/#(f08c2e|f5a35c|fff1e6|8f3b00)/i', $rule) === 1) {
                $this->assertMatchesRegularExpression('/argo-overdue|argo-reminder-head/', $selector, 'Orange only marks overdue follow-up: '.$selector);
            }
        }
        // The shared CRM sheet is unchanged in palette.
        $this->assertStringContainsString('--bs-primary:#a98243', (string) file_get_contents(public_path('css/vuexy-workspace.css')));
    }
}

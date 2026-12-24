<?php

namespace Tests\Unit;

use App\ArgoWorkspace\Reach;
use App\Http\Controllers\OwnerController;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** CRM-PASSWORD-24 screens without a database: the menu entry for every role and in Argo, the notice before saving and the form. */
class OwnPasswordViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    public static function accounts(): array
    {
        $cases = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (['owner', 'employee', 'department_head', 'hr'] as $role) {
                $cases[$locale.'-'.$role] = [$locale, $role];
            }
        }

        return $cases;
    }

    private function open(string $locale, string $uri): void
    {
        app()->setLocale($locale);
        $request = Request::create($uri, 'GET');
        $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);
    }

    private function account(): object
    {
        return (object) ['id' => 7, 'display_name_ar' => 'نور', 'display_name_en' => 'Nour', 'account_code' => 'CR-000007'];
    }

    private function page(string $locale, string $role, array $errors = []): DOMXPath
    {
        $space = $role === 'owner' ? 'owner' : 'staff';
        $this->open($locale, route($space.'.password', ['lang' => $locale]));
        $data = $space === 'owner'
            ? OwnerController::presentation($locale, $this->account(), 'password') + ['pageTitle' => __('account_password.title')]
            : ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogTitle' => __('account_password.title'), 'user' => $this->account(), 'role' => $role,
                'department' => (object) ['code' => $role === 'hr' ? 'HR' : 'FINANCE', 'status' => 'active', 'name_ar' => 'قسم', 'name_en' => 'Department']];

        return $this->xpath(view($space.'.password', $data + ['errors' => (new ViewErrorBag)->put('default', new MessageBag($errors))])->render());
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }

    #[DataProvider('accounts')]
    public function test_every_role_gets_the_menu_entry_the_notice_and_an_accessible_form(string $locale, string $role): void
    {
        $xpath = $this->page($locale, $role);
        $space = $role === 'owner' ? 'owner' : 'staff';
        $this->assertSame(1, $xpath->query('//html[@lang="'.$locale.'"][@dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"]')->length);
        $this->assertSame(1, $xpath->query('//details[@class="workspace-account"]//a[@href="'.route($space.'.password', ['lang' => $locale]).'"][@aria-current="page"]')->length);
        $form = $xpath->query('//main//form[@data-own-password-form][@method="post"][@action="'.route($space.'.password.update', ['lang' => $locale]).'"]');
        $this->assertSame(1, $form->length);
        $this->assertSame(1, $xpath->query('.//input[@name="_token"]', $form->item(0))->length);
        // The notice stands before the form and names the other devices; nothing in the form can opt out of it.
        $notice = $xpath->query('//*[@data-password-sessions-notice][following-sibling::form[@data-own-password-form]]');
        $this->assertSame(1, $notice->length);
        $this->assertStringContainsString(__('account_password.sessions_warning'), $notice->item(0)->textContent);
        $this->assertSame(0, $xpath->query('.//input[@type="checkbox" or @type="radio"] | .//select', $form->item(0))->length);
        $names = array_map(fn ($input) => $input->getAttribute('name'), iterator_to_array($xpath->query('.//input[@type="password"]', $form->item(0))));
        $this->assertSame(['current_password', 'password', 'password_confirmation'], $names);
        foreach ($names as $name) {
            $input = $xpath->query('//input[@id="'.$name.'"]')->item(0);
            $this->assertFalse($input->hasAttribute('value'));
            $this->assertSame($name === 'current_password' ? 'current-password' : 'new-password', $input->getAttribute('autocomplete'));
            $this->assertSame(1, $xpath->query('//label[@for="'.$name.'"]')->length);
            // Hidden without JavaScript, so a dead button never shows.
            $this->assertSame(1, $xpath->query('//button[@type="button"][@data-password-toggle="'.$name.'"][@aria-pressed="false"][@aria-label][@hidden]')->length);
        }
        $this->assertSame(1, $xpath->query('//script[contains(@src, "js/reference-navigation.js")]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-error-summary]')->length);
    }

    #[DataProvider('locales')]
    public function test_errors_are_summarised_once_and_linked_to_their_field(string $locale): void
    {
        foreach (['owner', 'employee'] as $role) {
            $xpath = $this->page($locale, $role, ['password' => ['Synthetic problem']]);
            $this->assertSame(1, $xpath->query('//*[@data-error-summary][@role="alert"]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-error-summary]//a[@href="#password"]')->length);
            $this->assertSame(1, $xpath->query('//input[@id="password"][@aria-invalid="true"][@aria-describedby="password-help password-error"]')->length);
            $this->assertSame('Synthetic problem', $xpath->query('//*[@id="password-error"]')->item(0)->textContent);
            $this->assertSame(0, $xpath->query('//input[@id="current_password"][@aria-invalid]')->length);
        }
    }

    #[DataProvider('locales')]
    public function test_the_argo_space_menu_offers_the_same_page_without_an_argo_permission(string $locale): void
    {
        foreach (['owner' => Reach::owner(7), 'staff' => Reach::staff(7, [])] as $space => $reach) {
            $this->open($locale, route($space.'.argo-space', ['lang' => $locale]));
            $xpath = $this->xpath(view('argo-space.layout', [
                'workspaceRole' => $space, 'workspaceUser' => $this->account(), 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'reach' => $reach, 'languageUrl' => '/x', 'errors' => new ViewErrorBag,
            ])->render());
            $this->assertSame(1, $xpath->query('//details[@class="workspace-account"]//a[@href="'.route($space.'.password', ['lang' => $locale]).'"][not(@aria-current)]')->length);
        }
    }

    public function test_both_languages_define_the_same_texts(): void
    {
        foreach (['account_password', 'identity_mail'] as $file) {
            $this->assertSame(array_keys(require lang_path('en/'.$file.'.php')), array_keys(require lang_path('ar/'.$file.'.php')));
        }
    }

    public function test_guests_never_reach_the_page_or_the_command(): void
    {
        foreach (['owner', 'staff'] as $space) {
            foreach (['password', 'password.update'] as $name) {
                $route = app('router')->getRoutes()->getByName($space.'.'.$name);
                $this->assertContains('App\\Http\\Middleware\\Ensure'.ucfirst($space).'Session', $route->gatherMiddleware());
                $this->assertContains('web', $route->gatherMiddleware());
            }
        }
    }
}

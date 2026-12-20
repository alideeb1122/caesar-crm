<?php

namespace Tests\Unit;

use App\ArgoWorkspace\AccessUndo;
use App\ArgoWorkspace\ArgoPermissions;
use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * ARGO-SPACE-1 catalog rules without a database: no Owner power anywhere, valid templates, dependency, exclusivity and
 * conflict rules, effective permissions, Arabic/English labels, the permission grid and the undo offer. Persistence,
 * authorization and the WorkspaceAccess contract are ArgoWorkspaceAccessTest's on MariaDB.
 */
class ArgoWorkspacePermissionsTest extends TestCase
{
    public function test_owner_powers_are_never_part_of_the_catalog_or_a_template(): void
    {
        foreach (ArgoPermissions::OWNER_ONLY as $power) {
            $this->assertNotContains($power, ArgoPermissions::all());
            foreach (ArgoPermissions::TEMPLATES as $template) {
                $this->assertNotContains($power, [...$template['base'], ...$template['optional']]);
            }
            $this->assertSame([['argo_workspace.rules.owner_only', []]], ArgoPermissions::problems([$power]));
            $this->assertSame(['see'], ArgoPermissions::effective(['see'], [$power], []), 'an allow can never add an Owner power');
        }
        $this->assertSame(count(ArgoPermissions::all()), count(array_unique(ArgoPermissions::all())));
    }

    public function test_every_template_is_valid_with_and_without_its_optional_permissions(): void
    {
        $this->assertCount(13, ArgoPermissions::TEMPLATES);
        foreach (ArgoPermissions::TEMPLATES as $key => $template) {
            $this->assertContains($template['scope'], ArgoPermissions::SCOPES, $key);
            $this->assertNotSame([], $template['base'], $key);
            $this->assertSame([], array_diff([...$template['base'], ...$template['optional']], ArgoPermissions::all()), $key);
            $this->assertSame([], array_intersect($template['base'], $template['optional']), $key);
            $this->assertSame([], ArgoPermissions::problems($template['base']), $key);
            $this->assertSame([], ArgoPermissions::problems([...$template['base'], ...$template['optional']]), $key);
        }
    }

    public function test_dependency_exclusive_and_conflict_rules(): void
    {
        $this->assertSame([['argo_workspace.rules.requires', ['permission' => 'metrics', 'needed' => 'money']]], ArgoPermissions::problems(['metrics']));
        $this->assertSame([], ArgoPermissions::problems(['metrics', 'money']));
        $this->assertSame([['argo_workspace.rules.requires', ['permission' => 'approve', 'needed' => 'finance']]], ArgoPermissions::problems(['approve']));
        $this->assertSame([['argo_workspace.rules.exclusive', ['permission' => 'tech']]], ArgoPermissions::problems(['tech', 'see']));
        $this->assertSame([], ArgoPermissions::problems(['tech']));
        $this->assertSame([['argo_workspace.rules.conflict', ['permission' => 'request', 'other' => 'approve']]], ArgoPermissions::problems(['request', 'finance', 'approve']));
        $this->assertSame([['argo_workspace.rules.unknown', []]], ArgoPermissions::problems(['delete_everything']));
        $this->assertSame([['argo_workspace.rules.unknown', []]], ArgoPermissions::problems([['see']]));
    }

    public function test_effective_permissions_are_role_plus_allow_minus_deny_in_catalog_order(): void
    {
        $this->assertSame(['see', 'add', 'export', 'report'], ArgoPermissions::effective(['report', 'add', 'see', 'edit'], ['export', 'unknown'], ['edit']));
        $this->assertSame(['see'], ArgoPermissions::effective(['see'], [], ['add']));
        $this->assertSame([], ArgoPermissions::effective(['see'], [], ['see']));
        $this->assertSame(['schema', 'see', 'finance'], ArgoPermissions::ordered(['finance', 'see', 'schema', 'see']));
    }

    public function test_arabic_and_english_labels_cover_the_catalog_and_match(): void
    {
        $ar = require lang_path('ar/argo_workspace.php');
        $en = require lang_path('en/argo_workspace.php');
        $this->assertSame(array_keys(Arr::dot($ar)), array_keys(Arr::dot($en)));
        foreach ([...ArgoPermissions::all(), ...ArgoPermissions::OWNER_ONLY] as $key) {
            $this->assertArrayHasKey($key, $ar['permissions']);
        }
        $this->assertSame(array_keys(ArgoPermissions::TEMPLATES), array_keys($ar['templates']));
        $this->assertSame(array_keys(ArgoPermissions::GROUPS), array_keys($ar['groups']));
        $this->assertSame(ArgoPermissions::SCOPES, array_keys($ar['scopes']));
    }

    public function test_the_permission_grid_offers_catalog_keys_only(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $html = view('argo-workspace.owner._permissions', ['name' => 'allow', 'checked' => ['see']])->render();
            $this->assertSame(count(ArgoPermissions::all()), substr_count($html, 'name="allow[]"'));
            $this->assertStringNotContainsString('value="access"', $html);
            $this->assertStringContainsString('value="see" id="allow-see" checked', $html);
            $this->assertStringContainsString(__('argo_workspace.groups.finance'), $html);

            $limited = view('argo-workspace.owner._permissions', ['name' => 'deny', 'checked' => [], 'only' => ['see', 'add']])->render();
            $this->assertSame(2, substr_count($limited, 'name="deny[]"'));

            // ARGO-CLOSE-20: groups fold with a selected count, a group with a selection opens, sensitive keys are marked, no select-all.
            $this->assertSame(count(ArgoPermissions::GROUPS), substr_count($html, 'data-argo-group'));
            $this->assertSame(1, preg_match_all('/data-argo-group\s+open/', $html), 'only the group holding "see"');
            $this->assertStringContainsString(__('argo_workspace.roles.selected', ['selected' => '<span data-argo-count>1</span>', 'total' => count(ArgoPermissions::GROUPS['sales'])]), $html);
            $this->assertSame(count(ArgoPermissions::SENSITIVE), substr_count($html, e(__('argo_workspace.roles.sensitive'))));
            $this->assertStringContainsString('data-argo-permission-search="allow" hidden', $html);
            $this->assertDoesNotMatchRegularExpression('/select[-_ ]?all|تحديد الكل/i', $html);
        }
    }

    public function test_only_the_latest_change_of_a_subject_is_offered_for_undo(): void
    {
        $change = fn (int $id, string $action = 'updated', ?int $undoneBy = null): object => (object) ['id' => $id, 'subject_type' => 'grant', 'subject_id' => 4,
            'action' => $action, 'undone_by_change_id' => $undoneBy];
        $latest = ['grant:4' => 9];
        $this->assertTrue(AccessUndo::offered($change(9), $latest));
        $this->assertFalse(AccessUndo::offered($change(8), $latest));
        $this->assertFalse(AccessUndo::offered($change(9, 'undone'), $latest));
        $this->assertFalse(AccessUndo::offered($change(9, 'updated', 10), $latest));
    }
}

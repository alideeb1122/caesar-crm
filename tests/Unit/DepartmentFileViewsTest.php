<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * FIN-WORKSPACE synthetic Blade rendering of the administrative file screens: own-folder forms, the head's read-only view,
 * downloads only for clean versions and the Owner's grouped read-only pages. Authorization is proven in DepartmentFilesHttpTest.
 */
class DepartmentFileViewsTest extends TestCase
{
    private function shell(string $role, int $viewerId): array
    {
        app()->setLocale('ar');

        return [
            'user' => (object) ['display_name_ar' => 'مالية', 'display_name_en' => 'Finance', 'account_code' => 'S-000400'],
            'department' => (object) ['code' => 'FINANCE', 'status' => 'active', 'name_ar' => 'المالية', 'name_en' => 'Finance'],
            'role' => $role, 'locale' => 'ar', 'direction' => 'rtl', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag,
            'viewer' => (object) ['id' => $viewerId, 'role' => $role, 'role_id' => 1, 'department_id' => 9],
        ];
    }

    private function folders(): Collection
    {
        return collect([
            (object) ['id' => 1, 'parent_id' => null, 'name' => 'تقارير <b>شهرية</b>', 'owner_user_id' => 5, 'owner_name_ar' => 'أحمد', 'owner_name_en' => 'Ahmad'],
            (object) ['id' => 2, 'parent_id' => 1, 'name' => 'نوفمبر', 'owner_user_id' => 5, 'owner_name_ar' => 'أحمد', 'owner_name_en' => 'Ahmad'],
            (object) ['id' => 3, 'parent_id' => null, 'name' => 'مجلد سارة', 'owner_user_id' => 6, 'owner_name_ar' => 'سارة', 'owner_name_en' => 'Sara'],
        ]);
    }

    private function fileRow(array $overrides = []): object
    {
        return (object) array_replace(['id' => 40, 'department_id' => 9, 'owner_user_id' => 5, 'folder_id' => 2, 'title' => 'كشف <i>الصندوق</i>', 'creator_role_key' => 'employee',
            'created_at' => '2026-11-19 08:00:00.000000', 'updated_at' => '2026-11-19 09:00:00.000000', 'current_version_id' => 71, 'owner_name_ar' => 'أحمد', 'owner_name_en' => 'Ahmad',
            'folder_name' => 'نوفمبر', 'current_version_number' => 1, 'current_mime_type' => 'application/pdf', 'latest_version_number' => 2, 'pending_versions' => 1,
            'department_name_ar' => 'المالية', 'department_name_en' => 'Finance'], $overrides);
    }

    private function versions(): array
    {
        return [
            (object) ['id' => 72, 'department_file_id' => 40, 'version_number' => 2, 'source' => 'upload', 'original_name' => 'v2.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 2048,
                'scan_status' => 'pending_scan', 'scanned_at' => null, 'created_at' => '2026-11-19 09:00:00', 'created_by_user_id' => 5, 'creator_name_ar' => 'أحمد', 'creator_name_en' => 'Ahmad'],
            (object) ['id' => 71, 'department_file_id' => 40, 'version_number' => 1, 'source' => 'upload', 'original_name' => 'v1.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1024,
                'scan_status' => 'available', 'scanned_at' => '2026-11-19 08:05:00', 'created_at' => '2026-11-19 08:00:00', 'created_by_user_id' => 5, 'creator_name_ar' => 'أحمد', 'creator_name_en' => 'Ahmad'],
        ];
    }

    public function test_employee_workspace_offers_only_own_folders_and_head_sees_team_owners_without_upload_targets_of_others(): void
    {
        $page = fn (string $role, int $viewer): string => view('finance.files.index', $this->shell($role, $viewer) + [
            'folders' => $this->folders(), 'current' => null, 'editorEnabled' => false, 'missing' => false,
            'files' => new LengthAwarePaginator([$this->fileRow()], 1, 25, 1, ['path' => '/staff/finance/files']),
        ])->render();
        $employee = $page('employee', 5);
        $this->assertStringNotContainsString('<b>شهرية</b>', $employee);
        $this->assertStringContainsString('<option value="2" >'.e('تقارير <b>شهرية</b> / نوفمبر').'</option>', $employee);
        $this->assertStringNotContainsString('<option value="3"', $employee, 'Another member\'s folder is never an upload target.');
        $this->assertStringContainsString('enctype="multipart/form-data"', $employee);
        $this->assertStringNotContainsString(route('staff.finance-files.blank'), $employee, 'No blank document without the editor.');
        $this->assertStringContainsString(route('staff.finance-files.index', ['lang' => 'ar']), $employee);
        $this->assertStringContainsString(e(__('department_files.states.available')), $employee);

        $head = $page('department_head', 99);
        $this->assertStringContainsString('— سارة', $head);
        $this->assertStringNotContainsString('name="folder_id"', $head, 'A head without folders of their own has no upload target.');
        $this->assertStringContainsString(e(__('department_files.help_head')), $head);
    }

    public function test_head_detail_is_read_only_and_only_clean_versions_link_to_a_download(): void
    {
        $html = view('finance.files.show', $this->shell('department_head', 99) + [
            'file' => $this->fileRow(), 'versions' => $this->versions(), 'canChange' => false, 'canEdit' => false,
        ])->render();
        $this->assertStringContainsString(e(__('department_files.read_only')), $html);
        $this->assertStringContainsString(route('staff.finance-files.download', ['id' => 40, 'version' => 71, 'lang' => 'ar']), $html);
        $this->assertStringNotContainsString('/versions/72', $html, 'A pending version has no download link.');
        $this->assertStringNotContainsString('action="'.route('staff.finance-files.versions.store', ['id' => 40]).'"', $html);
        $this->assertStringNotContainsString('/edit', $html);
        $this->assertStringContainsString(e(__('department_files.pending_note')), $html);
    }

    public function test_owner_pages_group_by_department_and_show_versions_and_audit_read_only(): void
    {
        app()->setLocale('en');
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'O-1'];
        $shell = OwnerController::presentation('en', $owner, 'files') + ['errors' => new ViewErrorBag, 'pageTitle' => 'x', 'languageUrl' => '/x'];
        $index = view('owner.department-files', $shell + ['files' => new LengthAwarePaginator([$this->fileRow(), $this->fileRow(['id' => 41, 'department_id' => 3,
            'department_name_en' => 'Reservations'])], 2, 25, 1, ['path' => '/owner/department-files'])])->render();
        $this->assertSame(2, substr_count($index, '<h2 class="h5 mb-0"><i class="ti tabler-folder"'));
        $this->assertStringContainsString('Reservations', $index);
        $this->assertStringContainsString(route('owner.department-files.show', ['id' => 41, 'lang' => 'en']), $index);
        $this->assertStringContainsString('href="'.route('owner.department-files.index', ['lang' => 'en']).'"', $index, 'The Owner files entry opens the real page.');
        $detail = view('owner.department-file-show', $shell + ['file' => $this->fileRow(), 'versions' => $this->versions(), 'audit' => collect([
            (object) ['id' => 1, 'event_type' => 'department_file.version_scanned', 'occurred_at' => '2026-11-19 08:05:00', 'after_json' => '{"version":1,"result":"available"}', 'actor_name_ar' => null, 'actor_name_en' => null],
            (object) ['id' => 2, 'event_type' => 'department_file.created', 'occurred_at' => '2026-11-19 08:00:00', 'after_json' => '{}', 'actor_name_ar' => 'أحمد', 'actor_name_en' => 'Ahmad'],
        ])])->render();
        foreach ([__('department_files.audit_events.department_file.version_scanned'), __('department_files.system'), 'Ahmad', route('owner.department-files.download', ['id' => 40, 'version' => 71, 'lang' => 'en'])] as $expected) {
            $this->assertStringContainsString(e($expected), $detail);
        }
        $this->assertStringNotContainsString('enctype="multipart/form-data"', $index.$detail);
        $this->assertStringNotContainsString('/staff/finance/files', $index.$detail);
    }
}

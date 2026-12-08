<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * FIN-WORKSPACE synthetic Blade rendering of the administrative file screens: own-folder forms, the head's read-only view,
 * downloads only for usable versions, the Staging unscanned labels (D-282), the editor's last-save notice and the Owner's
 * grouped read-only pages with department and creator filters. Authorization is proven in DepartmentFilesHttpTest.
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
            'folder_name' => 'نوفمبر', 'current_version_number' => 1, 'current_mime_type' => 'application/pdf', 'latest_version_number' => 2, 'usable_version_number' => 1,
            'pending_versions' => 1, 'state' => 'available', 'department_name_ar' => 'المالية', 'department_name_en' => 'Finance'], $overrides);
    }

    private function version(int $id, int $number, string $state, array $overrides = []): object
    {
        return (object) array_replace(['id' => $id, 'department_file_id' => 40, 'version_number' => $number, 'source' => 'upload', 'original_name' => "v$number.pdf",
            'mime_type' => 'application/pdf', 'size_bytes' => 1024 * $number, 'scan_status' => $state === 'unscanned' ? 'pending_scan' : $state,
            'scanned_at' => in_array($state, ['available', 'rejected'], true) ? '2026-11-19 08:05:00' : null, 'unscanned_at' => $state === 'unscanned' ? '2026-11-19 09:00:00' : null,
            'created_at' => '2026-11-19 0'.(7 + $number).':00:00', 'created_by_user_id' => 5, 'creator_name_ar' => 'أحمد', 'creator_name_en' => 'Ahmad', 'state' => $state], $overrides);
    }

    private function versions(): array
    {
        return [$this->version(72, 2, 'pending_scan'), $this->version(71, 1, 'available')];
    }

    private function detail(string $role, int $viewer, array $data): string
    {
        return view('finance.files.show', $data + $this->shell($role, $viewer) + ['file' => $this->fileRow(), 'versions' => $this->versions(), 'canChange' => false, 'canEdit' => false,
            'latest' => $this->versions()[0], 'lastEditFailure' => null, 'unscannedMode' => false, 'editorWaiting' => false])->render();
    }

    public function test_employee_workspace_offers_only_own_folders_and_head_sees_team_owners_without_upload_targets_of_others(): void
    {
        $page = fn (string $role, int $viewer, bool $unscanned = false): string => view('finance.files.index', $this->shell($role, $viewer) + [
            'folders' => $this->folders(), 'current' => null, 'editorEnabled' => false, 'missing' => false, 'unscannedMode' => $unscanned,
            'files' => new LengthAwarePaginator([$this->fileRow()], 1, 25, 1, ['path' => '/staff/files']),
        ])->render();
        $employee = $page('employee', 5);
        $this->assertStringNotContainsString('<b>شهرية</b>', $employee);
        $this->assertStringContainsString('<option value="2" >'.e('تقارير <b>شهرية</b> / نوفمبر').'</option>', $employee);
        $this->assertStringNotContainsString('<option value="3"', $employee, 'Another member\'s folder is never an upload target.');
        $this->assertStringContainsString('enctype="multipart/form-data"', $employee);
        $this->assertStringNotContainsString(route('staff.department-files.blank'), $employee, 'No blank document without the editor.');
        $this->assertStringContainsString(route('staff.department-files.index', ['lang' => 'ar']), $employee);
        $this->assertStringContainsString(e(__('department_files.states.available')), $employee);
        $this->assertStringContainsString(e(__('department_files.scan_note')), $employee);
        $this->assertStringNotContainsString(e(__('department_files.unscanned_note')), $employee, 'The default screen never claims the Staging mode.');

        $head = $page('department_head', 99);
        $this->assertStringContainsString('— أ. سارة', $head, 'The Arabic screen shows the honorific with the account name.');
        $this->assertStringNotContainsString('name="folder_id"', $head, 'A head without folders of their own has no upload target.');
        $this->assertStringContainsString(e(__('department_files.help_head', ['department' => 'المالية'])), $head);

        $staging = $page('employee', 5, true);
        $this->assertStringContainsString(e(__('department_files.unscanned_note')), $staging);
        $this->assertStringNotContainsString(e(__('department_files.scan_note')), $staging);
    }

    public function test_head_detail_is_read_only_and_only_clean_versions_link_to_a_download(): void
    {
        $html = $this->detail('department_head', 99, []);
        $this->assertStringContainsString(e(__('department_files.read_only')), $html);
        $this->assertStringContainsString(route('staff.department-files.download', ['id' => 40, 'version' => 71, 'lang' => 'ar']), $html);
        $this->assertStringNotContainsString('/versions/72', $html, 'A pending version has no download link.');
        $this->assertStringNotContainsString('action="'.route('staff.department-files.versions.store', ['id' => 40]).'"', $html);
        $this->assertStringNotContainsString('/edit', $html);
        $this->assertStringContainsString(e(__('department_files.pending_note')), $html);
    }

    public function test_unscanned_versions_are_labelled_and_linked_while_pending_and_rejected_ones_stay_closed(): void
    {
        $versions = [$this->version(74, 4, 'unscanned'), $this->version(73, 3, 'rejected'), $this->version(72, 2, 'pending_scan'), $this->version(71, 1, 'available')];
        $html = $this->detail('employee', 5, ['file' => $this->fileRow(['state' => 'unscanned', 'usable_version_number' => 4, 'latest_version_number' => 4]),
            'versions' => $versions, 'latest' => $versions[0], 'canChange' => true, 'canEdit' => false, 'unscannedMode' => true]);
        $this->assertStringContainsString(route('staff.department-files.download', ['id' => 40, 'version' => 74, 'lang' => 'ar']), $html);
        $this->assertStringContainsString(e(__('department_files.unscanned_label')), $html);
        $this->assertStringContainsString(e(__('department_files.states.unscanned')), $html);
        $this->assertStringContainsString(e(__('department_files.unscanned_download')), $html);
        $this->assertStringContainsString(e(__('department_files.unscanned_note')), $html);
        $this->assertStringContainsString(route('staff.department-files.download', ['id' => 40, 'version' => 71, 'lang' => 'ar']), $html, 'Earlier clean versions stay downloadable.');
        foreach ([73, 72] as $closed) {
            $this->assertStringNotContainsString("/versions/$closed", $html, 'A rejected or waiting version is never linked.');
        }
        $this->assertSame(1, substr_count($html, e(__('department_files.states.rejected'))));
        $this->assertSame(1, substr_count($html, 'btn-outline-warning'), 'Only the unscanned version carries the unscanned download.');
    }

    public function test_creator_detail_names_editor_state_and_last_failed_save(): void
    {
        $failure = (object) ['state' => 'failed', 'safe_error_code' => 'editor_conflict', 'closed_at' => '2026-11-19 10:00:00'];
        $editable = $this->detail('employee', 5, ['canChange' => true, 'canEdit' => true, 'lastEditFailure' => $failure]);
        $this->assertStringContainsString(route('staff.department-files.edit', ['id' => 40, 'lang' => 'ar']), $editable);
        $this->assertStringContainsString(e(__('department_files.editor_failures.editor_conflict')), $editable);
        $this->assertStringContainsString('action="'.route('staff.department-files.versions.store', ['id' => 40]).'"', $editable);

        $waiting = $this->detail('employee', 5, ['canChange' => true, 'canEdit' => false, 'editorWaiting' => true]);
        $this->assertStringNotContainsString(route('staff.department-files.edit', ['id' => 40, 'lang' => 'ar']), $waiting);
        $this->assertStringContainsString(e(__('department_files.editor_waiting')), $waiting);
        foreach (['editor_save_error', 'editor_result_refused', 'editor_save_not_authorized', 'editor_conflict'] as $code) {
            foreach (['ar', 'en'] as $locale) {
                $this->assertNotSame('department_files.editor_failures.'.$code, trans('department_files.editor_failures.'.$code, [], $locale));
            }
        }
    }

    public function test_editor_page_loads_the_configured_api_and_labels_an_unscanned_base(): void
    {
        $render = fn (bool $unscanned): string => view('finance.files.editor', $this->shell('employee', 5) + ['file' => $this->fileRow(), 'api' => 'https://docs.example.test/web-apps/apps/api/documents/api.js',
            'config' => ['document' => ['key' => 'crm-df-'.str_repeat('a', 40)], 'token' => 'signed'], 'version' => $this->version(74, 4, $unscanned ? 'unscanned' : 'available'), 'unscanned' => $unscanned])->render();
        $plain = $render(false);
        $this->assertStringContainsString('<script src="https://docs.example.test/web-apps/apps/api/documents/api.js"></script>', $plain);
        $this->assertStringContainsString('crm-df-'.str_repeat('a', 40), $plain);
        $this->assertStringContainsString(e(__('department_files.editor_note')), $plain);
        $this->assertStringNotContainsString(e(__('department_files.editor_unscanned')), $plain);
        $staging = $render(true);
        $this->assertStringContainsString(e(__('department_files.editor_unscanned')), $staging);
        $this->assertStringContainsString(e(__('department_files.editor_note_unscanned')), $staging);
    }

    public function test_owner_pages_group_by_department_and_show_versions_and_audit_read_only(): void
    {
        app()->setLocale('en');
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'O-1'];
        $shell = OwnerController::presentation('en', $owner, 'files') + ['errors' => new ViewErrorBag, 'pageTitle' => 'x', 'languageUrl' => '/x'];
        $index = view('owner.department-files', $shell + ['files' => new LengthAwarePaginator([$this->fileRow(), $this->fileRow(['id' => 41, 'department_id' => 3,
            'department_name_en' => 'Reservations', 'state' => 'unscanned', 'usable_version_number' => 2])], 2, 25, 1, ['path' => '/owner/department-files']),
            'departments' => collect([(object) ['id' => 9, 'name_ar' => 'المالية', 'name_en' => 'Finance'], (object) ['id' => 3, 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations']]),
            'creators' => collect([(object) ['id' => 5, 'display_name_ar' => 'أحمد', 'display_name_en' => 'Ahmad <b>A</b>']]), 'filters' => ['department' => 9]])->render();
        $this->assertSame(2, substr_count($index, '<h2 class="h5 mb-0"><i class="ti tabler-folder"'));
        $this->assertStringContainsString('Reservations', $index);
        $this->assertStringContainsString(route('owner.department-files.show', ['id' => 41, 'lang' => 'en']), $index);
        $this->assertStringContainsString('href="'.route('owner.department-files.index', ['lang' => 'en']).'"', $index, 'The Owner files entry opens the real page.');
        $this->assertStringContainsString('<option value="9" selected>Finance</option>', $index);
        $this->assertStringContainsString('<option value="5" >'.e('Ahmad <b>A</b>').'</option>', $index);
        $this->assertStringContainsString('method="get" action="'.route('owner.department-files.index').'"', $index);
        $this->assertStringContainsString(e(__('department_files.states.unscanned')), $index);
        $detail = view('owner.department-file-show', $shell + ['file' => $this->fileRow(), 'versions' => $this->versions(), 'unscannedMode' => false, 'audit' => collect([
            (object) ['id' => 1, 'event_type' => 'department_file.version_scanned', 'occurred_at' => '2026-11-19 08:05:00', 'after_json' => '{"version":1,"result":"available"}', 'actor_name_ar' => null, 'actor_name_en' => null],
            (object) ['id' => 2, 'event_type' => 'department_file.created', 'occurred_at' => '2026-11-19 08:00:00', 'after_json' => '{}', 'actor_name_ar' => 'أحمد', 'actor_name_en' => 'Ahmad'],
            (object) ['id' => 3, 'event_type' => 'department_file.version_added', 'occurred_at' => '2026-11-19 09:00:00', 'after_json' => '{"version":2,"unscanned":true}', 'actor_name_ar' => 'أحمد', 'actor_name_en' => 'Ahmad'],
            (object) ['id' => 4, 'event_type' => 'department_file.editor_save_failed', 'occurred_at' => '2026-11-19 10:00:00', 'after_json' => '{"version":2,"reason":"editor_conflict"}', 'actor_name_ar' => null, 'actor_name_en' => null],
        ])])->render();
        foreach ([__('department_files.audit_events.department_file.version_scanned'), __('department_files.system'), 'Ahmad', route('owner.department-files.download', ['id' => 40, 'version' => 71, 'lang' => 'en']),
            __('department_files.audit_events.department_file.editor_save_failed'), __('department_files.version_number', ['number' => 2]).' — '.__('department_files.unscanned_label')] as $expected) {
            $this->assertStringContainsString(e($expected), $detail);
        }
        $this->assertStringNotContainsString('enctype="multipart/form-data"', $index.$detail);
        $this->assertStringNotContainsString('/staff/finance/files', $index.$detail);
    }
}

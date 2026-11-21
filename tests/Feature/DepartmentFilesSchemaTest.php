<?php

namespace Tests\Feature;

use App\Organization\StaffAccountCreation;
use Illuminate\Database\QueryException;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * FIN-WORKSPACE migrations 075/076 on real MariaDB: personal read marks, creator-owned folders and files, immutable versions
 * with the scan pair, one active editor session per file and one saved version per session, and refused populated rollbacks.
 */
class DepartmentFilesSchemaTest extends StaffSetupTestCase
{
    private const AT = '2026-11-19 08:00:00.000000';

    private const TABLES = ['department_file_edit_sessions', 'department_file_versions', 'department_files', 'department_file_folders'];

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::TABLES, 'finance_inbox_reads'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, ['display_name_ar' => 'آخر', 'display_name_en' => 'Other',
            'recovery_email' => 'other@example.test', 'department_id' => $this->staff['department'], 'role' => 'department_head', 'preferred_locale' => 'ar']);
        $this->other = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 0');
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        parent::tearDown();
    }

    private function refused(callable $write, int $code): void
    {
        try {
            $write();
            $this->fail('The write must be refused.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
        }
    }

    private function folder(int $owner, ?int $parent = null, string $name = 'تقارير'): int
    {
        return (int) $this->database->table('department_file_folders')->insertGetId(['department_id' => $this->staff['department'], 'owner_user_id' => $owner,
            'parent_id' => $parent, 'name' => $name, 'created_at' => self::AT, 'updated_at' => self::AT]);
    }

    private function file(int $owner, int $folder): int
    {
        return (int) $this->database->table('department_files')->insertGetId(['department_id' => $this->staff['department'], 'owner_user_id' => $owner, 'folder_id' => $folder,
            'title' => 'ملف', 'creator_role_key' => 'employee', 'current_version_id' => null, 'created_at' => self::AT, 'updated_at' => self::AT]);
    }

    private function version(int $file, int $number, array $overrides = []): array
    {
        return array_replace(['department_file_id' => $file, 'version_number' => $number, 'created_by_user_id' => $this->staff['id'], 'source' => 'upload', 'edit_session_id' => null,
            'storage_key' => hash('sha256', "key-$file-$number"), 'original_name' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10,
            'sha256' => hash('sha256', "bytes-$number"), 'scan_status' => 'pending_scan', 'scanned_at' => null, 'created_at' => self::AT], $overrides);
    }

    public function test_ownership_keys_scan_pair_and_single_active_session_hold_in_the_database(): void
    {
        $mine = $this->folder($this->staff['id']);
        $theirs = $this->folder($this->other, null, 'لغيري');
        $this->folder($this->staff['id'], $mine, 'فرعي');
        $this->refused(fn () => $this->folder($this->staff['id'], $theirs, 'تحت مجلد غيري'), 1452);
        $this->refused(fn () => $this->folder($this->staff['id'], null, 'تقارير'), 1062);
        $this->refused(fn () => $this->file($this->staff['id'], $theirs), 1452);
        $file = $this->file($this->staff['id'], $mine);
        $v1 = (int) $this->database->table('department_file_versions')->insertGetId($this->version($file, 1));
        $this->refused(fn () => $this->database->table('department_file_versions')->insert($this->version($file, 1, ['storage_key' => hash('sha256', 'other')])), 1062);
        foreach ([['scan_status' => 'available'], ['scanned_at' => self::AT], ['mime_type' => 'application/zip'], ['size_bytes' => 10485761], ['source' => 'onlyoffice'],
            ['storage_key' => '../x'], ['scan_status' => 'clean', 'scanned_at' => self::AT]] as $index => $overrides) {
            $this->refused(fn () => $this->database->table('department_file_versions')->insert($this->version($file, 10 + $index, $overrides)), 4025);
        }
        $other = $this->file($this->other, $theirs);
        $foreign = (int) $this->database->table('department_file_versions')->insertGetId($this->version($other, 1));
        $this->refused(fn () => $this->database->table('department_files')->where('id', $file)->update(['current_version_id' => $foreign]), 1452);
        $this->database->table('department_files')->where('id', $file)->update(['current_version_id' => $v1]);

        $session = ['department_file_id' => $file, 'base_version_id' => $v1, 'opened_by_user_id' => $this->staff['id'], 'state' => 'active',
            'opened_at' => self::AT, 'expires_at' => '2026-11-19 09:00:00.000000'];
        $first = (int) $this->database->table('department_file_edit_sessions')->insertGetId($session + ['document_key' => str_repeat('a', 40)]);
        $this->refused(fn () => $this->database->table('department_file_edit_sessions')->insert($session + ['document_key' => str_repeat('b', 40)]), 1062);
        $this->database->table('department_file_edit_sessions')->where('id', $first)->update(['state' => 'saved', 'closed_at' => self::AT]);
        $this->refused(fn () => $this->database->table('department_file_edit_sessions')->insert(['base_version_id' => $foreign, 'document_key' => str_repeat('c', 40)] + $session), 1452);
        $this->database->table('department_file_edit_sessions')->insert($session + ['document_key' => str_repeat('d', 40)]);
        $this->database->table('department_file_versions')->insert($this->version($file, 2, ['source' => 'onlyoffice', 'edit_session_id' => $first]));
        $this->refused(fn () => $this->database->table('department_file_versions')->insert($this->version($file, 3, ['source' => 'onlyoffice', 'edit_session_id' => $first])), 1062);
    }

    public function test_populated_tables_refuse_rollback(): void
    {
        $this->folder($this->staff['id']);
        $migration = require base_path('database/migrations/2026_11_19_000076_create_department_files_tables.php');
        try {
            $migration->down();
            $this->fail('Populated department files must not be dropped.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback', $error->getMessage());
        }
        foreach (self::TABLES as $table) {
            $this->assertTrue($this->database->getSchemaBuilder()->hasTable($table), $table);
        }
        $this->refused(fn () => $this->database->table('finance_inbox_reads')->insert(['user_id' => $this->staff['id'], 'finance_notification_id' => 999999999, 'read_at' => self::AT]), 1452);

    }

    public function test_unscanned_marker_belongs_to_the_inserted_row_and_refuses_rollback_once_used(): void
    {
        // FIN-ADMIN-FILES migration 078 (D-282): the marker is the creation time or nothing, and never a scan verdict.
        $this->assertTrue($this->database->getSchemaBuilder()->hasColumn('department_file_versions', 'unscanned_at'));
        $file = $this->file($this->staff['id'], $this->folder($this->staff['id']));
        $this->refused(fn () => $this->database->table('department_file_versions')->insert($this->version($file, 1, ['unscanned_at' => '2026-11-19 09:00:00.000000'])), 4025);
        $marked = (int) $this->database->table('department_file_versions')->insertGetId($this->version($file, 1, ['unscanned_at' => self::AT]));
        $this->assertSame('pending_scan', $this->database->table('department_file_versions')->where('id', $marked)->value('scan_status'));
        $this->database->table('department_file_versions')->where('id', $marked)->update(['scan_status' => 'rejected', 'scanned_at' => self::AT]);
        $this->database->table('department_file_versions')->insert($this->version($file, 2));
        $migration = require base_path('database/migrations/2026_11_20_000078_add_unscanned_at_to_department_file_versions.php');
        try {
            $migration->down();
            $this->fail('Versions stored unscanned must not lose their marker.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback', $error->getMessage());
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasColumn('department_file_versions', 'unscanned_at'));
    }
}

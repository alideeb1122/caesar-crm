<?php

namespace App\Finance;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * FIN-V5-29: Finance workbooks in the department daily report (DepartmentDailyReports). A Finance writer chooses, while
 * today's report is a draft, which of their own working workbooks go with it. Sending copies each chosen workbook as it is
 * at that moment into its own private file and records the copy with the report; the copy is never written again, while
 * the working workbook stays open for edits. Only the department daily report calls this class, always inside the writer's
 * or the Owner's authorized transaction; it adds no access of its own. While the workspace is off it offers and copies nothing.
 */
final class FinanceWorkbookReports
{
    public function __construct(private readonly FinanceWorkbookFiles $files) {}

    /** Whether this writer's report carries workbooks: the workspace is on and the writer writes for FINANCE. */
    public static function applies(object $writer): bool
    {
        return FinanceWorkbooks::enabled() && ($writer->department_code ?? null) === FinanceWorkspaceAccess::DEPARTMENT;
    }

    /** The writer's own workbooks with whether each is chosen for the draft, or null when the report carries none. */
    public function choices(object $writer, ?int $draftId): ?array
    {
        if (! self::applies($writer)) {
            return null;
        }
        $picked = $draftId === null ? [] : $this->database()->table('finance_workbook_report_picks')->where('department_report_id', $draftId)->pluck('workbook_id')->map(fn ($id): int => (int) $id)->all();

        return $this->database()->table('finance_workbooks')->where('owner_user_id', $writer->id)->where('department_id', $writer->department_id)
            ->orderByDesc('updated_at')->orderByDesc('id')->limit((int) config('finance_workspace.max_workbooks'))->get(['id', 'title', 'revision', 'sheet_count', 'updated_at'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'title' => $row->title, 'revision' => (int) $row->revision, 'sheets' => (int) $row->sheet_count,
                'updated_at' => $row->updated_at, 'picked' => in_array((int) $row->id, $picked, true)])->all();
    }

    /** The chosen workbooks of a draft, in the order they were listed, for the preview. */
    public function picked(object $writer, ?int $draftId): ?array
    {
        $choices = $this->choices($writer, $draftId);

        return $choices === null ? null : array_values(array_filter($choices, fn (array $choice): bool => $choice['picked']));
    }

    /** Replaces the draft's choice with $ids (own workbooks only), inside the writer's draft save. */
    public function pick(object $writer, int $draftId, mixed $ids): void
    {
        if (! self::applies($writer)) {
            return;
        }
        $ids = $ids === null || $ids === '' ? [] : $ids;
        $max = (int) config('finance_workspace.max_report_workbooks');
        if (! is_array($ids) || count($ids) > $max) {
            throw ValidationException::withMessages(['finance_workbooks' => __('finance_workspace.report.too_many', ['max' => $max])]);
        }
        $wanted = [];
        foreach ($ids as $id) {
            if (! is_string($id) || preg_match('/\A[1-9][0-9]{0,17}\z/', $id) !== 1) {
                throw ValidationException::withMessages(['finance_workbooks' => __('finance_workspace.report.invalid')]);
            }
            $wanted[(int) $id] = true;
        }
        $database = $this->database();
        $own = $wanted === [] ? [] : $database->table('finance_workbooks')->whereIn('id', array_keys($wanted))->where('owner_user_id', $writer->id)
            ->where('department_id', $writer->department_id)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (count($own) !== count($wanted)) {
            throw ValidationException::withMessages(['finance_workbooks' => __('finance_workspace.report.invalid')]);
        }
        $database->table('finance_workbook_report_picks')->where('department_report_id', $draftId)->whereNotIn('workbook_id', $own === [] ? [0] : $own)->delete();
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        foreach ($own as $id) {
            $database->table('finance_workbook_report_picks')->insertOrIgnore(['department_report_id' => $draftId, 'workbook_id' => $id,
                'picked_by_user_id' => $writer->id, 'created_at' => $now]);
        }
    }

    /**
     * Copies each chosen workbook of the draft as it is now into a new private file, with the chosen rows locked so no save
     * replaces a content file while it is copied. Returns the copies for freeze(); discard() them if the report is not sent.
     *
     * @return list<array{workbook: int, revision: int, saved_at: string, title: string, key: string, sha256: string, size: int, sheets: int}>
     */
    public function prepare(object $writer, int $draftId): array
    {
        if (! self::applies($writer)) {
            return [];
        }
        $rows = $this->database()->table('finance_workbooks as w')->join('finance_workbook_report_picks as p', 'p.workbook_id', '=', 'w.id')
            ->where('p.department_report_id', $draftId)->where('w.owner_user_id', $writer->id)->where('w.department_id', $writer->department_id)
            ->orderBy('w.id')->lockForUpdate()->get(['w.id', 'w.title', 'w.revision', 'w.storage_key', 'w.sha256', 'w.size_bytes', 'w.sheet_count', 'w.updated_at']);
        $copies = [];
        try {
            foreach ($rows as $row) {
                $copy = $this->files->write($this->files->read($row->storage_key, $row->sha256, (int) $row->size_bytes));
                $copies[] = ['workbook' => (int) $row->id, 'revision' => (int) $row->revision, 'saved_at' => $row->updated_at, 'title' => $row->title,
                    'key' => $copy['key'], 'sha256' => $copy['sha256'], 'size' => $copy['size'], 'sheets' => (int) $row->sheet_count];
            }
        } catch (Throwable $error) {
            $this->discard($copies);
            throw $error;
        }

        return $copies;
    }

    /** Records the prepared copies with the report being frozen, in the same transaction. */
    public function freeze(int $reportId, array $copies, string $now): void
    {
        foreach ($copies as $copy) {
            $this->database()->table('finance_workbook_report_copies')->insert([
                'department_report_id' => $reportId, 'workbook_id' => $copy['workbook'], 'workbook_revision' => $copy['revision'],
                'workbook_saved_at' => $copy['saved_at'], 'title' => $copy['title'], 'storage_key' => $copy['key'], 'size_bytes' => $copy['size'],
                'sha256' => $copy['sha256'], 'sheet_count' => $copy['sheets'], 'created_at' => $now,
            ]);
        }
    }

    /** Removes the files of copies that were not recorded (the report was not sent, or was already sent). */
    public function discard(array $copies): void
    {
        foreach ($copies as $copy) {
            try {
                $this->files->discard($copy['key']);
            } catch (Throwable $error) {
                Log::warning('finance_workbook_copy_not_removed', ['exception' => $error::class]);
            }
        }
    }

    /** The copies sent with a report, for its pages; never a storage key. Empty while the workspace is off. */
    public function copies(int $reportId): array
    {
        if (! FinanceWorkbooks::enabled()) {
            return [];
        }

        return $this->database()->table('finance_workbook_report_copies')->where('department_report_id', $reportId)->orderBy('id')
            ->get(['id', 'title', 'workbook_revision', 'workbook_saved_at', 'sheet_count'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'title' => $row->title, 'revision' => (int) $row->workbook_revision,
                'saved_at' => $row->workbook_saved_at, 'sheets' => (int) $row->sheet_count])->all();
    }

    /** @return array{copy: array, snapshot: string} one verified copy of a report the caller was already allowed to read */
    public function copy(int $reportId, int $copyId): array
    {
        $row = FinanceWorkbooks::enabled() ? $this->database()->table('finance_workbook_report_copies')->where('id', $copyId)
            ->where('department_report_id', $reportId)->first() : null;
        if ($row === null) {
            throw new AuthorizationException(__('finance_workspace.errors.not_found'), 404);
        }

        return ['copy' => ['id' => (int) $row->id, 'report' => $reportId, 'title' => $row->title, 'revision' => (int) $row->workbook_revision,
            'saved_at' => FinanceWorkbooks::instant($row->workbook_saved_at), 'sent_at' => FinanceWorkbooks::instant($row->created_at), 'sheets' => (int) $row->sheet_count],
            'snapshot' => $this->files->read($row->storage_key, $row->sha256, (int) $row->size_bytes)];
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}

<?php

namespace App\Dashboards;

use App\Attendance\AttendanceDaySummaries;
use App\Complaints\EmployeeComplaints;
use App\Finance\FinanceDailyReports;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * OWNER-OVERVIEW: the overview panels below the company summary, each from the Owner's own existing read and nothing else:
 * the Finance comprehensive report headline (FinanceDailyReports, frozen figures, never recalculated here), the newest
 * daily attendance summary HR sent (AttendanceDaySummaries) and the number of complaints HR has not taken yet
 * (EmployeeComplaints, the Owner's list, never its rows or any sender data). Every read authorizes the Owner session itself.
 *
 * Each panel fails alone: an unexpected error is logged by class and becomes UNAVAILABLE, never a zero or an empty state.
 * A session failure (ValidationException, including OwnerReauthenticationRequired) is rethrown for the sign-in redirect.
 */
final class OwnerOverviewPanels
{
    public const UNAVAILABLE = 'unavailable';

    public function __construct(
        private readonly FinanceDailyReports $finance,
        private readonly AttendanceDaySummaries $summaries,
        private readonly EmployeeComplaints $complaints,
    ) {}

    /**
     * finance is the headline ('date' null when nothing was saved yet); summary is null when HR has sent none yet.
     *
     * @return array{finance: array|'unavailable', summary: object|null|'unavailable', complaints: int|'unavailable'}
     */
    public function read(Session $session): array
    {
        return [
            'finance' => $this->panel('finance', fn (): array => $this->finance->forOwner($session)['headline']),
            'summary' => $this->panel('summary', fn (): ?object => $this->summaries->forOwner($session, 1)->getCollection()->first()),
            'complaints' => $this->panel('complaints', fn (): int => $this->complaints->ownerInbox($session, 'submitted', 1)->total()),
        ];
    }

    private function panel(string $name, callable $read): mixed
    {
        try {
            return $read();
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('owner_overview_panel_unavailable', ['panel' => $name, 'exception' => $error::class]);

            return self::UNAVAILABLE;
        }
    }
}

<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Migration 93 widens 81's notification kind/source check: a schema test that rolls 81 back takes 93 down first and brings it
 * back after 81, so the Argo report notices keep working for the tests that follow.
 */
trait RestoresArgoReports
{
    private bool $restoreArgoReports = false;

    private function rollBackArgoReports(): void
    {
        if (Schema::connection('mariadb')->hasTable('argo_reports')) {
            $this->argoReportsMigration()->down();
            $this->restoreArgoReports = true;
        }
    }

    private function restoreArgoReports(): void
    {
        if ($this->restoreArgoReports) {
            $this->argoReportsMigration()->up();
            $this->restoreArgoReports = false;
            // Migration 97 widens the same checks for the RES-B2-30 storage alerts; its up() reapplies that change only.
            (require database_path('migrations/2026_12_30_000097_add_reservation_attachment_storage.php'))->up();
        }
    }

    private function argoReportsMigration(): object
    {
        return require database_path('migrations/2026_12_21_000093_create_argo_report_tables.php');
    }
}

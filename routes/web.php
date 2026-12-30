<?php

use App\Argo\ArgoReports;
use App\Argo\ArgoTickets;
use App\Complaints\EmployeeComplaints;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\ArgoController;
use App\Http\Controllers\ArgoReportController;
use App\Http\Controllers\ArgoSettingsController;
use App\Http\Controllers\AttendanceDaySummaryController;
use App\Http\Controllers\AttendanceExportController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\DepartmentDailyReportController;
use App\Http\Controllers\DepartmentFileController;
use App\Http\Controllers\EmployeeVisaChangeController;
use App\Http\Controllers\EmployeeVisaCorrectionController;
use App\Http\Controllers\FinanceDailyReportController;
use App\Http\Controllers\FinanceDeliveryController;
use App\Http\Controllers\FinanceInboxController;
use App\Http\Controllers\FinanceManualRetryController;
use App\Http\Controllers\FinanceRecipientsController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\FinanceWorkbookCopyController;
use App\Http\Controllers\FinanceWorkspaceController;
use App\Http\Controllers\FirstOwnerOnboardingController;
use App\Http\Controllers\GroundController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnlyOfficeController;
use App\Http\Controllers\OwnerArgoAccessController;
use App\Http\Controllers\OwnerController;
use App\Http\Controllers\OwnerDepartmentReportController;
use App\Http\Controllers\OwnerHrController;
use App\Http\Controllers\OwnerLoginController;
use App\Http\Controllers\OwnerRecoveryCodesController;
use App\Http\Controllers\OwnerReportRecipientController;
use App\Http\Controllers\OwnPasswordController;
use App\Http\Controllers\PasswordRecoveryController;
use App\Http\Controllers\ReservationReportController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StaffFirstLoginController;
use App\Http\Controllers\StaffLoginController;
use App\Http\Controllers\TeamLoginController;
use App\Http\Controllers\TicketAttachmentController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\TicketPdfController;
use App\Http\Controllers\TicketSupplierController;
use App\Http\Controllers\VisaAdministrativeCorrectionController;
use App\Http\Controllers\VisaAttachmentController;
use App\Http\Controllers\VisaCatalogController;
use App\Http\Controllers\VisaChangeReviewController;
use App\Http\Controllers\VisaFinanceReportController;
use App\Http\Controllers\VisaRequestController;
use App\Http\Controllers\VisaReviewController;
use App\Http\Middleware\EnsureFinanceWorkspaceEnabled;
use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use App\ReportRecipients\ReportRecipients;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function (Request $request) {
    $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

    if (app()->environment(['local', 'testing', 'staging'])) {
        return redirect()->route('login', ['lang' => $locale])->header('Cache-Control', 'no-store');
    }

    return view('welcome', [
        'locale' => $locale,
        'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
    ]);
})->name('home');

if (app()->environment(['local', 'testing', 'staging'])) {
    require __DIR__.'/argo_space.php';
    require __DIR__.'/calendar.php';
    require __DIR__.'/attendance.php';
    require __DIR__.'/attendance_hr.php';
    require __DIR__.'/attendance_leave.php';
    // ATT6-INTEGRATION manual exports: each request is its requester's own; the service rechecks session, role and scope.
    foreach (['staff' => EnsureStaffSession::class, 'owner' => EnsureOwnerSession::class] as $area => $guard) {
        Route::prefix($area.'/attendance/exports')->name($area.'.attendance.exports.')->middleware($guard)->group(function (): void {
            Route::get('/', [AttendanceExportController::class, 'index'])->name('index');
            Route::post('/', [AttendanceExportController::class, 'store'])->name('store');
            // HR-ATT-WORKBOOK: HR's and the Owner's company workbook, generated and sent within the request; the service refuses other roles.
            Route::post('workbook', [AttendanceExportController::class, 'workbook'])->name('workbook');
            Route::get('{id}', [AttendanceExportController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('show');
            Route::post('{id}/retry', [AttendanceExportController::class, 'retry'])->where('id', '[1-9][0-9]{0,17}')->name('retry');
            Route::get('{id}/download', [AttendanceExportController::class, 'download'])->where('id', '[1-9][0-9]{0,17}')->name('download');
        });
    }
    Route::prefix('staff/first-login')->name('staff-first-login.')->group(function (): void {
        Route::get('/', [TeamLoginController::class, 'legacy'])->name('login');
        Route::post('/', [TeamLoginController::class, 'start']);
        Route::get('step', [StaffFirstLoginController::class, 'step'])->name('step');
        Route::post('password', [StaffFirstLoginController::class, 'changePassword'])->name('password');
        Route::post('email/request', [StaffFirstLoginController::class, 'requestEmail'])->name('email.request');
        Route::get('email/verify', [StaffFirstLoginController::class, 'emailForm'])->name('email.verify');
        Route::post('email/verify', [StaffFirstLoginController::class, 'verifyEmail']);
        Route::post('logout', [StaffFirstLoginController::class, 'logout'])->name('logout');
        Route::post('activate', [StaffFirstLoginController::class, 'activate'])->name('activate');
    });
    Route::get('staff/login', [TeamLoginController::class, 'legacy'])->name('staff.login');
    Route::post('staff/login', [TeamLoginController::class, 'start']);
    Route::get('staff/login/sessions', [StaffLoginController::class, 'choice'])->name('staff.login.sessions');
    Route::post('staff/login/sessions/{id}/revoke', [StaffLoginController::class, 'revokeChoice'])->whereNumber('id')->name('staff.login.sessions.revoke');
    Route::post('staff/logout', [StaffController::class, 'logout'])->name('staff.logout');
    Route::prefix('staff')->name('staff.')->middleware(EnsureStaffSession::class)->group(function (): void {
        Route::get('/', [StaffController::class, 'home'])->name('home');
        Route::get('sessions', [StaffController::class, 'sessions'])->name('sessions');
        Route::get('password', [OwnPasswordController::class, 'show'])->name('password');
        Route::post('password', [OwnPasswordController::class, 'update'])->name('password.update');
        Route::post('sessions/revoke-all', [StaffController::class, 'revokeAll'])->name('sessions.revoke-all');
        Route::post('sessions/{id}/revoke', [StaffController::class, 'revoke'])->whereNumber('id')->name('sessions.revoke');
        Route::get('session-status', [StaffController::class, 'status'])->name('session-status');
        Route::post('activity', [StaffController::class, 'activity'])->name('activity');
        Route::prefix('visa/catalog/{kind}')->name('visa-catalog.')->whereIn('kind', VisaCatalogController::KINDS)->group(function (): void {
            Route::get('/', [VisaCatalogController::class, 'index'])->name('index');
            Route::post('/', [VisaCatalogController::class, 'store'])->name('store');
            Route::post('check', [VisaCatalogController::class, 'check'])->name('check');
            Route::get('{id}/edit', [VisaCatalogController::class, 'edit'])->where('id', '[1-9][0-9]{0,9}')->name('edit');
            Route::post('{id}', [VisaCatalogController::class, 'update'])->where('id', '[1-9][0-9]{0,9}')->name('update');
            Route::get('{id}/activity', [VisaCatalogController::class, 'activity'])->where('id', '[1-9][0-9]{0,9}')->name('activity');
            // S-08-B: only a supplier may be deleted, and only while unused; other kinds keep disable through edit.
            Route::post('{id}/delete', [VisaCatalogController::class, 'destroy'])->where(['id' => '[1-9][0-9]{0,9}', 'kind' => 'supplier'])->name('delete');
        });
        Route::prefix('visa/requests')->name('visa-requests.')->group(function (): void {
            Route::get('/', [VisaRequestController::class, 'index'])->name('index');
            Route::get('create', [VisaRequestController::class, 'create'])->name('create');
            Route::get('options', [VisaRequestController::class, 'options'])->middleware('throttle:visa-options')->name('options');
            Route::post('/', [VisaRequestController::class, 'store'])->name('store');
            Route::get('{publicId}', [VisaRequestController::class, 'show'])->where('publicId', 'VIS-[0-9]{6,20}')->name('show');
            Route::get('{publicId}/correction', [EmployeeVisaCorrectionController::class, 'edit'])->where('publicId', 'VIS-[0-9]{6,20}')->name('correction');
            Route::post('{publicId}/correction', [EmployeeVisaCorrectionController::class, 'update'])->where('publicId', 'VIS-[0-9]{6,20}')->name('resubmit');
            Route::get('{publicId}/change', [EmployeeVisaChangeController::class, 'edit'])->where('publicId', 'VIS-[0-9]{6,20}')->name('change');
            Route::post('{publicId}/change/{command}', [EmployeeVisaChangeController::class, 'update'])->where('publicId', 'VIS-[0-9]{6,20}')
                ->whereIn('command', EmployeeVisaChangeController::COMMANDS)->name('change-command');
            Route::get('{publicId}/files/{id}', [VisaAttachmentController::class, 'download'])->where(['publicId' => 'VIS-[0-9]{6,20}', 'id' => '[1-9][0-9]{0,18}'])->name('file');
            Route::post('{publicId}/files/release', [VisaAttachmentController::class, 'release'])->where('publicId', 'VIS-[0-9]{6,20}')->name('files-release');
        });
        Route::prefix('reservations/tickets')->name('reservation-tickets.')->group(function (): void {
            Route::get('/', [TicketController::class, 'index'])->name('index');
            Route::get('create', [TicketController::class, 'create'])->name('create');
            Route::get('corrections', [TicketController::class, 'corrections'])->name('corrections');
            // Same purpose as the visa catalog lookup: a per-session limit on in-place picker searches, not a shared IP limit.
            Route::get('options', [TicketController::class, 'options'])->middleware('throttle:visa-options')->name('options');
            // TKT-PDF-INTAKE: suggestions only (POST for the upload and CSRF); nothing is saved, attached or sent.
            Route::post('pdf-suggestions', [TicketPdfController::class, 'read'])->middleware('throttle:ticket-pdf-read')->name('pdf-read');
            Route::post('/', [TicketController::class, 'store'])->name('store');
            Route::get('{publicId}', [TicketController::class, 'show'])->where('publicId', TicketController::PUBLIC_ID)->name('show');
            Route::get('{publicId}/correct', [TicketController::class, 'edit'])->where('publicId', TicketController::PUBLIC_ID)->name('edit');
            Route::post('{publicId}/correct', [TicketController::class, 'correct'])->where('publicId', TicketController::PUBLIC_ID)->name('correct');
            // S-07-S1-T: scoped private file download, and the head's Staging-only test release (POST, CSRF) of pending files.
            Route::get('{publicId}/files/{id}', [TicketAttachmentController::class, 'download'])->where(['publicId' => TicketController::PUBLIC_ID, 'id' => '[1-9][0-9]{0,17}'])->name('file');
            Route::post('{publicId}/files/release', [TicketAttachmentController::class, 'release'])->where('publicId', TicketController::PUBLIC_ID)->name('files-release');
        });
        // S-07-U1: internal ground transport create, list and detail; no correction or reminder route exists yet.
        Route::prefix('reservations/ground')->name('reservation-ground.')->group(function (): void {
            Route::get('/', [GroundController::class, 'index'])->name('index');
            Route::get('create', [GroundController::class, 'create'])->name('create');
            Route::get('options', [GroundController::class, 'options'])->middleware('throttle:visa-options')->name('options');
            Route::post('/', [GroundController::class, 'store'])->name('store');
            Route::get('{publicId}', [GroundController::class, 'show'])->where('publicId', GroundController::PUBLIC_ID)->name('show');
        });
        // S18-RES-REPORTS A/B: the RESERVATIONS head's read-only tickets and ground report of their department and its PDF/CSV; no employee report or export.
        Route::get('reservations/report', [ReservationReportController::class, 'index'])->name('reservation-report.index');
        Route::get('reservations/report/export/{format}', [ReservationReportController::class, 'export'])->whereIn('format', ['pdf', 'tickets-csv', 'ground-csv'])->name('reservation-report.export');
        // S-07-R1: the one shared staff notification center; following is a personal POST. The Owner has no inbox route.
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/summary', [NotificationController::class, 'staffSummary'])->middleware('throttle:visa-options')->name('notifications.summary');
        Route::get('notifications/menu', [NotificationController::class, 'staffMenu'])->middleware('throttle:visa-options')->name('notifications.menu');
        Route::post('notifications/read-all', [NotificationController::class, 'staffReadAll'])->middleware('throttle:visa-options')->name('notifications.read-all');
        Route::post('notifications/{id}/read', [NotificationController::class, 'staffRead'])->where('id', '[1-9][0-9]{0,17}')->name('notifications.read');
        Route::post('notifications/{id}/follow', [NotificationController::class, 'follow'])->where('id', '[1-9][0-9]{0,17}')->name('notifications.follow');
        Route::prefix('reservations/suppliers')->name('reservation-suppliers.')->group(function (): void {
            Route::get('/', [TicketSupplierController::class, 'index'])->name('index');
            Route::post('/', [TicketSupplierController::class, 'store'])->name('store');
            // S-08-B: the head's status change and confirmed delete of an unused supplier (POST, CSRF); no Owner route exists.
            Route::post('{id}/status', [TicketSupplierController::class, 'status'])->where('id', '[1-9][0-9]{0,18}')->name('status');
            Route::post('{id}/delete', [TicketSupplierController::class, 'destroy'])->where('id', '[1-9][0-9]{0,18}')->name('delete');
        });
        Route::prefix('finance/recipients')->name('finance-recipients.')->group(function (): void {
            Route::get('/', [FinanceRecipientsController::class, 'index'])->name('index');
            Route::post('/', [FinanceRecipientsController::class, 'store'])->name('store');
            Route::post('{id}/end', [FinanceRecipientsController::class, 'end'])->where('id', '[1-9][0-9]{0,18}')->name('end');
        });
        Route::prefix('finance/delivery')->name('finance-delivery.')->group(function (): void {
            Route::get('/', [FinanceDeliveryController::class, 'index'])->name('index');
            Route::get('{id}', [FinanceDeliveryController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('show');
            Route::post('{id}/retry', [FinanceManualRetryController::class, 'head'])->where('id', '[1-9][0-9]{0,17}')->name('retry');
        });
        // FIN-WORKSPACE: the Finance department's read-only handoff inbox; the only POST is the reader's own read mark.
        Route::prefix('finance/inbox')->name('finance-inbox.')->group(function (): void {
            Route::get('/', [FinanceInboxController::class, 'index'])->name('index');
            Route::get('visa', [FinanceInboxController::class, 'visa'])->name('visa');
            Route::get('tickets', [FinanceInboxController::class, 'tickets'])->name('tickets');
            Route::post('read-all', [FinanceInboxController::class, 'readAll'])->name('read-all');
            Route::get('{id}', [FinanceInboxController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('show');
        });
        // Administrative files (FIN-WORKSPACE, DEPARTMENT-FILES-EXPANSION): own files for every eligible account of an allowed
        // department, read-only team files for its head (POST, CSRF). DepartmentFileAccess decides; the URL names no department.
        Route::prefix('files')->name('department-files.')->group(function (): void {
            Route::get('/', [DepartmentFileController::class, 'index'])->name('index');
            Route::post('folders', [DepartmentFileController::class, 'createFolder'])->name('folders.store');
            Route::post('/', [DepartmentFileController::class, 'upload'])->name('store');
            Route::post('blank', [DepartmentFileController::class, 'blank'])->name('blank');
            Route::get('{id}', [DepartmentFileController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('show');
            Route::post('{id}/versions', [DepartmentFileController::class, 'uploadVersion'])->where('id', '[1-9][0-9]{0,17}')->name('versions.store');
            Route::get('{id}/versions/{version}', [DepartmentFileController::class, 'download'])->where(['id' => '[1-9][0-9]{0,17}', 'version' => '[1-9][0-9]{0,17}'])->name('download');
            Route::get('{id}/edit', [DepartmentFileController::class, 'edit'])->where('id', '[1-9][0-9]{0,17}')->name('edit');
        });
        // ADMIN-ANNOUNCEMENTS: every staff role reads its received announcements; heads and HR publish within their scope and
        // withdraw their own (POST, CSRF). AnnouncementAccess decides; the URL names no department or role.
        Route::prefix('announcements')->name('announcements.')->group(function (): void {
            Route::get('/', [AnnouncementController::class, 'index'])->name('index');
            Route::post('/', [AnnouncementController::class, 'store'])->name('store');
            Route::get('{id}', [AnnouncementController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('show');
            Route::get('{id}/manage', [AnnouncementController::class, 'manage'])->where('id', '[1-9][0-9]{0,17}')->name('manage');
            Route::post('{id}/withdraw', [AnnouncementController::class, 'withdraw'])->where('id', '[1-9][0-9]{0,17}')->name('withdraw');
        });
        // EMP-COMPLAINTS: staff submit and follow their own complaints; HR alone handles them (POST, CSRF). ComplaintAccess
        // decides; the Owner's read-only screens are under owner/hr.
        Route::prefix('complaints')->name('complaints.')->group(function (): void {
            Route::get('/', [ComplaintController::class, 'index'])->name('index');
            Route::post('/', [ComplaintController::class, 'store'])->name('store');
            Route::get('hr', [ComplaintController::class, 'inbox'])->name('hr.index');
            Route::get('hr/{reference}', [ComplaintController::class, 'handle'])->where('reference', EmployeeComplaints::REFERENCE)->name('hr.show');
            Route::get('hr/{reference}/attachment', [ComplaintController::class, 'handlerAttachment'])->where('reference', EmployeeComplaints::REFERENCE)->name('hr.attachment');
            Route::post('hr/{reference}/{command}', [ComplaintController::class, 'step'])->where('reference', EmployeeComplaints::REFERENCE)
                ->whereIn('command', array_keys(EmployeeComplaints::COMMANDS))->name('hr.step');
            Route::get('{reference}', [ComplaintController::class, 'show'])->where('reference', EmployeeComplaints::REFERENCE)->name('show');
            Route::get('{reference}/attachment', [ComplaintController::class, 'attachment'])->where('reference', EmployeeComplaints::REFERENCE)->name('attachment');
            Route::post('{reference}/reply', [ComplaintController::class, 'reply'])->where('reference', EmployeeComplaints::REFERENCE)->name('reply');
        });
        // HR-WORKSPACE: HR's "send today's summary" (POST, CSRF; one snapshot per form key) and HR's own summary files.
        Route::post('attendance/day-summaries', [AttendanceDaySummaryController::class, 'store'])->name('attendance-summaries.store');
        Route::post('attendance/day-summaries/{id}/retry', [AttendanceDaySummaryController::class, 'retry'])->where('id', '[1-9][0-9]{0,17}')->name('attendance-summaries.retry');
        Route::get('attendance/day-summaries/{id}/download', [AttendanceDaySummaryController::class, 'download'])->where('id', '[1-9][0-9]{0,17}')
            ->name('attendance-summaries.download');
        // DEPARTMENT-DAILY-REPORTS: the department writers' "my daily report" (draft, preview, send, retry: POST with CSRF) and the
        // department's sent reports and files. DepartmentDailyReports re-authorizes the writer and their department on every request.
        Route::prefix('daily-report')->name('daily-report.')->group(function (): void {
            Route::get('/', [DepartmentDailyReportController::class, 'index'])->name('index');
            Route::post('/', [DepartmentDailyReportController::class, 'store'])->name('store');
            Route::get('preview', [DepartmentDailyReportController::class, 'preview'])->name('preview');
            Route::post('send', [DepartmentDailyReportController::class, 'send'])->name('send');
            Route::get('{id}', [DepartmentDailyReportController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('show');
            Route::post('{id}/retry', [DepartmentDailyReportController::class, 'retry'])->where('id', '[1-9][0-9]{0,17}')->name('retry');
            Route::get('{id}/files/{kind}', [DepartmentDailyReportController::class, 'file'])->where('id', '[1-9][0-9]{0,17}')->whereIn('kind', ['docx', 'xlsx'])->name('file');
            // FIN-V5-29: a Finance workbook copy sent with the report, read-only; there is no save route for a copy.
            Route::middleware(EnsureFinanceWorkspaceEnabled::class)->where(['id' => '[1-9][0-9]{0,17}', 'copy' => '[1-9][0-9]{0,17}'])->group(function (): void {
                Route::get('{id}/workbooks/{copy}', [FinanceWorkbookCopyController::class, 'writer'])->name('workbook');
                Route::get('{id}/workbooks/{copy}/data', [FinanceWorkbookCopyController::class, 'writerData'])->name('workbook-data');
            });
        });
        // FIN-V5-29: each Finance account's own workbooks (POST with CSRF). FinanceWorkbooks re-authorizes the Finance member and
        // scopes every workbook to its creator on every request; the whole area is 404 while the workspace is off.
        Route::prefix('finance/workspace')->name('finance-workspace.')->middleware(EnsureFinanceWorkspaceEnabled::class)->group(function (): void {
            Route::get('/', [FinanceWorkspaceController::class, 'index'])->name('index');
            Route::get('files', [FinanceWorkspaceController::class, 'files'])->name('files.index');
            Route::post('files', [FinanceWorkspaceController::class, 'store'])->name('files.store');
            Route::get('files/{id}', [FinanceWorkspaceController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('files.show');
            Route::post('files/{id}', [FinanceWorkspaceController::class, 'update'])->where('id', '[1-9][0-9]{0,17}')->name('files.update');
            Route::post('files/{id}/rename', [FinanceWorkspaceController::class, 'rename'])->where('id', '[1-9][0-9]{0,17}')->name('files.rename');
        });
        // ARGO-INCIDENT-TICKETS: the RESERVATIONS heads' Argo incident tickets, settings and daily follow-up popup (POST, CSRF).
        // ArgoAccess re-authorizes the head and their department on every request; the URL names no department or user.
        // CRM-V5-22: the department employees' internal reports are handled under argo/reports; nothing there sends an email but escalate.
        Route::prefix('argo')->name('argo.')->group(function (): void {
            Route::get('/', [ArgoController::class, 'index'])->name('index');
            Route::get('create', [ArgoController::class, 'create'])->name('create');
            Route::post('/', [ArgoController::class, 'store'])->name('store');
            Route::post('reminder', [ArgoController::class, 'reminder'])->middleware('throttle:visa-options')->name('reminder');
            Route::get('settings', [ArgoSettingsController::class, 'index'])->name('settings');
            Route::post('recipients', [ArgoSettingsController::class, 'addRecipient'])->name('recipients.store');
            Route::post('recipients/{id}/end', [ArgoSettingsController::class, 'endRecipient'])->where('id', '[1-9][0-9]{0,18}')->name('recipients.end');
            Route::post('mailbox', [ArgoSettingsController::class, 'connect'])->name('mailbox.connect');
            Route::post('mailbox/disconnect', [ArgoSettingsController::class, 'disconnect'])->name('mailbox.disconnect');
            Route::prefix('reports')->name('reports.')->where(['reference' => ArgoReports::REFERENCE])->group(function (): void {
                Route::get('/', [ArgoReportController::class, 'inbox'])->name('index');
                Route::get('{reference}', [ArgoReportController::class, 'handle'])->name('show');
                Route::post('{reference}/respond', [ArgoReportController::class, 'respond'])->name('respond');
                Route::get('{reference}/escalate', [ArgoReportController::class, 'review'])->name('review');
                Route::post('{reference}/escalate', [ArgoReportController::class, 'escalate'])->name('escalate');
                Route::get('{reference}/files/{id}', [ArgoReportController::class, 'handlerFile'])->where('id', '[1-9][0-9]{0,17}')->name('file');
            });
            Route::get('{reference}', [ArgoController::class, 'show'])->where('reference', ArgoTickets::REFERENCE)->name('show');
            Route::post('{reference}/status', [ArgoController::class, 'status'])->where('reference', ArgoTickets::REFERENCE)->name('status');
            Route::post('{reference}/resend', [ArgoController::class, 'resend'])->where('reference', ArgoTickets::REFERENCE)->name('resend');
            Route::post('{reference}/sent-copy', [ArgoController::class, 'sentCopy'])->where('reference', ArgoTickets::REFERENCE)->name('sent-copy');
            Route::get('{reference}/files/{id}', [ArgoController::class, 'file'])->where(['reference' => ArgoTickets::REFERENCE, 'id' => '[1-9][0-9]{0,17}'])->name('file');
        });
        // CRM-V5-22: a RESERVATIONS employee's own internal Argo reports (POST, CSRF); ArgoAccess::asEmployee decides.
        Route::prefix('argo-reports')->name('argo-reports.')->where(['reference' => ArgoReports::REFERENCE])->group(function (): void {
            Route::get('/', [ArgoReportController::class, 'index'])->name('index');
            Route::post('/', [ArgoReportController::class, 'store'])->name('store');
            Route::get('{reference}', [ArgoReportController::class, 'show'])->name('show');
            Route::get('{reference}/files/{id}', [ArgoReportController::class, 'file'])->where('id', '[1-9][0-9]{0,17}')->name('file');
        });
        // The earlier Finance-only address keeps bookmarks and open forms working: the same path and query under /staff/files,
        // with 308 so a POST stays a POST. It grants nothing; the target re-authorizes as usual.
        Route::match(['get', 'post'], 'finance/files/{path?}', [DepartmentFileController::class, 'legacyFinance'])
            ->where('path', '[0-9a-z/]{1,80}')->name('finance-files.legacy');
        // FIN-REPORTS: official Finance reports shared by the Finance group (upload, history, download); POST with CSRF.
        Route::prefix('finance/reports')->name('finance-reports.')->group(function (): void {
            Route::get('/', [FinanceReportController::class, 'index'])->name('index');
            Route::post('/', [FinanceReportController::class, 'store'])->name('store');
            Route::get('{id}/download', [FinanceReportController::class, 'download'])->where('id', '[1-9][0-9]{0,17}')->name('download');
        });
        // FIN-DAILY-REPORT: the Finance group's comprehensive report per business date; starting is a POST with CSRF and never
        // replaces an earlier file. FinanceDailyReports and OnlyOfficeEditor re-authorize the Finance account on every request.
        Route::prefix('finance/daily-report')->name('finance-daily-report.')->group(function (): void {
            Route::get('/', [FinanceDailyReportController::class, 'index'])->name('index');
            Route::post('/', [FinanceDailyReportController::class, 'open'])->name('open');
            Route::get('{date}/edit', [FinanceDailyReportController::class, 'edit'])->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('edit');
            Route::get('{date}/download', [FinanceDailyReportController::class, 'download'])->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('download');
            // FIN-ANNUAL-WORKBOOK: submitting an opened day of the year's workbook with the save the member confirmed.
            Route::post('{date}/submit', [FinanceDailyReportController::class, 'submit'])->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('submit');
        });
        Route::prefix('visa/reviews')->name('visa-reviews.')->group(function (): void {
            Route::get('/', [VisaReviewController::class, 'index'])->name('index');
            Route::get('{publicId}', [VisaReviewController::class, 'show'])->where('publicId', 'VIS-[0-9]{6,20}')->name('show');
            Route::post('{publicId}/{command}', [VisaReviewController::class, 'command'])->where('publicId', 'VIS-[0-9]{6,20}')
                ->whereIn('command', array_keys(VisaReviewController::COMMANDS))->name('command');
        });
        Route::prefix('visa/changes')->name('visa-changes.')->group(function (): void {
            Route::get('/', [VisaChangeReviewController::class, 'index'])->name('index');
            Route::get('{publicId}', [VisaChangeReviewController::class, 'show'])->where('publicId', 'VIS-[0-9]{6,20}')->name('show');
            Route::post('{publicId}/{command}', [VisaChangeReviewController::class, 'command'])->where('publicId', 'VIS-[0-9]{6,20}')
                ->whereIn('command', VisaChangeReviewController::COMMANDS)->name('command');
        });
        // S15-VISA-FIN: the head's read-only visa financial report of their department; no employee route and no export exist.
        Route::get('visa/finance-report', [VisaFinanceReportController::class, 'index'])->name('visa-finance-report.index');
        // VR2-B: a private direct download of the same filtered lines; nothing is stored.
        Route::get('visa/finance-report/export/{format}', [VisaFinanceReportController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->name('visa-finance-report.export');
        // S-11-V: the head's administrative correction after the lock (POST, CSRF); no employee route exists.
        Route::prefix('visa/admin-corrections')->name('visa-admin-corrections.')->group(function (): void {
            Route::get('{publicId}', [VisaAdministrativeCorrectionController::class, 'edit'])->where('publicId', 'VIS-[0-9]{6,20}')->name('edit');
            Route::post('{publicId}', [VisaAdministrativeCorrectionController::class, 'update'])->where('publicId', 'VIS-[0-9]{6,20}')->name('update');
        });
    });
    // FIN-WORKSPACE ONLYOFFICE Document Server calls: signed, short-lived, JWT-verified by OnlyOfficeEditor; no browser session or CSRF.
    Route::prefix('integrations/onlyoffice')->name('department-files.onlyoffice.')->middleware('signed')
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])->group(function (): void {
            Route::get('documents/{session}', [OnlyOfficeController::class, 'document'])->where('session', '[1-9][0-9]{0,17}')->name('document');
            Route::post('callback/{session}', [OnlyOfficeController::class, 'callback'])->where('session', '[1-9][0-9]{0,17}')->name('callback');
            // FIN-DAILY-REPORT read-only view: version-bound and short-lived, with no callback route at all.
            Route::get('view/{version}', [OnlyOfficeController::class, 'view'])->where('version', '[1-9][0-9]{0,17}')->name('view');
        });
    Route::prefix('onboarding')->name('onboarding.')->group(function (): void {
        Route::get('login', [TeamLoginController::class, 'legacy'])->name('login');
        Route::post('login', [TeamLoginController::class, 'start']);
        Route::post('logout', [FirstOwnerOnboardingController::class, 'logout'])->name('logout');
        Route::get('/', [FirstOwnerOnboardingController::class, 'step'])->name('step');
        Route::post('password', [FirstOwnerOnboardingController::class, 'changePassword'])->name('password');
        Route::post('email/request', [FirstOwnerOnboardingController::class, 'requestEmail'])->name('email.request');
        Route::get('email/verify', [FirstOwnerOnboardingController::class, 'emailForm'])->name('email.verify');
        Route::post('email/verify', [FirstOwnerOnboardingController::class, 'verifyEmail']);
        Route::post('activate', [FirstOwnerOnboardingController::class, 'activate'])->name('activate');
    });

    Route::prefix('password')->name('password.')->group(function (): void {
        Route::get('forgot', [PasswordRecoveryController::class, 'forgot'])->name('forgot');
        Route::post('forgot', [PasswordRecoveryController::class, 'request'])->name('request');
        Route::get('reset', [PasswordRecoveryController::class, 'reset'])->name('reset');
        Route::post('reset', [PasswordRecoveryController::class, 'update'])->name('update');
        Route::get('done', [PasswordRecoveryController::class, 'done'])->name('done');
    });

    Route::get('login', [TeamLoginController::class, 'form'])->name('login');
    Route::post('login', [TeamLoginController::class, 'start']);
    Route::get('login/sessions', [OwnerLoginController::class, 'choice'])->name('login.sessions');
    Route::post('login/sessions/{id}/revoke', [OwnerLoginController::class, 'revokeChoice'])->whereNumber('id')->name('login.sessions.revoke');
    Route::post('owner/logout', [OwnerController::class, 'logout'])->name('owner.logout');
    Route::prefix('owner')->name('owner.')->middleware(EnsureOwnerSession::class)->group(function (): void {
        Route::get('notifications', [NotificationController::class, 'ownerIndex'])->name('notifications.index');
        Route::get('notifications/summary', [NotificationController::class, 'ownerSummary'])->middleware('throttle:visa-options')->name('notifications.summary');
        Route::get('notifications/menu', [NotificationController::class, 'ownerMenu'])->middleware('throttle:visa-options')->name('notifications.menu');
        Route::post('notifications/read-all', [NotificationController::class, 'ownerReadAll'])->middleware('throttle:visa-options')->name('notifications.read-all');
        Route::post('notifications/{id}/read', [NotificationController::class, 'ownerRead'])->where('id', '[1-9][0-9]{0,17}')->name('notifications.read');
        Route::get('/', [OwnerController::class, 'home'])->name('home');
        Route::get('sessions', [OwnerController::class, 'sessions'])->name('sessions');
        Route::get('password', [OwnPasswordController::class, 'show'])->name('password');
        Route::post('password', [OwnPasswordController::class, 'update'])->name('password.update');
        Route::get('departments', [OwnerController::class, 'departments'])->name('departments');
        Route::post('departments', [OwnerController::class, 'createDepartment'])->name('departments.create');
        Route::post('departments/{id}/activate', [OwnerController::class, 'activateDepartment'])->whereNumber('id')->name('departments.activate');
        Route::get('accounts', [OwnerController::class, 'accounts'])->name('accounts');
        Route::get('finance-recipients', [OwnerController::class, 'financeRecipients'])->name('finance-recipients');
        Route::get('finance-delivery', [OwnerController::class, 'financeDelivery'])->name('finance-delivery');
        Route::get('finance-delivery/{id}', [OwnerController::class, 'financeDeliveryShow'])->where('id', '[1-9][0-9]{0,17}')->name('finance-delivery.show');
        Route::post('finance-delivery/{id}/retry', [FinanceManualRetryController::class, 'owner'])->where('id', '[1-9][0-9]{0,17}')->name('finance-delivery.retry');
        // S-06-O1: the Owner's exceptional air ticket list, detail and correction; no create or supplier route exists here.
        Route::prefix('reservations/tickets')->name('reservation-tickets.')->group(function (): void {
            Route::get('/', [TicketController::class, 'ownerIndex'])->name('index');
            Route::get('options', [TicketController::class, 'ownerOptions'])->middleware('throttle:visa-options')->name('options');
            Route::get('{publicId}', [TicketController::class, 'ownerShow'])->where('publicId', TicketController::PUBLIC_ID)->name('show');
            Route::get('{publicId}/correct', [TicketController::class, 'ownerEdit'])->where('publicId', TicketController::PUBLIC_ID)->name('edit');
            Route::post('{publicId}/correct', [TicketController::class, 'ownerCorrect'])->where('publicId', TicketController::PUBLIC_ID)->name('correct');
            // S-07-S1-T: the Owner downloads a usable file company-wide; there is no Owner release route.
            Route::get('{publicId}/files/{id}', [TicketAttachmentController::class, 'ownerDownload'])->where(['publicId' => TicketController::PUBLIC_ID, 'id' => '[1-9][0-9]{0,17}'])->name('file');
        });
        // S-11-V: the Owner's exceptional visa administrative correction, reached from finance delivery; same command and reason.
        Route::prefix('visa/admin-corrections')->name('visa-admin-corrections.')->group(function (): void {
            Route::get('{publicId}', [VisaAdministrativeCorrectionController::class, 'ownerEdit'])->where('publicId', 'VIS-[0-9]{6,20}')->name('edit');
            Route::post('{publicId}', [VisaAdministrativeCorrectionController::class, 'ownerUpdate'])->where('publicId', 'VIS-[0-9]{6,20}')->name('update');
        });
        // FIN-WORKSPACE: the Owner reads every department's administrative files, versions and audit; nothing is changed here.
        Route::prefix('department-files')->name('department-files.')->group(function (): void {
            Route::get('/', [DepartmentFileController::class, 'ownerIndex'])->name('index');
            Route::get('{id}', [DepartmentFileController::class, 'ownerShow'])->where('id', '[1-9][0-9]{0,17}')->name('show');
            Route::get('{id}/versions/{version}', [DepartmentFileController::class, 'ownerDownload'])->where(['id' => '[1-9][0-9]{0,17}', 'version' => '[1-9][0-9]{0,17}'])->name('download');
        });
        // ADMIN-ANNOUNCEMENTS: the Owner publishes to the company or one department and manages every announcement.
        Route::prefix('announcements')->name('announcements.')->group(function (): void {
            Route::get('/', [AnnouncementController::class, 'ownerIndex'])->name('index');
            Route::post('/', [AnnouncementController::class, 'ownerStore'])->name('store');
            Route::get('{id}', [AnnouncementController::class, 'ownerManage'])->where('id', '[1-9][0-9]{0,17}')->name('manage');
            Route::post('{id}/withdraw', [AnnouncementController::class, 'ownerWithdraw'])->where('id', '[1-9][0-9]{0,17}')->name('withdraw');
        });
        // HR-WORKSPACE: the Owner's read-only HR area: every daily attendance summary sent to them, and every complaint
        // (D-283). GET only: there is no Owner complaint or summary command.
        Route::prefix('hr')->name('hr.')->group(function (): void {
            Route::get('summaries', [OwnerHrController::class, 'summaries'])->name('summaries.index');
            Route::get('summaries/{id}/download', [OwnerHrController::class, 'summaryDownload'])->where('id', '[1-9][0-9]{0,17}')->name('summaries.download');
            Route::get('complaints', [OwnerHrController::class, 'complaints'])->name('complaints.index');
            Route::get('complaints/{reference}', [OwnerHrController::class, 'complaint'])->where('reference', EmployeeComplaints::REFERENCE)->name('complaints.show');
            Route::get('complaints/{reference}/attachment', [OwnerHrController::class, 'complaintAttachment'])->where('reference', EmployeeComplaints::REFERENCE)
                ->name('complaints.attachment');
        });
        // CRM-V5-22: the Owner's additional recipients of the report mails below; the Owner's own address is not listed or changed here.
        Route::prefix('report-recipients')->name('report-recipients.')->group(function (): void {
            Route::get('/', [OwnerReportRecipientController::class, 'index'])->name('index');
            Route::post('/', [OwnerReportRecipientController::class, 'store'])->name('store');
            Route::post('{id}/{command}', [OwnerReportRecipientController::class, 'change'])->where('id', '[1-9][0-9]{0,17}')->whereIn('command', array_keys(ReportRecipients::COMMANDS))->name('change');
        });
        // DEPARTMENT-DAILY-REPORTS: the Owner reads every sent department daily report by date and department; GET only.
        Route::prefix('department-reports')->name('department-reports.')->group(function (): void {
            Route::get('/', [OwnerDepartmentReportController::class, 'index'])->name('index');
            Route::get('{id}', [OwnerDepartmentReportController::class, 'show'])->where('id', '[1-9][0-9]{0,17}')->name('show');
            Route::get('{id}/files/{kind}', [OwnerDepartmentReportController::class, 'file'])->where('id', '[1-9][0-9]{0,17}')->whereIn('kind', ['docx', 'xlsx'])->name('file');
            // FIN-V5-29: read-only Finance workbook copies sent with a report; no Owner command exists.
            Route::middleware(EnsureFinanceWorkspaceEnabled::class)->where(['id' => '[1-9][0-9]{0,17}', 'copy' => '[1-9][0-9]{0,17}'])->group(function (): void {
                Route::get('{id}/workbooks/{copy}', [FinanceWorkbookCopyController::class, 'owner'])->name('workbook');
                Route::get('{id}/workbooks/{copy}/data', [FinanceWorkbookCopyController::class, 'ownerData'])->name('workbook-data');
            });
        });
        // FIN-REPORTS: the Owner browses and downloads Finance reports by period; no upload route exists here.
        Route::prefix('finance-reports')->name('finance-reports.')->group(function (): void {
            Route::get('/', [FinanceReportController::class, 'ownerIndex'])->name('index');
            Route::get('{id}/download', [FinanceReportController::class, 'ownerDownload'])->where('id', '[1-9][0-9]{0,17}')->name('download');
            // FIN-DAILY-REPORT: read-only view and download of a saved comprehensive report; no start, edit or save route exists here.
            Route::get('daily/{date}/view', [FinanceDailyReportController::class, 'ownerView'])->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('daily.view');
            Route::get('daily/{date}/download', [FinanceDailyReportController::class, 'ownerDownload'])->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('daily.download');
        });
        // S15-VISA-FIN: the Owner's read-only company visa financial report.
        Route::get('visa/finance-report', [VisaFinanceReportController::class, 'owner'])->name('visa-finance-report.index');
        Route::get('visa/finance-report/export/{format}', [VisaFinanceReportController::class, 'ownerExport'])->whereIn('format', ['pdf', 'xlsx'])->name('visa-finance-report.export');
        // S18-RES-REPORTS A/B: the Owner's read-only company reservations report and its PDF/CSV.
        Route::get('reservations/report', [ReservationReportController::class, 'owner'])->name('reservation-report.index');
        Route::get('reservations/report/export/{format}', [ReservationReportController::class, 'ownerExport'])->whereIn('format', ['pdf', 'tickets-csv', 'ground-csv'])->name('reservation-report.export');
        // S-07-U1: the Owner reads ground transport orders only; no create, supplier or correction route exists here.
        Route::prefix('reservations/ground')->name('reservation-ground.')->group(function (): void {
            Route::get('/', [GroundController::class, 'ownerIndex'])->name('index');
            Route::get('{publicId}', [GroundController::class, 'ownerShow'])->where('publicId', GroundController::PUBLIC_ID)->name('show');
        });
        // ARGO-SPACE-1: the Owner's Argo workspace access: roles, branches and teams, staff grants, history and undo.
        // Role and grant forms post intent=preview first; only a previewed state is saved.
        Route::prefix('argo-access')->name('argo-access.')->group(function (): void {
            $id = '[1-9][0-9]{0,17}';
            Route::get('/', [OwnerArgoAccessController::class, 'index'])->name('index');
            Route::get('roles/new', [OwnerArgoAccessController::class, 'roleCreate'])->name('roles.create');
            Route::post('roles', [OwnerArgoAccessController::class, 'roleSave'])->name('roles.store');
            Route::get('roles/{id}', [OwnerArgoAccessController::class, 'roleEdit'])->where('id', $id)->name('roles.edit');
            Route::post('roles/{id}', [OwnerArgoAccessController::class, 'roleSave'])->where('id', $id)->name('roles.update');
            Route::post('roles/{id}/copy', [OwnerArgoAccessController::class, 'roleCopy'])->where('id', $id)->name('roles.copy');
            Route::post('roles/{id}/status', [OwnerArgoAccessController::class, 'roleStatus'])->where('id', $id)->name('roles.status');
            Route::post('branches', [OwnerArgoAccessController::class, 'branchStore'])->name('branches.store');
            Route::post('teams', [OwnerArgoAccessController::class, 'teamStore'])->name('teams.store');
            Route::post('places/{kind}/{id}/status', [OwnerArgoAccessController::class, 'placeStatus'])->whereIn('kind', ['branch', 'team'])->where('id', $id)->name('places.status');
            Route::get('staff/{user}', [OwnerArgoAccessController::class, 'person'])->where('user', $id)->name('staff');
            Route::post('staff/{user}/grants', [OwnerArgoAccessController::class, 'grantSave'])->where('user', $id)->name('grants.save');
            Route::post('staff/{user}/grants/{grant}/revoke', [OwnerArgoAccessController::class, 'grantRevoke'])->where(['user' => $id, 'grant' => $id])->name('grants.revoke');
            Route::get('history', [OwnerArgoAccessController::class, 'history'])->name('history');
            Route::post('history/{id}/undo', [OwnerArgoAccessController::class, 'undo'])->where('id', $id)->name('history.undo');
        });
        Route::post('accounts', [OwnerController::class, 'createAccount'])->name('accounts.create');
        Route::post('sessions/revoke-all', [OwnerController::class, 'revokeAll'])->name('sessions.revoke-all');
        Route::post('sessions/{id}/revoke', [OwnerController::class, 'revoke'])->whereNumber('id')->name('sessions.revoke');
        Route::get('session-status', [OwnerController::class, 'status'])->name('session-status');
        Route::post('activity', [OwnerController::class, 'activity'])->name('activity');
        Route::get('recovery-codes', [OwnerRecoveryCodesController::class, 'show'])->name('recovery-codes');
        Route::post('recovery-codes', [OwnerRecoveryCodesController::class, 'issue'])->name('recovery-codes.issue');
        Route::post('recovery-codes/confirm', [OwnerRecoveryCodesController::class, 'confirm'])->name('recovery-codes.confirm');
        Route::get('workspace/{page}', [OwnerController::class, 'workspace'])
            ->whereIn('page', array_merge(...array_values(config('owner_workspace'))))->name('page');
    });
}

if (app()->environment(['local', 'testing'])) {

    $ensureLocalPreview = function (Request $request): void {
        // Keep this non-functional preview off public hostnames even if APP_ENV is misconfigured.
        abort_unless(
            in_array($request->ip(), ['127.0.0.1', '::1'], true)
                && in_array($request->getHost(), ['127.0.0.1', 'localhost', '[::1]'], true),
            404
        );
    };

    Route::get('/preview/login', function (Request $request) use ($ensureLocalPreview) {
        $ensureLocalPreview($request);

        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

        return view('identity.login-preview', [
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
        ]);
    })->name('preview.login');

    Route::get('/preview/owner', function (Request $request) use ($ensureLocalPreview) {
        $ensureLocalPreview($request);
        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';
        $state = $request->query('state');
        $state = in_array($state, ['empty', 'loading', 'failure', 'denied'], true) ? $state : 'empty';
        $current = $request->query('page', 'overview');
        abort_unless(is_string($current) && in_array($current, ['overview', ...array_merge(...array_values(config('owner_workspace')))], true), 404);
        app()->setLocale($locale);

        return response()->view('owner.preview', [
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'state' => $state,
            'current' => $current,
        ])->header('Cache-Control', 'no-store');
    })->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])->name('preview.owner');
}

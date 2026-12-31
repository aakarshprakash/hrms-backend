<?php

use App\Http\Controllers\Api\AiInsightsController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AttendanceExceptionController;
use App\Http\Controllers\Api\AttendanceProcessingController;
use App\Http\Controllers\Api\AttendanceReportController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BiometricConfigController;
use App\Http\Controllers\Api\BiometricSyncController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\CertificateRequestController;
use App\Http\Controllers\Api\CertificateTemplateController;
use App\Http\Controllers\Api\CertificateTokenController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\CoverageController;
use App\Http\Controllers\Api\DesignationController;
use App\Http\Controllers\Api\WorkLocationController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\ApprovalFlowController;
use App\Http\Controllers\Api\ComplianceController;
use App\Http\Controllers\Api\EmployeeHomeController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\DashboardOverviewController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\IncentiveController;
use App\Http\Controllers\Api\Platform\PlatformBillingController;
use App\Http\Controllers\Api\Platform\PlatformLicenseController;
use App\Http\Controllers\Api\Platform\PlatformMailController;
use App\Http\Controllers\Api\Platform\PlatformMobileController;
use App\Support\Mobile\MobileAccess;
use App\Http\Controllers\Api\PublicSignupController;
use App\Http\Controllers\Api\MyProfileController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\NotificationSettingController;
use App\Http\Controllers\Api\IssuedCertificateController;
use App\Http\Controllers\Api\LeaveBalanceController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\LeaveTypeController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\EnquiryController;
use App\Http\Controllers\Api\EnquiryDataController;
use App\Http\Controllers\Api\EnquiryDealController;
use App\Http\Controllers\Api\HelpdeskController;
use App\Http\Controllers\Api\GeofenceController;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\BonusArrearsController;
use App\Http\Controllers\Api\TaxDeclarationController;
use App\Http\Controllers\Api\OvertimeRequestController;
use App\Http\Controllers\Api\OvertimeRuleController;
use App\Http\Controllers\Api\PayrollAdjustmentController;
use App\Http\Controllers\Api\PayrollRunController;
use App\Http\Controllers\Api\PayslipController;
use App\Http\Controllers\Api\Platform\PlatformCompanyController;
use App\Http\Controllers\Api\Platform\PlatformRevenueController;
use App\Http\Controllers\Api\PublicCertificateController;
use App\Http\Controllers\Api\QuickSetupController;
use App\Http\Controllers\Api\RegularizationController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\RosterController;
use App\Http\Controllers\Api\SalaryComponentController;
use App\Http\Controllers\Api\SalaryStructureController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\ShiftSwapController;
use App\Http\Controllers\Api\StatutoryRuleController;
use App\Http\Controllers\Api\TeamTodayController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\KioskController;
use App\Http\Controllers\Api\PayrollGroupController;
use App\Http\Controllers\Api\SalaryAdvanceController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\ExitController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Access model
|--------------------------------------------------------------------------
|
| Every authenticated route runs through `tenant` (ResolveTenant): the
| request acts for exactly one organisation and every tenant-owned query is
| filtered to it.
|
| Writes are gated here by permission (`permission:x.y`); tenant admins hold
| every permission. Reads of reference data (departments, shifts, leave
| types, holidays...) and self-service endpoints are open to any signed-in
| member of the organisation -- their controllers narrow results to what
| the user's data scope (company / branch / team / self) allows.
|
*/

Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::middleware('throttle:login')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
});
// Second login step for users with 2FA on.
Route::post('/auth/two-factor/challenge', [AuthController::class, 'twoFactorChallenge'])->middleware('throttle:two-factor');

// Public: what the login page may offer, self-serve sign-up, payment webhook.
Route::get('/public/config', [PublicSignupController::class, 'config'])->middleware('throttle:60,1');
Route::get('/public/mobile-config', fn () => response()->json(['data' => MobileAccess::publicConfig()]))->middleware('throttle:60,1');
Route::post('/auth/signup', [PublicSignupController::class, 'signup'])->middleware('throttle:signup');
Route::post('/auth/signup/send-code', [PublicSignupController::class, 'sendCode'])->middleware('throttle:signup-otp');
Route::post('/auth/signup/verify-code', [PublicSignupController::class, 'verifyCode'])->middleware('throttle:signup-otp');
Route::post('/billing/razorpay/webhook', [PublicSignupController::class, 'razorpayWebhook'])->middleware('throttle:120,1');

// Public certificate verification (no auth)
Route::get('/verify/{certificateNumber}', [PublicCertificateController::class, 'verify'])
    ->middleware('throttle:60,1');

// A payslip PDF from the link in its WhatsApp / SMS message (signed, expires after 15 days).
Route::get('/payslips/{id}/shared', [PayslipController::class, 'shared'])
    ->whereNumber('id')->name('payslips.shared')->middleware(['signed', 'throttle:30,1']);

// Shop punch devices: pair once with a code, then staff punch with employee code + PIN.
Route::post('/kiosk/pair', [KioskController::class, 'pair'])->middleware('throttle:10,1');
Route::middleware(['kiosk', 'throttle:120,1'])->prefix('kiosk')->group(function () {
    Route::get('/status', [KioskController::class, 'status']);
    Route::post('/punch', [KioskController::class, 'punch']);
});

Route::middleware(['auth:sanctum', 'tenant', 'session.idle', 'mobile', 'password.changed', 'two_factor', 'throttle:api'])->group(function () {

    // ── Session ───────────────────────────────────────────────────────────
    Route::get('/user', fn (Request $request) => $request->user());
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
    // Signed-in devices (own Sanctum tokens).
    Route::get('/auth/sessions', [\App\Http\Controllers\Api\SessionController::class, 'index']);
    Route::delete('/auth/sessions/others', [\App\Http\Controllers\Api\SessionController::class, 'destroyOthers']);
    Route::delete('/auth/sessions/{id}', [\App\Http\Controllers\Api\SessionController::class, 'destroy'])->whereNumber('id');
    // Two-factor enrolment, and step-up re-auth for sensitive actions (recent.auth).
    Route::post('/auth/two-factor/setup', [TwoFactorController::class, 'setup']);
    Route::post('/auth/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:confirm');
    Route::post('/auth/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:confirm');
    Route::delete('/auth/two-factor', [TwoFactorController::class, 'disable'])->middleware('throttle:confirm');
    Route::post('/auth/confirm', [TwoFactorController::class, 'confirmIdentity'])->middleware('throttle:confirm');
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('permission:employees.manage');

    // ── Platform (super admin only) ───────────────────────────────────────
    Route::prefix('platform')->middleware('can:platform.manage')->group(function () {
        Route::get('/stats', [PlatformCompanyController::class, 'stats']);
        Route::get('/industries', [PlatformCompanyController::class, 'industries']);
        Route::get('/companies', [PlatformCompanyController::class, 'index']);
        Route::post('/companies', [PlatformCompanyController::class, 'store']);
        Route::get('/companies/{company}', [PlatformCompanyController::class, 'show']);
        Route::put('/companies/{company}', [PlatformCompanyController::class, 'update']);
        Route::post('/companies/{company}/status', [PlatformCompanyController::class, 'setStatus']);

        // Billing: plan catalogue, subscriptions, offline payments.
        Route::get('/plans', [PlatformBillingController::class, 'plans']);
        Route::put('/plans/{plan}', [PlatformBillingController::class, 'updatePlan']);
        Route::get('/companies/{company}/subscription', [PlatformBillingController::class, 'show']);
        Route::put('/companies/{company}/subscription', [PlatformBillingController::class, 'update']);
        Route::post('/companies/{company}/invoices', [PlatformBillingController::class, 'issueInvoice']);
        Route::post('/invoices/{invoice}/mark-paid', [PlatformBillingController::class, 'markPaid']);
        Route::post('/invoices/{invoice}/void', [PlatformBillingController::class, 'void']);

        // Licence keys for offline payments, and platform billing switches (autopay).
        Route::get('/licenses', [PlatformLicenseController::class, 'index']);
        Route::post('/licenses', [PlatformLicenseController::class, 'store']);
        Route::post('/licenses/{license}/revoke', [PlatformLicenseController::class, 'revoke']);
        Route::get('/billing/settings', [PlatformLicenseController::class, 'settings']);
        Route::get('/mobile-settings', [PlatformMobileController::class, 'show']);
        Route::put('/mobile-settings', [PlatformMobileController::class, 'update']);
        Route::put('/companies/{company}/mobile-app', [PlatformMobileController::class, 'setCompany']);
        Route::get('/mail-settings', [PlatformMailController::class, 'show']);
        Route::put('/mail-settings', [PlatformMailController::class, 'update']);
        Route::post('/mail-settings/test', [PlatformMailController::class, 'test'])->middleware('throttle:10,1');
        Route::put('/billing/settings', [PlatformLicenseController::class, 'updateSettings']);

        // Revenue: MRR, collections, and every client's subscriptions, invoices and payments.
        Route::get('/billing/overview', [PlatformRevenueController::class, 'overview']);
        Route::get('/billing/subscriptions', [PlatformRevenueController::class, 'subscriptions']);
        Route::get('/billing/invoices', [PlatformRevenueController::class, 'invoices']);
        Route::get('/billing/payments', [PlatformRevenueController::class, 'payments']);
        Route::get('/invoices/{invoice}/pdf', [PlatformRevenueController::class, 'invoicePdf']);
    });

    // ── Dashboard ─────────────────────────────────────────────────────────
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
    Route::get('/dashboard/overview', [DashboardOverviewController::class, 'show']);
    Route::get('/dashboard/calendar', [CalendarController::class, 'events']);
    Route::get('/dashboard/owner', [\App\Http\Controllers\Api\OwnerDashboardController::class, 'show'])->middleware('permission:dashboard.owner');
    Route::get('/ai/insights', [AiInsightsController::class, 'insights'])->middleware('permission:insights.view')->middleware('feature:insights');
    Route::get('/analytics/attendance', [\App\Http\Controllers\Api\AnalyticsController::class, 'attendance'])->middleware('permission:attendance.view|attendance.manage|reports.view');
    Route::get('/analytics/employees', [\App\Http\Controllers\Api\AnalyticsController::class, 'employees'])->middleware('permission:employees.view|reports.view');

    // ── Organisation ──────────────────────────────────────────────────────
    Route::get('/company', [BranchController::class, 'company']);
    Route::put('/company', [BranchController::class, 'updateCompany'])->middleware('permission:settings.manage');

    Route::get('/branches', [BranchController::class, 'index']);
    Route::get('/branches/{branch}', [BranchController::class, 'show']);
    // Businesses (legal entities): writes also need company-wide access (checked in the controller).
    Route::middleware('permission:settings.manage')->group(function () {
        Route::get('/businesses', [\App\Http\Controllers\Api\BusinessController::class, 'index']);
        Route::get('/businesses/{business}', [\App\Http\Controllers\Api\BusinessController::class, 'show']);
        // A separate legal entity is a multi-branch plan feature; reading them stays open.
        Route::post('/businesses', [\App\Http\Controllers\Api\BusinessController::class, 'store'])->middleware('feature:multi_branch');
        Route::put('/businesses/{business}', [\App\Http\Controllers\Api\BusinessController::class, 'update']);
        Route::delete('/businesses/{business}', [\App\Http\Controllers\Api\BusinessController::class, 'destroy']);
    });
    Route::middleware('permission:settings.manage')->group(function () {
        Route::post('/branches', [BranchController::class, 'store']);
        Route::put('/branches/{branch}', [BranchController::class, 'update']);
        Route::put('/employees/code-settings', [EmployeeController::class, 'updateCodeSettings']);
        // Geo-fencing: branch switch, sites, and who must punch where.
        Route::middleware('feature:geofence')->group(function () {
            Route::get('/geofences', [GeofenceController::class, 'index']);
            Route::put('/geofence/settings', [GeofenceController::class, 'master']);
            Route::put('/branches/{branch}/geofence', [GeofenceController::class, 'settings']);
            Route::post('/branches/{branch}/geo-sites', [GeofenceController::class, 'storeSite']);
            Route::put('/geo-sites/{site}', [GeofenceController::class, 'updateSite']);
            Route::delete('/geo-sites/{site}', [GeofenceController::class, 'destroySite']);
            Route::get('/geofence/employees', [GeofenceController::class, 'employees']);
            Route::post('/geofence/employees', [GeofenceController::class, 'assign']);
        });
        Route::delete('/branches/{branch}', [BranchController::class, 'destroy']);
        Route::post('/quick-setup', [QuickSetupController::class, 'seed']);
        Route::get('/industry-templates', [QuickSetupController::class, 'templates']);
    });

    Route::get('/departments', [DepartmentController::class, 'index']);
    Route::get('/departments/{department}', [DepartmentController::class, 'show']);
    Route::get('/designations', [DesignationController::class, 'index']);
    Route::get('/designations/{designation}', [DesignationController::class, 'show']);
    Route::get('/work-locations', [WorkLocationController::class, 'index']);
    Route::middleware('permission:departments.manage')->group(function () {
        Route::post('/departments', [DepartmentController::class, 'store']);
        Route::put('/departments/{department}', [DepartmentController::class, 'update']);
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy']);
        Route::post('/designations', [DesignationController::class, 'store']);
        Route::put('/designations/{designation}', [DesignationController::class, 'update']);
        Route::delete('/designations/{designation}', [DesignationController::class, 'destroy']);
        Route::post('/work-locations', [WorkLocationController::class, 'store']);
        Route::put('/work-locations/{workLocation}', [WorkLocationController::class, 'update']);
        Route::delete('/work-locations/{workLocation}', [WorkLocationController::class, 'destroy']);
    });

    // ── Audit trail ───────────────────────────────────────────────────────
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit.view')->middleware('feature:audit_log');
    Route::get('/employees/{employee}/audit', [AuditLogController::class, 'employee'])->middleware('permission:employees.manage')->middleware('feature:audit_log');

    // ── Users & roles ─────────────────────────────────────────────────────
    Route::middleware('permission:users.manage')->group(function () {
        Route::get('/roles', [UserController::class, 'roles']);
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update'])->middleware('recent.auth:role');
        Route::delete('/users/{user}', [UserController::class, 'destroy']);
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->middleware(['throttle:30,1', 'recent.auth']);
        Route::post('/users/{user}/two-factor/reset', [UserController::class, 'resetTwoFactor'])->middleware(['throttle:30,1', 'recent.auth']);
        Route::post('/users/{user}/revoke-sessions', [UserController::class, 'revokeSessions'])->middleware(['throttle:30,1', 'recent.auth']);
    });
    Route::middleware('permission:roles.manage')->group(function () {
        Route::get('/roles/manage', [RoleController::class, 'index']);
        Route::get('/permissions', [RoleController::class, 'permissions']);
        Route::post('/roles', [RoleController::class, 'store'])->middleware('recent.auth');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('recent.auth');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('recent.auth');
    });

    // Plan module: biometric devices
    Route::middleware('feature:biometric')->group(function () {
        // ── Biometric integration ─────────────────────────────────────────────
        Route::middleware('permission:settings.manage')->group(function () {
            Route::get('biometric-configs', [BiometricConfigController::class, 'index']);
            Route::get('branches/{branch}/biometric-config', [BiometricConfigController::class, 'show']);
            Route::put('branches/{branch}/biometric-config', [BiometricConfigController::class, 'update']);
            Route::post('branches/{branch}/biometric-config/test', [BiometricConfigController::class, 'test'])->middleware('throttle:10,1');
        });
        Route::middleware('permission:attendance.manage|settings.manage')->group(function () {
            Route::post('branches/{branch}/biometric-config/sync', [BiometricSyncController::class, 'sync']);
            Route::get('branches/{branch}/biometric-config/logs', [BiometricSyncController::class, 'logs']);
        });
    });

    // ── Employees ─────────────────────────────────────────────────────────
    // Reads: EmployeePolicy + data scope. Writes: policy on top of the permission.
    Route::get('/employees', [EmployeeController::class, 'index']);
    Route::get('/employees/code-settings', [EmployeeController::class, 'codeSettings']);
    Route::get('/employees/{employee}', [EmployeeController::class, 'show']);
    Route::post('/employees/{employee}/avatar', [EmployeeController::class, 'uploadAvatar']);
    Route::post('/employees/{employee}/reset-password', [EmployeeController::class, 'resetPassword'])
        ->middleware(['permission:users.manage', 'throttle:30,1', 'recent.auth']);
    Route::get('/employees/{employee}/documents', [DocumentController::class, 'index']);
    Route::post('/employees/{employee}/documents', [DocumentController::class, 'upload']);
    Route::get('/employees/{employee}/documents/{media}/download', [DocumentController::class, 'download']);
    Route::delete('/employees/{employee}/documents/{media}', [DocumentController::class, 'destroy']);
    Route::middleware('permission:employees.manage')->group(function () {
        Route::post('/employees', [EmployeeController::class, 'store']);
        Route::put('/employees/{employee}', [EmployeeController::class, 'update']);
        Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy']);
    });

    // ── Exit & full-and-final settlement (from the employee screen) ─────
    Route::middleware('permission:exits.manage|exits.approve')->group(function () {
        Route::get('/employees/{employee}/exit', [ExitController::class, 'forEmployee']);
        Route::get('/exits/{exit}', [ExitController::class, 'show']);
        Route::get('/exits/{exit}/statement', [ExitController::class, 'statement'])->middleware('throttle:30,1');
        Route::get('/exits/{exit}/letter', [ExitController::class, 'letter'])->middleware('throttle:30,1');
        Route::get('/exit-settings', [ExitController::class, 'settings']);
    });
    Route::middleware('permission:exits.manage')->group(function () {
        Route::post('/employees/{employee}/exit', [ExitController::class, 'store']);
        Route::put('/exits/{exit}', [ExitController::class, 'update']);
        Route::post('/exits/{exit}/submit', [ExitController::class, 'submit']);
        Route::post('/exits/{exit}/cancel', [ExitController::class, 'cancel']);
        Route::post('/exits/{exit}/mark-paid', [ExitController::class, 'markPaid'])->middleware('recent.auth');
    });
    Route::middleware('permission:exits.approve')->group(function () {
        Route::post('/exits/{exit}/approve', [ExitController::class, 'approve'])->middleware('recent.auth');
        Route::post('/exits/{exit}/reject', [ExitController::class, 'reject'])->middleware('recent.auth');
    });
    Route::put('/exit-settings', [ExitController::class, 'updateSettings'])->middleware('permission:settings.manage');

    // ── Holidays & shifts ─────────────────────────────────────────────────
    Route::get('holidays', [HolidayController::class, 'index']);
    Route::get('holidays/{holiday}', [HolidayController::class, 'show']);
    Route::get('shifts', [ShiftController::class, 'index']);
    Route::get('shifts/{shift}', [ShiftController::class, 'show']);
    Route::get('employees/{employee}/shift-assignments', [ShiftController::class, 'employeeAssignments']);
    Route::get('shift-rosters', [ShiftController::class, 'rosterIndex']);
    Route::get('shift-rosters/{roster}', [ShiftController::class, 'rosterShow']);
    Route::get('shift-swaps', [ShiftSwapController::class, 'index'])->middleware('feature:shift_swaps');
    Route::get('shift-swaps/colleagues', [ShiftSwapController::class, 'colleagues'])->middleware('feature:shift_swaps');
    Route::post('shift-swaps', [ShiftSwapController::class, 'store'])->middleware('feature:shift_swaps');
    Route::post('shift-swaps/{swap}/respond', [ShiftSwapController::class, 'respond'])->middleware('feature:shift_swaps');
    Route::post('shift-swaps/{swap}/cancel', [ShiftSwapController::class, 'cancel'])->middleware('feature:shift_swaps');
    Route::middleware('permission:shifts.manage')->group(function () {
        Route::post('holidays', [HolidayController::class, 'store']);
        Route::put('holidays/{holiday}', [HolidayController::class, 'update']);
        Route::delete('holidays/{holiday}', [HolidayController::class, 'destroy']);
        Route::post('shifts', [ShiftController::class, 'store']);
        Route::put('shifts/{shift}', [ShiftController::class, 'update']);
        Route::delete('shifts/{shift}', [ShiftController::class, 'destroy']);
        Route::post('shifts/{shift}/assign', [ShiftController::class, 'assignToEmployee']);
        Route::post('shifts/{shift}/assign-bulk', [ShiftController::class, 'assignBulk']);
        Route::post('shift-rosters', [ShiftController::class, 'rosterStore']);
        Route::put('shift-swaps/{swap}', [ShiftSwapController::class, 'update'])->middleware('feature:shift_swaps');
        Route::post('shift-swaps/{swap}/approve', [ShiftSwapController::class, 'approve'])->middleware('feature:shift_swaps');
        Route::post('shift-swaps/{swap}/reject', [ShiftSwapController::class, 'reject'])->middleware('feature:shift_swaps');
    });

    // ── Attendance ────────────────────────────────────────────────────────
    // Static paths before the {attendance} wildcard.
    Route::post('attendance/check-in', [AttendanceController::class, 'checkIn']);
    Route::post('attendance/check-out', [AttendanceController::class, 'checkOut']);
    Route::get('attendance/regularizations', [RegularizationController::class, 'index']);
    Route::post('attendance/regularizations', [RegularizationController::class, 'store']);
    Route::middleware('permission:leaves.approve')->group(function () {
        Route::post('attendance/regularizations/{regularization}/approve', [RegularizationController::class, 'approve']);
        Route::post('attendance/regularizations/{regularization}/reject', [RegularizationController::class, 'reject']);
    });
    Route::middleware('permission:attendance.view|attendance.manage')->group(function () {
        Route::get('attendance/day-summary', [AttendanceController::class, 'daySummary']);
        Route::get('attendance/reports/summary', [AttendanceReportController::class, 'summary']);
        Route::get('attendance/reports/summary/export', [AttendanceReportController::class, 'summaryExport']);
        Route::get('attendance/reports/daily', [AttendanceReportController::class, 'daily']);
        Route::get('attendance/reports/daily/export', [AttendanceReportController::class, 'dailyExport']);
        Route::get('attendance/reports/monthly-punches', [AttendanceReportController::class, 'monthlyPunches']);
        Route::get('attendance/reports/monthly-punches/export', [AttendanceReportController::class, 'monthlyPunchesExport']);
        Route::get('attendance/reports/muster-roll', [AttendanceReportController::class, 'musterRoll']);
        // Unified reports: one engine, any date range, CSV / PDF export.
        Route::get('attendance/report-options', [AttendanceReportController::class, 'options']);
        Route::get('attendance/report/{type}', [AttendanceReportController::class, 'report'])->where('type', '[a-z_]+');
        Route::get('attendance/report/{type}/export', [AttendanceReportController::class, 'export'])->where('type', '[a-z_]+');
        Route::get('attendance/exceptions', [AttendanceExceptionController::class, 'index']);
        // The mobile app's "Team today": strength, leave, and where each punch came from.
        Route::get('team/today', [TeamTodayController::class, 'show']);
    });
    Route::post('attendance/manual', [AttendanceController::class, 'manualUpsert'])->middleware('permission:attendance.manage');

    // Shop punch devices (shared phone / tablet) and punch PINs.
    Route::middleware('permission:settings.manage|attendance.manage')->group(function () {
        Route::get('kiosk-devices', [KioskController::class, 'index']);
        Route::post('kiosk-devices', [KioskController::class, 'store']);
        Route::post('kiosk-devices/{device}/code', [KioskController::class, 'code']);
        Route::delete('kiosk-devices/{device}', [KioskController::class, 'destroy']);
    });
    Route::get('me/kiosk-pin', [KioskController::class, 'myPin']);
    Route::put('me/kiosk-pin', [KioskController::class, 'setMyPin'])->middleware('throttle:10,1');
    Route::put('employees/{employee}/kiosk-pin', [KioskController::class, 'setEmployeePin'])
        ->middleware(['permission:attendance.manage|employees.manage', 'throttle:30,1']);

    // Team coverage: who's in vs each team's minimum, the coming days, and leave impact.
    Route::middleware('permission:attendance.view|attendance.manage|leaves.approve')->group(function () {
        Route::get('coverage/today', [CoverageController::class, 'today']);
        Route::get('coverage/forecast', [CoverageController::class, 'forecast']);
        Route::get('coverage/rules', [CoverageController::class, 'rules']);
        Route::get('leaves/{leave}/coverage', [CoverageController::class, 'leaveImpact']);
    });
    Route::middleware('permission:attendance.manage')->group(function () {
        Route::post('coverage/rules', [CoverageController::class, 'store']);
        Route::put('coverage/rules/{rule}', [CoverageController::class, 'update']);
        Route::delete('coverage/rules/{rule}', [CoverageController::class, 'destroy']);
    });
    Route::post('attendance/reprocess', [AttendanceProcessingController::class, 'reprocess'])->middleware('permission:attendance.manage');
    Route::middleware('permission:attendance.view|attendance.manage')->group(function () {
        Route::get('raw-punches', [AttendanceProcessingController::class, 'index']);
        Route::get('raw-punches/unmatched-codes', [AttendanceProcessingController::class, 'unmatchedCodes']);
    });
    Route::post('employees/{employee}/map-device-code', [AttendanceProcessingController::class, 'mapDeviceCode'])
        ->middleware('permission:attendance.manage|employees.manage');

    // Roster
    Route::get('rosters/grid', [RosterController::class, 'grid'])->middleware('permission:attendance.view|shifts.manage')->middleware('feature:shifts');
    Route::middleware(['permission:shifts.manage', 'feature:shifts'])->group(function () {
        Route::put('rosters/grid', [RosterController::class, 'save']);
        Route::post('rosters/copy-week', [RosterController::class, 'copyWeek']);
        Route::put('rosters/weekly-offs', [RosterController::class, 'weeklyOffs']);
    });
    Route::get('attendance', [AttendanceController::class, 'index']);
    Route::get('attendance/{attendance}', [AttendanceController::class, 'show']);

    // ── Leave ─────────────────────────────────────────────────────────────
    Route::get('leave-types', [LeaveTypeController::class, 'index']);
    Route::get('leave-types/{leave_type}', [LeaveTypeController::class, 'show']);
    Route::middleware('permission:leaves.manage')->group(function () {
        Route::post('leave-types', [LeaveTypeController::class, 'store']);
        Route::put('leave-types/{leave_type}', [LeaveTypeController::class, 'update']);
        Route::delete('leave-types/{leave_type}', [LeaveTypeController::class, 'destroy']);
        Route::post('leave-balances/adjust', [LeaveBalanceController::class, 'adjust']);
        Route::post('leave-balances/recalculate', [LeaveBalanceController::class, 'recalculate']);
    });
    // Balances: own (or visible employees') via summary / transactions; everyone's for HR.
    Route::get('leave-balances', [LeaveBalanceController::class, 'index']);
    Route::get('leave-balances/summary', [LeaveBalanceController::class, 'summary']);
    Route::get('leave-balances/overview', [LeaveBalanceController::class, 'overview'])
        ->middleware('permission:leaves.view|leaves.approve|leaves.manage');
    Route::get('leave-balances/{balance}/transactions', [LeaveBalanceController::class, 'transactions']);
    // Static paths before the {leave} wildcard.
    Route::get('leaves', [LeaveController::class, 'index']);
    Route::get('leaves/quote', [LeaveController::class, 'quote']);
    Route::get('leaves/calendar', [LeaveController::class, 'calendar']);
    Route::get('leaves/export', [LeaveController::class, 'export'])
        ->middleware('permission:leaves.view|leaves.manage|reports.view');
    Route::post('leaves', [LeaveController::class, 'store']);
    Route::get('leaves/{leave}', [LeaveController::class, 'show']);
    Route::get('leaves/{leave}/attachment', [LeaveController::class, 'attachment']);
    Route::post('leaves/{leave}/cancel', [LeaveController::class, 'cancel']);
    Route::middleware('permission:leaves.approve')->group(function () {
        Route::post('leaves/{leave}/approve', [LeaveController::class, 'approve']);
        Route::post('leaves/{leave}/reject', [LeaveController::class, 'reject']);
    });

    // ── Approvals ─────────────────────────────────────────────────────────
    Route::get('approvals/count', [ApprovalController::class, 'count']);
    Route::get('approvals', [ApprovalController::class, 'index'])->middleware('permission:leaves.approve|exits.approve');
    // Approval hierarchy: HR can see it, but only Branch Heads / the Owner (settings.manage) change who approves.
    Route::get('approval-flows', [ApprovalFlowController::class, 'index'])->middleware('permission:settings.manage|leaves.manage');
    Route::put('approval-flows/{branch}/{module}', [ApprovalFlowController::class, 'update'])->middleware('permission:settings.manage');

    // ── Statutory compliance (finalized payroll → PF / ESI / PT / TDS files) ──
    Route::middleware(['permission:payroll.view|payroll.manage|reports.view', 'feature:statutory'])->group(function () {
        Route::get('compliance/summary', [ComplianceController::class, 'summary']);
        Route::get('compliance/form16', [ComplianceController::class, 'form16List']);
        Route::get('compliance/form16/pdf', [ComplianceController::class, 'form16']);
        Route::get('compliance/{report}/preview', [ComplianceController::class, 'preview']);
        Route::get('compliance/{report}/download', [ComplianceController::class, 'download']);
    });

    // ── Subscription & billing (the organisation's own) ───────────────────
    Route::middleware('permission:billing.manage')->group(function () {
        Route::get('billing', [BillingController::class, 'show']);
        Route::post('billing/plan', [BillingController::class, 'choosePlan']);
        Route::post('billing/cancel', [BillingController::class, 'cancel']);
        Route::post('billing/resume', [BillingController::class, 'resume']);
        Route::post('billing/license', [BillingController::class, 'redeemLicense'])->middleware('throttle:10,1');
        Route::put('billing/autopay', [BillingController::class, 'setAutopay']);
        Route::put('billing/details', [BillingController::class, 'updateDetails']);
        Route::get('billing/invoices', [BillingController::class, 'invoices']);
        Route::get('billing/invoices/{invoice}/pdf', [BillingController::class, 'invoicePdf']);
        Route::post('billing/invoices/{invoice}/pay', [BillingController::class, 'pay']);
        Route::post('billing/invoices/{invoice}/checkout', [BillingController::class, 'checkout']);
        Route::post('billing/payments/verify', [BillingController::class, 'verifyPayment']);
        Route::post('billing/payments/failed', [BillingController::class, 'paymentFailed']);
    });

    // ── Customer enquiries (optional module) ─────────────────────────────
    Route::middleware('permission:settings.manage')->group(function () {
        Route::get('enquiries/settings', [EnquiryController::class, 'settings']);
        Route::put('enquiries/settings', [EnquiryController::class, 'updateSettings']);
    });
    Route::middleware('feature:enquiries')->group(function () {
        Route::get('enquiries', [EnquiryController::class, 'index']);
        Route::get('enquiries/staff', [EnquiryController::class, 'staff']);
        Route::post('enquiries', [EnquiryController::class, 'store'])->middleware('throttle:60,1');
        Route::post('enquiries/transfer', [EnquiryController::class, 'transfer'])->middleware('throttle:60,1');
        Route::post('enquiries/give-back', [EnquiryController::class, 'giveBack'])->middleware('throttle:60,1');
        Route::get('enquiries/campaigns', [EnquiryController::class, 'campaigns']);
        Route::middleware('permission:enquiries.manage')->group(function () {
            Route::get('enquiries/report', [EnquiryDataController::class, 'report']);
            Route::get('enquiries/export', [EnquiryDataController::class, 'export'])->middleware('throttle:20,1');
            Route::post('enquiries/import', [EnquiryDataController::class, 'import'])->middleware('throttle:10,1');
        });
        Route::get('enquiries/performance', [EnquiryDataController::class, 'performance']);
        Route::get('enquiries/deals', [EnquiryDealController::class, 'index']);
        Route::post('enquiries/{enquiry}/deals', [EnquiryDealController::class, 'store'])->whereNumber('enquiry');
        Route::put('enquiries/deals/{deal}', [EnquiryDealController::class, 'update'])->whereNumber('deal');
        Route::get('enquiries/{enquiry}', [EnquiryController::class, 'show'])->whereNumber('enquiry');
        Route::put('enquiries/{enquiry}', [EnquiryController::class, 'update'])->whereNumber('enquiry');
    });

    // ── Employee care: helpdesk & announcements ──────────────────────────
    Route::middleware('feature:helpdesk')->group(function () {
        Route::get('helpdesk/meta', [HelpdeskController::class, 'meta']);
        Route::get('helpdesk/tickets', [HelpdeskController::class, 'index']);
        Route::post('helpdesk/tickets', [HelpdeskController::class, 'store'])->middleware('throttle:20,1');
        Route::get('helpdesk/tickets/{ticket}', [HelpdeskController::class, 'show']);
        Route::post('helpdesk/tickets/{ticket}/messages', [HelpdeskController::class, 'reply'])->middleware('throttle:60,1');
        Route::put('helpdesk/tickets/{ticket}', [HelpdeskController::class, 'update'])->middleware('permission:helpdesk.manage');
        Route::post('helpdesk/tickets/{ticket}/rate', [HelpdeskController::class, 'rate']);
    });

    Route::get('announcements', [AnnouncementController::class, 'feed']);
    Route::post('announcements/{announcement}/read', [AnnouncementController::class, 'read'])->whereNumber('announcement');
    Route::post('announcements/{announcement}/acknowledge', [AnnouncementController::class, 'acknowledge'])->whereNumber('announcement');
    Route::middleware('permission:announcements.manage')->group(function () {
        Route::get('announcements/manage', [AnnouncementController::class, 'index']);
        Route::post('announcements', [AnnouncementController::class, 'store']);
        Route::put('announcements/{announcement}', [AnnouncementController::class, 'update']);
        Route::delete('announcements/{announcement}', [AnnouncementController::class, 'destroy']);
        Route::get('announcements/{announcement}/readers', [AnnouncementController::class, 'readers']);
    });

    // ── Notifications ─────────────────────────────────────────────────────
    // Everyone: their own bell and channel preferences.
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::get('me/home', [EmployeeHomeController::class, 'show']);
    Route::post('me/devices', [DeviceTokenController::class, 'store'])->middleware('throttle:20,1');
    Route::delete('me/devices', [DeviceTokenController::class, 'destroy']);
    Route::put('me/profile', [MyProfileController::class, 'update']);
    Route::get('me/notification-preferences', [NotificationController::class, 'preferences']);
    Route::put('me/notification-preferences', [NotificationController::class, 'updatePreferences']);
    Route::middleware('permission:notifications.manage')->group(function () {
        Route::get('notification-settings', [NotificationSettingController::class, 'show']);
        Route::put('notification-settings', [NotificationSettingController::class, 'update']);
        Route::post('notification-settings/test', [NotificationSettingController::class, 'test'])->middleware('throttle:10,1');
        Route::get('notification-settings/daily-summary', [NotificationSettingController::class, 'dailySummary']);
        Route::put('notification-settings/daily-summary', [NotificationSettingController::class, 'updateDailySummary']);
        Route::post('notification-settings/daily-summary/send', [NotificationSettingController::class, 'sendDailySummary'])->middleware('throttle:5,1');
        Route::get('notification-logs', [NotificationSettingController::class, 'logs']);
    });

    // ── Overtime ──────────────────────────────────────────────────────────
    Route::get('overtime-rules', [OvertimeRuleController::class, 'index']);
    Route::get('overtime-rules/{overtime_rule}', [OvertimeRuleController::class, 'show']);
    Route::middleware('permission:payroll.manage|shifts.manage')->group(function () {
        Route::post('overtime-rules', [OvertimeRuleController::class, 'store']);
        Route::put('overtime-rules/{overtime_rule}', [OvertimeRuleController::class, 'update']);
        Route::delete('overtime-rules/{overtime_rule}', [OvertimeRuleController::class, 'destroy']);
    });
    Route::get('overtime-requests', [OvertimeRequestController::class, 'index']);
    Route::post('overtime-requests', [OvertimeRequestController::class, 'store']);
    Route::get('overtime-requests/{request}', [OvertimeRequestController::class, 'show']);
    Route::middleware('permission:leaves.approve')->group(function () {
        Route::post('overtime-requests/{request}/approve', [OvertimeRequestController::class, 'approve']);
        Route::post('overtime-requests/{request}/reject', [OvertimeRequestController::class, 'reject']);
    });

    // Plan module: payroll
    Route::middleware('feature:payroll')->group(function () {
        // ── Salary & payroll ──────────────────────────────────────────────────
        // Salary structures: the controller applies EmployeePolicy::viewSalary,
        // so employees can read their own.
        Route::get('salary-components', [SalaryComponentController::class, 'index']);
        Route::get('salary-components/{salary_component}', [SalaryComponentController::class, 'show']);
        Route::get('salary-structures', [SalaryStructureController::class, 'index']);
        Route::middleware('permission:payroll.view|payroll.manage')->group(function () {
            Route::get('statutory-rules', [StatutoryRuleController::class, 'index']);
            Route::get('statutory-rules/defaults', [StatutoryRuleController::class, 'defaults']);
            Route::get('statutory-rules/{statutory_rule}', [StatutoryRuleController::class, 'show']);
            Route::get('payroll-runs', [PayrollRunController::class, 'index']);
            Route::get('payroll-runs/{run}', [PayrollRunController::class, 'show']);
            Route::get('payroll-runs/{run}/status', [PayrollRunController::class, 'status']);
            Route::get('payroll-runs/{run}/adjustments', [PayrollAdjustmentController::class, 'index']);
            Route::get('payroll-runs/{run}/register', [PayrollRunController::class, 'register']);
            Route::get('payroll-runs/{run}/variance', [PayrollRunController::class, 'variance']);
            Route::get('payroll/summary', [PayrollRunController::class, 'summary']);
            Route::get('payroll-groups', [PayrollGroupController::class, 'index']);
            Route::get('payroll-groups/{group}/members', [PayrollGroupController::class, 'members']);
        });
        Route::middleware('permission:payroll.manage')->group(function () {
            Route::post('salary-components', [SalaryComponentController::class, 'store']);
            Route::put('salary-components/{salary_component}', [SalaryComponentController::class, 'update']);
            Route::delete('salary-components/{salary_component}', [SalaryComponentController::class, 'destroy']);
            Route::post('salary-structures', [SalaryStructureController::class, 'store']);
            Route::put('salary-structures/{structure}', [SalaryStructureController::class, 'update']);
            Route::delete('salary-structures/{structure}', [SalaryStructureController::class, 'destroy']);
            Route::post('employees/{employee}/salary/from-gross', [SalaryStructureController::class, 'fromGross']);
            Route::get('staff-salaries', [SalaryStructureController::class, 'staff']);
            Route::post('staff-salaries', [SalaryStructureController::class, 'bulkFromGross']);
            Route::get('staff-salaries/template', [SalaryStructureController::class, 'template']);
            Route::post('staff-salaries/read-file', [SalaryStructureController::class, 'readFile'])->middleware('throttle:20,1');
            Route::post('statutory-rules', [StatutoryRuleController::class, 'store']);
            Route::put('statutory-rules/{statutory_rule}', [StatutoryRuleController::class, 'update']);
            Route::delete('statutory-rules/{statutory_rule}', [StatutoryRuleController::class, 'destroy']);

            Route::post('payroll-runs', [PayrollRunController::class, 'store']);
            Route::post('payroll-groups', [PayrollGroupController::class, 'store']);
            Route::put('payroll-groups/{group}', [PayrollGroupController::class, 'update']);
            Route::delete('payroll-groups/{group}', [PayrollGroupController::class, 'destroy']);
            Route::post('payroll-groups/{group}/members', [PayrollGroupController::class, 'addMembers']);
            Route::delete('payroll-groups/{group}/members', [PayrollGroupController::class, 'removeMembers']);
            Route::delete('payroll-runs/{run}', [PayrollRunController::class, 'destroy']);
            Route::post('payroll-runs/{run}/run', [PayrollRunController::class, 'run']);
            Route::get('payroll-runs/{run}/preview', [PayrollRunController::class, 'preview']);
            Route::get('payroll-runs/{run}/bank-export', [PayrollRunController::class, 'bankExport'])->middleware('recent.auth');
            Route::post('payroll-runs/{run}/adjustments', [PayrollAdjustmentController::class, 'store']);
            Route::post('payroll-runs/{run}/adjustments/bulk', [PayrollAdjustmentController::class, 'bulkStore']);
            Route::put('payroll-adjustments/{adjustment}', [PayrollAdjustmentController::class, 'update']);
            Route::delete('payroll-adjustments/{adjustment}', [PayrollAdjustmentController::class, 'destroy']);
        });

        // Maker / checker: payroll.manage prepares a run, payroll.finalize publishes it.
        Route::middleware('permission:payroll.finalize')->group(function () {
            Route::post('payroll-runs/{run}/finalize', [PayrollRunController::class, 'finalize'])->middleware('recent.auth');
            Route::post('payroll-runs/{run}/reopen', [PayrollRunController::class, 'reopen'])->middleware('recent.auth');
            Route::post('payroll-runs/{run}/mark-paid', [PayrollRunController::class, 'markPaid']);
        });

        // Payslips: own payslips for everyone; others need payroll.view (enforced in controller).
        // Loans & salary advances: own for everyone (controller narrows), manage with payroll.manage.
        // Salary advance requests: employees ask, the branch's "salary_advance" approval flow decides
        // (→ an advance payroll recovers). The workflow checks who may act on the current step.
        Route::get('salary-advances', [SalaryAdvanceController::class, 'index']);
        Route::post('salary-advances', [SalaryAdvanceController::class, 'store'])->middleware('throttle:10,1');
        Route::post('salary-advances/{advance}/cancel', [SalaryAdvanceController::class, 'cancel']);
        Route::middleware('permission:leaves.approve')->group(function () {
            Route::post('salary-advances/{advance}/approve', [SalaryAdvanceController::class, 'approve']);
            Route::post('salary-advances/{advance}/reject', [SalaryAdvanceController::class, 'reject']);
        });
        // Incentives: payroll.manage enters a month's lines; the branch's "incentive" flow approves them.
        Route::get('incentives', [IncentiveController::class, 'index'])->middleware('permission:payroll.manage|leaves.approve');
        Route::middleware('permission:payroll.manage')->group(function () {
            Route::post('incentives', [IncentiveController::class, 'store'])->middleware('throttle:30,1');
            Route::delete('incentives/{incentive}', [IncentiveController::class, 'destroy']);
        });
        Route::middleware('permission:leaves.approve')->group(function () {
            Route::post('incentives/approve-all', [IncentiveController::class, 'approveAll']);
            Route::post('incentives/{incentive}/approve', [IncentiveController::class, 'approve']);
            Route::post('incentives/{incentive}/reject', [IncentiveController::class, 'reject']);
        });
        Route::post('payroll-runs/{run}/send-payslips', [PayrollRunController::class, 'sendPayslips'])
            ->middleware(['permission:payroll.manage', 'throttle:10,1']);

        Route::get('loans', [LoanController::class, 'index']);
        Route::get('loans/{loan}', [LoanController::class, 'show'])->whereNumber('loan');
        Route::middleware('permission:payroll.manage')->group(function () {
            Route::post('loans/quote', [LoanController::class, 'quote']);
            Route::post('loans', [LoanController::class, 'store']);
            Route::put('loans/{loan}', [LoanController::class, 'update']);
            Route::post('loans/{loan}/repay', [LoanController::class, 'repay']);

            Route::get('payroll/bonus', [BonusArrearsController::class, 'bonus']);
            Route::post('payroll/bonus/apply', [BonusArrearsController::class, 'applyBonus']);
            Route::get('payroll/arrears', [BonusArrearsController::class, 'arrears']);
            Route::post('payroll/arrears/apply', [BonusArrearsController::class, 'applyArrears']);

            Route::middleware('feature:tax_declarations')->group(function () {
                Route::get('tax-declarations', [TaxDeclarationController::class, 'index']);
                Route::post('tax-declarations/{declaration}/review', [TaxDeclarationController::class, 'review']);
                Route::post('tax-declarations/{declaration}/reopen', [TaxDeclarationController::class, 'reopen']);
            });
        });

        // Income-tax declaration: the employee's own.
        Route::middleware('feature:tax_declarations')->group(function () {
            Route::get('me/tax-declaration', [TaxDeclarationController::class, 'mine']);
            Route::post('me/tax-declaration/preview', [TaxDeclarationController::class, 'preview']);
            Route::put('me/tax-declaration', [TaxDeclarationController::class, 'save']);
        });
        Route::get('me/form16', [ComplianceController::class, 'myForm16']);

        Route::get('payslips', [PayslipController::class, 'index']);
        Route::get('payslips/{payslip}', [PayslipController::class, 'show']);
        Route::get('payslips/{payslip}/pdf', [PayslipController::class, 'pdf']);
    });

    // Plan module: letters & certificates
    Route::middleware('feature:certificates')->group(function () {
        // ── Certificates ──────────────────────────────────────────────────────
        Route::get('/certificate-tokens', [CertificateTokenController::class, 'index']);
        Route::get('certificate-templates', [CertificateTemplateController::class, 'index']);
        Route::get('certificate-templates/{template}', [CertificateTemplateController::class, 'show']);
        Route::get('certificate-requests', [CertificateRequestController::class, 'index']);
        Route::post('certificate-requests', [CertificateRequestController::class, 'store']);
        Route::get('certificate-requests/{request}', [CertificateRequestController::class, 'show']);
        Route::get('issued-certificates', [IssuedCertificateController::class, 'index']);
        Route::get('issued-certificates/{certificate}', [IssuedCertificateController::class, 'show']);
        Route::get('issued-certificates/{certificate}/pdf', [IssuedCertificateController::class, 'pdf']);
        Route::middleware('permission:certificates.manage')->group(function () {
            Route::post('certificate-templates', [CertificateTemplateController::class, 'store']);
            Route::put('certificate-templates/{template}', [CertificateTemplateController::class, 'update']);
            Route::delete('certificate-templates/{template}', [CertificateTemplateController::class, 'destroy']);
            Route::post('certificate-templates/{template}/publish', [CertificateTemplateController::class, 'publish']);
            Route::post('certificate-templates/{template}/clone', [CertificateTemplateController::class, 'clone']);
            Route::post('certificate-requests/{request}/approve', [CertificateRequestController::class, 'approve']);
            Route::post('certificate-requests/{request}/reject', [CertificateRequestController::class, 'reject']);
        });
    });
});

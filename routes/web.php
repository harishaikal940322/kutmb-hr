<?php

use App\Http\Controllers\AnnualLeaveAdjustmentController;
use App\Http\Controllers\AnnualLeaveController;
use App\Http\Controllers\AnnualLeavePromotionController;
use App\Http\Controllers\AnnualLeaveOperationsController;
use App\Http\Controllers\AnnualLeaveWorkflowController;
use App\Http\Controllers\ApprovalOfficeController;
use App\Http\Controllers\EmployeeAccountLinkController;
use App\Http\Controllers\EmployeeAssignmentController;
use App\Http\Controllers\EmployeeFoundationController;
use App\Http\Controllers\EmployeePromotionController;
use App\Http\Controllers\EmployeeSelfProfileController;
use App\Http\Controllers\IdentityMenuAccessController;
use App\Http\Controllers\IdentityPermissionController;
use App\Http\Controllers\IdentityRoleController;
use App\Http\Controllers\KeycloakController;
use App\Http\Controllers\LeaveCalendarDraftController;
use App\Http\Controllers\LeavePolicyDraftController;
use App\Http\Controllers\CorrectionDeadlinePolicyController;
use App\Http\Controllers\CorrectionRecoveryController;
use App\Http\Controllers\LeaveSessionSimulationController;
use App\Http\Controllers\LeaveSettlementController;
use App\Http\Controllers\LocalSystemAdminBootstrapController;
use App\Http\Controllers\MfaController;
use App\Http\Controllers\OrganizationReferenceController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UserAdministrationController;
use App\Http\Controllers\UserDirectoryController;
use App\Http\Middleware\EnsureLocalHrDevelopment;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/auth/keycloak', [KeycloakController::class, 'redirect'])->name('keycloak.redirect');
    Route::get('/auth/keycloak/callback', [KeycloakController::class, 'callback'])->name('keycloak.callback');
});

Route::get('register', [LocalSystemAdminBootstrapController::class, 'create'])
    ->name('register');
Route::get('register/mfa-qr-code', [LocalSystemAdminBootstrapController::class, 'qrCode'])
    ->middleware('throttle:10,1')
    ->name('register.mfa.qr-code');
Route::post('register', [LocalSystemAdminBootstrapController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('register.store');

Route::middleware(['auth', 'active-account'])->group(function () {
    Route::get('security/mfa/setup', [MfaController::class, 'show'])
        ->name('mfa.setup');
    Route::get('security/mfa/qr-code', [MfaController::class, 'qrCode'])
        ->middleware('password.confirm')
        ->name('mfa.setup.qr-code');
    Route::post('security/mfa/setup', [MfaController::class, 'start'])
        ->middleware('password.confirm')
        ->name('mfa.setup.start');
    Route::post('security/mfa/confirm', [MfaController::class, 'confirm'])
        ->middleware('password.confirm')
        ->name('mfa.setup.confirm');
});

Route::middleware(['protected', 'can:iam.rbac.manage'])
    ->prefix('administration/access')
    ->name('iam.')
    ->group(function (): void {
        Route::get('roles', [IdentityRoleController::class, 'index'])->name('roles.index');
        Route::get('roles/create', [IdentityRoleController::class, 'create'])->name('roles.create');
        Route::post('roles', [IdentityRoleController::class, 'store'])->name('roles.store');
        Route::patch('roles/{role}', [IdentityRoleController::class, 'update'])->name('roles.update');
        Route::delete('roles/{role}', [IdentityRoleController::class, 'destroy'])->name('roles.destroy');
        Route::get('permissions', IdentityPermissionController::class)->name('permissions.index');
        Route::get('menus', [IdentityMenuAccessController::class, 'index'])->name('menus.index');
        Route::put('menus', [IdentityMenuAccessController::class, 'update'])->name('menus.update');
    });

Route::middleware('protected')->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
    Route::get('profile', [ProfileController::class, 'show'])->name('profile');
    Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('users', UserDirectoryController::class)
        ->middleware('user-directory-preview')
        ->name('users.index');
    Route::middleware(['user-directory-preview', 'can:iam.rbac.manage'])->group(function (): void {
        Route::post('users', [UserAdministrationController::class, 'store'])->name('users.store');
        Route::patch('users/{user}/profile', [UserAdministrationController::class, 'updateProfile'])->whereNumber('user')->name('users.profile.update');
        Route::put('users/{user}/roles', [UserAdministrationController::class, 'updateRoles'])->whereNumber('user')->name('users.roles.update');
        Route::patch('users/{user}/status', [UserAdministrationController::class, 'updateStatus'])->whereNumber('user')->name('users.status.update');
    });
});

Route::middleware(['protected', EnsureLocalHrDevelopment::class])->prefix('leave/annual')->group(function (): void {
    Route::get('/promotions', [AnnualLeavePromotionController::class, 'index'])->name('leave.annual.promotions');
    Route::get('/promotions/create', [AnnualLeavePromotionController::class, 'create'])->name('leave.annual.promotions.create');
    Route::post('/promotions', [AnnualLeavePromotionController::class, 'store'])->name('leave.annual.promotions.store');
    Route::get('/promotions/{promotion}', [AnnualLeavePromotionController::class, 'show'])
        ->whereNumber('promotion')->name('leave.annual.promotions.show');
    Route::post('/promotions/{promotion}/{step}', [AnnualLeavePromotionController::class, 'advance'])
        ->whereNumber('promotion')->whereIn('step', ['validate', 'calculate', 'cap', 'prepare', 'approve', 'reject'])
        ->name('leave.annual.promotions.advance');
    Route::get('/settlements', [LeaveSettlementController::class, 'index'])->name('leave.annual.settlements');
    Route::post('/settlements', [LeaveSettlementController::class, 'store'])->middleware('permission:leave.settlement.prepare')->name('leave.annual.settlements.store');
    Route::post('/settlements/{settlement}/start', [LeaveSettlementController::class, 'start'])->whereNumber('settlement')->middleware('permission:leave.settlement.confirm')->name('leave.annual.settlements.start');
    Route::post('/settlements/{settlement}/evidence', [LeaveSettlementController::class, 'evidence'])->whereNumber('settlement')->middleware('permission:leave.settlement.prepare')->name('leave.annual.settlements.evidence');
    Route::post('/settlements/{settlement}/confirm', [LeaveSettlementController::class, 'confirm'])->whereNumber('settlement')->middleware('permission:leave.settlement.confirm')->name('leave.annual.settlements.confirm');
    Route::get('/adjustments', [AnnualLeaveAdjustmentController::class, 'index'])->name('leave.annual.adjustments');
    Route::post('/adjustments/batches/preview', [AnnualLeaveAdjustmentController::class, 'previewBatch'])->middleware('permission:leave.adjustment.prepare')->name('leave.annual.adjustments.batches.preview');
    Route::post('/adjustments/batches', [AnnualLeaveAdjustmentController::class, 'storeBatch'])->middleware('permission:leave.adjustment.prepare')->name('leave.annual.adjustments.batches.store');
    Route::post('/adjustments/batches/{batch}/decision', [AnnualLeaveAdjustmentController::class, 'decideBatch'])->whereNumber('batch')->middleware('permission:leave.adjustment.decide')->name('leave.annual.adjustments.batches.decide');
    Route::post('/adjustments/special', [AnnualLeaveAdjustmentController::class, 'prepareSpecial'])->middleware('permission:leave.adjustment.prepare')->name('leave.annual.adjustments.special');
    Route::post('/adjustments', [AnnualLeaveAdjustmentController::class, 'store'])->middleware('permission:leave.adjustment.prepare')->name('leave.annual.adjustments.store');
    Route::post('/adjustments/{adjustment}/decision', [AnnualLeaveAdjustmentController::class, 'decide'])->whereNumber('adjustment')->middleware('permission:leave.adjustment.decide')->name('leave.annual.adjustments.decide');
    Route::get('/exit-planning', [\App\Http\Controllers\StaffExitPlanningController::class, 'show'])->middleware('permission:leave.request.self')->name('leave.annual.exit-planning');
    Route::get('/ledger', [AnnualLeaveOperationsController::class, 'ledger'])->middleware('permission:leave.request.self')->name('leave.annual.ledger');
    Route::get('/corrections', [CorrectionRecoveryController::class, 'index'])
        ->middleware(['permission:leave.reports.view', 'permission:leave.attendance.review'])->name('leave.annual.corrections');
    Route::post('/corrections/{deadline}/recover', [CorrectionRecoveryController::class, 'recover'])->whereNumber('deadline')
        ->middleware(['permission:leave.reports.view', 'permission:leave.attendance.review'])->name('leave.annual.corrections.recover');
    Route::get('/correction-notices', [CorrectionRecoveryController::class, 'notices'])->name('leave.annual.correction-notices');
    Route::post('/correction-notices/{notice}/read', [CorrectionRecoveryController::class, 'read'])->whereNumber('notice')->name('leave.annual.correction-notices.read');
    Route::post('/el-evidence-notices/{notice}/read', [CorrectionRecoveryController::class, 'readElEvidence'])->whereNumber('notice')->name('leave.annual.el-evidence-notices.read');
    Route::post('/calendar-review-notices/{notice}/read', [CorrectionRecoveryController::class, 'readCalendarReview'])->whereNumber('notice')->name('leave.annual.calendar-review-notices.read');
    Route::post('/calendar-approved-notices/{notice}/read', [CorrectionRecoveryController::class, 'readCalendarApproved'])->whereNumber('notice')->name('leave.annual.calendar-approved-notices.read');
    Route::post('/calendar-notices/{notice}/read', [CorrectionRecoveryController::class, 'readCalendar'])->whereNumber('notice')->name('leave.annual.calendar-notices.read');
    Route::post('/transfer-notices/{notice}/read', [CorrectionRecoveryController::class, 'readTransfer'])->whereNumber('notice')->name('leave.annual.transfer-notices.read');
    Route::post('/pending-notices/{notice}/read', [CorrectionRecoveryController::class, 'readPending'])->whereNumber('notice')->name('leave.annual.pending-notices.read');
    Route::get('/el-evidence', [\App\Http\Controllers\ElEvidenceController::class, 'index'])->middleware(['permission:leave.reports.view', 'permission:leave.attendance.review'])->name('leave.annual.el-evidence');
    Route::get('/reports', [AnnualLeaveOperationsController::class, 'reports'])->middleware('permission:leave.reports.view')->name('leave.annual.reports');
    Route::post('/reports/reviews/{review}/outcome', [AnnualLeaveOperationsController::class, 'recordReviewOutcome'])->whereNumber('review')->middleware(['permission:leave.reports.view', 'permission:leave.attendance.review'])->name('leave.annual.reviews.outcome');
    Route::get('/year-end', [AnnualLeaveOperationsController::class, 'yearEnd'])->middleware('permission:leave.year-end.preview')->name('leave.annual.year-end');
    Route::post('/year-end', [AnnualLeaveOperationsController::class, 'postYearEnd'])->middleware(['permission:leave.year-end.preview', 'permission:leave.year-end.post'])->name('leave.annual.year-end.post');
    Route::post('/year-end/recover', [AnnualLeaveOperationsController::class, 'recoverYearEnd'])
        ->middleware(['permission:leave.year-end.preview', 'permission:leave.year-end.post', 'permission:leave.entitlement.credit'])
        ->name('leave.annual.year-end.recover');
    Route::get('/record', [AnnualLeaveOperationsController::class, 'record'])->middleware('permission:leave.request.record-on-behalf')->name('leave.annual.record');
    Route::post('/record', [AnnualLeaveOperationsController::class, 'submitRecord'])->middleware('permission:leave.request.record-on-behalf')->name('leave.annual.record.store');
});
Route::get('/leave/annual', AnnualLeaveController::class)
    ->middleware(['protected', EnsureLocalHrDevelopment::class])
    ->name('leave.annual.index');

Route::post('/leave/annual/entitlements/{employee}/confirm', [AnnualLeaveController::class, 'confirm'])
    ->middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.entitlement.view', 'permission:leave.entitlement.confirm'])
    ->whereNumber('employee')->name('leave.annual.entitlements.confirm');

Route::post('/leave/annual/entitlements/{employee}/tabung-rate', [AnnualLeaveController::class, 'confirmTabungRate'])
    ->middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.entitlement.view', 'permission:leave.entitlement.confirm'])
    ->whereNumber('employee')->name('leave.annual.entitlements.tabung-rate');

Route::get('/leave/annual/entitlements/{employee}/prorata', [AnnualLeaveController::class, 'previewNewHireProrata'])
    ->middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.entitlement.view', 'permission:leave.entitlement.confirm'])
    ->whereNumber('employee')->name('leave.annual.entitlements.prorata');

Route::post('/leave/annual/entitlements/{employee}/credit', [AnnualLeaveController::class, 'credit'])
    ->middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.entitlement.view', 'permission:leave.entitlement.credit'])
    ->whereNumber('employee')->name('leave.annual.entitlements.credit');

Route::get('/leave/annual/team', [AnnualLeaveWorkflowController::class, 'team'])
    ->middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.calendar.team.view'])
    ->name('leave.annual.team');

Route::middleware(['protected', EnsureLocalHrDevelopment::class])->prefix('leave/annual/requests')->group(function (): void {
    Route::post('/', [AnnualLeaveWorkflowController::class, 'store'])->name('leave.annual.requests.store');
    Route::get('/{leaveRequest}/el-evidence', [\App\Http\Controllers\ElEvidenceController::class, 'show'])->whereNumber('leaveRequest');
    Route::get('/{leaveRequest}/el-evidence/{document}/download', [\App\Http\Controllers\ElEvidenceController::class, 'download'])->whereNumber(['leaveRequest', 'document']);
    Route::post('/{leaveRequest}/el-evidence/absence', [\App\Http\Controllers\ElEvidenceController::class, 'recordAbsence'])->whereNumber('leaveRequest')->middleware(['permission:leave.reports.view','permission:leave.attendance.review']);
    Route::post('/{leaveRequest}/el-evidence/request', [\App\Http\Controllers\ElEvidenceController::class, 'ask'])->whereNumber('leaveRequest');
    Route::post('/{leaveRequest}/el-evidence/{case}/upload', [\App\Http\Controllers\ElEvidenceController::class, 'upload'])->whereNumber(['leaveRequest', 'case']);
    Route::post('/{leaveRequest}/el-evidence/{case}/close', [\App\Http\Controllers\ElEvidenceController::class, 'close'])->whereNumber(['leaveRequest', 'case']);
    Route::get('/{leaveRequest}/team-overlap', [AnnualLeaveWorkflowController::class, 'teamOverlap'])
        ->middleware('permission:leave.request.decide')->whereNumber('leaveRequest')->name('leave.annual.requests.team-overlap');
    Route::post('/{leaveRequest}/resubmit', [AnnualLeaveWorkflowController::class, 'resubmit'])
        ->whereNumber('leaveRequest')->name('leave.annual.requests.resubmit');
    Route::post('/{leaveRequest}/decision', [AnnualLeaveWorkflowController::class, 'decide'])
        ->whereNumber('leaveRequest')->name('leave.annual.requests.decide');
    Route::post('/{leaveRequest}/withdraw', [AnnualLeaveWorkflowController::class, 'withdraw'])
        ->whereNumber('leaveRequest')->name('leave.annual.requests.withdraw');
    Route::post('/{leaveRequest}/cancellation', [AnnualLeaveWorkflowController::class, 'requestCancellation'])
        ->whereNumber('leaveRequest')->name('leave.annual.requests.cancellation');
    Route::post('/{leaveRequest}/cancellation/decision', [AnnualLeaveWorkflowController::class, 'decideCancellation'])
        ->whereNumber('leaveRequest')->name('leave.annual.requests.cancellation.decide');
    Route::post('/{leaveRequest}/partial', [AnnualLeaveWorkflowController::class, 'requestPartial'])
        ->whereNumber('leaveRequest')->name('leave.annual.requests.partial');
    Route::post('/partial/{case}/verify', [AnnualLeaveWorkflowController::class, 'verifyPartial'])
        ->whereNumber('case')->name('leave.annual.requests.partial.verify');
    Route::post('/partial/{case}/decision', [AnnualLeaveWorkflowController::class, 'decidePartial'])
        ->whereNumber('case')->name('leave.annual.requests.partial.decide');
});

Route::middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:hr.organization.manage'])
    ->prefix('organization')->name('organization.')->group(function (): void {
        Route::get('references', [OrganizationReferenceController::class, 'index'])->name('references.index');
        Route::post('references/{kind}', [OrganizationReferenceController::class, 'store'])->whereIn('kind', ['units', 'categories'])->name('references.store');
        Route::patch('references/{kind}/{id}', [OrganizationReferenceController::class, 'update'])->whereIn('kind', ['units', 'categories'])->whereNumber('id')->name('references.update');
    });

Route::middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:hr.employees.view'])
    ->prefix('employees')->name('employees.')->group(function (): void {
        Route::get('/', [EmployeeFoundationController::class, 'index'])->name('index');
        Route::middleware('permission:hr.assignments.manage')->prefix('promotions')->name('promotions.')->group(function (): void {
            Route::get('/', [EmployeePromotionController::class, 'index'])->name('index');
            Route::get('/exits', [\App\Http\Controllers\EmployeeExitController::class, 'index'])->name('exits.index');
            Route::post('/exits', [\App\Http\Controllers\EmployeeExitController::class, 'store'])->middleware('permission:leave.settlement.prepare')->name('exits.store');
            Route::get('/exits/{caseId}', [\App\Http\Controllers\EmployeeExitController::class, 'show'])->whereNumber('caseId')->name('exits.show');
            Route::get('/exits/{caseId}/changes', [\App\Http\Controllers\EmployeeExitChangeController::class, 'show'])->whereNumber('caseId');
            Route::post('/exits/{caseId}/changes', [\App\Http\Controllers\EmployeeExitChangeController::class, 'store'])->middleware('permission:leave.settlement.prepare')->whereNumber('caseId');
            Route::post('/exits/{caseId}/changes/{change}/decide', [\App\Http\Controllers\EmployeeExitChangeController::class, 'decide'])->middleware('permission:leave.settlement.confirm')->whereNumber(['caseId','change']);
            Route::get('/exits/{caseId}/positive-settlement', [\App\Http\Controllers\ExitPositiveSettlementController::class, 'show'])->whereNumber('caseId');
            Route::post('/exits/{caseId}/positive-settlement', [\App\Http\Controllers\ExitPositiveSettlementController::class, 'store'])->middleware('permission:leave.settlement.prepare')->whereNumber('caseId');
            Route::post('/exits/{caseId}/positive-settlement/{payment}/decide', [\App\Http\Controllers\ExitPositiveSettlementController::class, 'decide'])->middleware('permission:leave.settlement.confirm')->whereNumber(['caseId','payment']);
            Route::get('/exits/{caseId}/final-report', [\App\Http\Controllers\ExitFinalReportController::class, 'show'])->whereNumber('caseId')->name('exits.final-report');
            Route::post('/exits/{caseId}/final-report', [\App\Http\Controllers\ExitFinalReportController::class, 'prepare'])->middleware('permission:leave.settlement.prepare')->whereNumber('caseId');
            Route::post('/exits/{caseId}/final-report/settlement', [\App\Http\Controllers\ExitFinalReportController::class, 'prepareSettlement'])->middleware('permission:leave.settlement.prepare')->whereNumber('caseId');
            Route::post('/exits/{caseId}/final-report/{report}/confirm', [\App\Http\Controllers\ExitFinalReportController::class, 'confirm'])->middleware('permission:leave.settlement.confirm')->whereNumber(['caseId','report']);
            Route::post('/exits/{caseId}/confirm', [\App\Http\Controllers\EmployeeExitController::class, 'confirm'])->middleware('permission:leave.settlement.confirm')->whereNumber('caseId')->name('exits.confirm');
            Route::get('/create', [EmployeePromotionController::class, 'create'])->name('create');
            Route::post('/', [EmployeePromotionController::class, 'store'])->name('store');
            Route::get('/{promotion}', [EmployeePromotionController::class, 'show'])->whereNumber('promotion')->name('show');
            Route::post('/{promotion}/confirm', [EmployeePromotionController::class, 'confirm'])->whereNumber('promotion')->name('confirm');
            Route::post('/{promotion}/link', [EmployeePromotionController::class, 'link'])->whereNumber('promotion')->name('link');
        });
        Route::get('/create', [EmployeeFoundationController::class, 'create'])->middleware('permission:hr.employees.manage')->name('create');
        Route::get('/{employeeId}', [EmployeeFoundationController::class, 'show'])->whereNumber('employeeId')->name('show');
        Route::post('/', [EmployeeFoundationController::class, 'store'])->middleware('permission:hr.employees.manage')->name('store');
        Route::patch('/{employeeId}', [EmployeeFoundationController::class, 'update'])->whereNumber('employeeId')->middleware('permission:hr.employees.manage')->name('update');
        Route::put('/{employeeId}/account', [EmployeeAccountLinkController::class, 'update'])->whereNumber('employeeId')->middleware('permission:hr.accounts.link')->name('account.update');
        Route::post('/{employeeId}/assignments', [EmployeeAssignmentController::class, 'store'])->whereNumber('employeeId')->middleware('permission:hr.assignments.manage')->name('assignments.store');
    });

Route::middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:hr.offices.manage'])
    ->prefix('organization/offices')->name('organization.offices.')->group(function (): void {
        Route::get('/', [ApprovalOfficeController::class, 'index'])->name('index');
        Route::post('/', [ApprovalOfficeController::class, 'store'])->name('store');
        Route::patch('/{id}/end', [ApprovalOfficeController::class, 'end'])->whereNumber('id')->name('end');
    });

Route::get('/employee-profile', EmployeeSelfProfileController::class)
    ->middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:hr.profile.self.view'])->name('employees.self');

Route::middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.calendar.manage'])
    ->prefix('leave/calendar-drafts')->name('leave.calendar.drafts.')->group(function (): void {
        Route::get('/', [LeaveCalendarDraftController::class, 'index'])->name('index');
        Route::post('/', [LeaveCalendarDraftController::class, 'storeVersion'])->name('store');
        Route::post('/{versionId}/amendment', [LeaveCalendarDraftController::class, 'createAmendment'])->whereNumber('versionId')->name('amendment');
        Route::get('/{versionId}/review-cases', [LeaveCalendarDraftController::class, 'reviewCases'])->middleware('permission:leave.reports.view')->whereNumber('versionId')->name('review-cases');
        Route::post('/{versionId}/review-cases/{caseId}', [LeaveCalendarDraftController::class, 'recordReview'])->middleware('permission:leave.reports.view')->whereNumber(['versionId', 'caseId'])->name('review-cases.record');
        Route::get('/{versionId}/impact', [LeaveCalendarDraftController::class, 'impact'])->middleware('permission:leave.reports.view')->whereNumber('versionId')->name('impact');
        Route::post('/{versionId}/activate-amendment', [LeaveCalendarDraftController::class, 'activateAmendment'])->middleware('permission:leave.reports.view')->whereNumber('versionId')->name('activate-amendment');
        Route::patch('/{versionId}/cancellation', [LeaveCalendarDraftController::class, 'setVersionCancellation'])->whereNumber('versionId')->name('cancellation');
        Route::post('/{versionId}/simulate-confirmation', [LeaveCalendarDraftController::class, 'confirmSimulation'])->whereNumber('versionId')->name('simulate-confirmation');
        Route::post('/{versionId}/days', [LeaveCalendarDraftController::class, 'storeDay'])->whereNumber('versionId')->name('days.store');
        Route::patch('/{versionId}/days/{dayId}', [LeaveCalendarDraftController::class, 'updateDay'])->whereNumber(['versionId', 'dayId'])->name('days.update');
        Route::patch('/{versionId}/days/{dayId}/cancellation', [LeaveCalendarDraftController::class, 'setDayCancellation'])->whereNumber(['versionId', 'dayId'])->name('days.cancellation');
    });

Route::middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.policy.manage'])
    ->prefix('leave/policy-drafts')->name('leave.policy.drafts.')->group(function (): void {
        Route::get('/', [LeavePolicyDraftController::class, 'index'])->name('index');
        Route::post('/correction-deadline/{policy}/activate', [CorrectionRecoveryController::class, 'activate'])->whereNumber('policy')
            ->middleware('permission:leave.entitlement.confirm')->name('correction-deadline.activate');
        Route::post('/correction-deadline', [CorrectionDeadlinePolicyController::class, 'store'])->middleware('permission:leave.entitlement.confirm')->name('correction-deadline.store');
        Route::post('/pending-reminder', [\App\Http\Controllers\PendingReminderPolicyController::class, 'store'])->middleware('permission:leave.entitlement.confirm')->name('pending-reminder.store');
        Route::post('/', [LeavePolicyDraftController::class, 'store'])->name('store');
        Route::patch('/{versionId}/cancellation', [LeavePolicyDraftController::class, 'setVersionCancellation'])->whereNumber('versionId')->name('cancellation');
        Route::post('/{versionId}/simulate-schedule', [LeavePolicyDraftController::class, 'confirmScheduleSimulation'])->whereNumber('versionId')->name('simulate-schedule');
        Route::patch('/{versionId}', [LeavePolicyDraftController::class, 'update'])->whereNumber('versionId')->name('update');
        Route::post('/{versionId}/confirm-entitlements', [LeavePolicyDraftController::class, 'confirmEntitlementRules'])
            ->whereNumber('versionId')->middleware('permission:leave.entitlement.confirm')->name('entitlements.confirm-rules');
        Route::post('/{versionId}/entitlements', [LeavePolicyDraftController::class, 'storeEntitlementDraft'])->whereNumber('versionId')->name('entitlements.store');
        Route::patch('/{versionId}/entitlements/{ruleId}', [LeavePolicyDraftController::class, 'updateEntitlementDraft'])->whereNumber(['versionId', 'ruleId'])->name('entitlements.update');
        Route::patch('/{versionId}/entitlements/{ruleId}/cancellation', [LeavePolicyDraftController::class, 'setEntitlementCancellation'])->whereNumber(['versionId', 'ruleId'])->name('entitlements.cancellation');
    });

Route::get('/leave/session-simulation', LeaveSessionSimulationController::class)
    ->middleware(['protected', EnsureLocalHrDevelopment::class, 'permission:leave.calendar.manage', 'permission:leave.policy.manage'])
    ->name('leave.session-simulation');

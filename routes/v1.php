<?php

use App\Http\Controllers\V1\ActivityLogController;
use App\Http\Controllers\V1\ApprovalLevelController;
use App\Http\Controllers\V1\AuthController;
use App\Http\Controllers\V1\BranchController;
use App\Http\Controllers\V1\CentreController;
use App\Http\Controllers\V1\CollectionSheetController;
use App\Http\Controllers\V1\CountryController;
use App\Http\Controllers\V1\DatabaseController;
use App\Http\Controllers\V1\DepartmentController;
use App\Http\Controllers\V1\DesignationController;
use App\Http\Controllers\V1\DocumentController;
use App\Http\Controllers\V1\DocumentTypeController;
use App\Http\Controllers\V1\GroupController;
use App\Http\Controllers\V1\GroupLoanController;
use App\Http\Controllers\V1\ImportController;
use App\Http\Controllers\V1\LeadershipController;
use App\Http\Controllers\V1\LoanConfigController;
use App\Http\Controllers\V1\LoanController;
use App\Http\Controllers\V1\LoanProductController;
use App\Http\Controllers\V1\MemberController;
use App\Http\Controllers\V1\NotificationController;
use App\Http\Controllers\V1\NotificationRuleController;
use App\Http\Controllers\V1\PermissionController;
use App\Http\Controllers\V1\ProvinceController;
use App\Http\Controllers\V1\RegionController;
use App\Http\Controllers\V1\RoleController;
use App\Http\Controllers\V1\SettingController;
use App\Http\Controllers\V1\UserController;
use App\Http\Controllers\V1\ZonalController;
use Illuminate\Support\Facades\Route;

/* public routes */

Route::prefix('v1')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1,login');
    // Not behind auth:api: the access token is usually expired here. The guard checks the refresh window.
    Route::post('refresh', [AuthController::class, 'refresh'])->middleware('throttle:20,1,refresh');
});

/* protected routes */
Route::middleware(['auth:api', 'account.active'])->prefix('v1')->group(function () {

    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::post('change-password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1,password');
});

/* everything below also needs a non-temporary password */
Route::middleware(['auth:api', 'account.active', 'password.changed'])->prefix('v1')->group(function () {

    Route::get('notification-rules/pending', [NotificationRuleController::class, 'pending']);
    Route::get('notification-rules/deliveries', [NotificationRuleController::class, 'deliveries']);
    Route::post('notification-rules/test-email', [NotificationRuleController::class, 'testEmail'])->middleware('throttle:5,1,test-email');
    Route::get('notification-rules', [NotificationRuleController::class, 'index']);
    Route::post('notification-rules', [NotificationRuleController::class, 'store']);
    Route::put('notification-rules/{id}', [NotificationRuleController::class, 'update']);
    Route::get('approval-levels', [ApprovalLevelController::class, 'index']);
    Route::post('approval-levels', [ApprovalLevelController::class, 'store']);
    Route::put('approval-levels/{id}', [ApprovalLevelController::class, 'update']);
    Route::get('settings', [SettingController::class, 'index']);
    Route::put('settings/{key}', [SettingController::class, 'update']);
    Route::post('users/{id}/logout-everywhere', [UserController::class, 'logoutEverywhere']);
    Route::get('users/{id}/id-number', [UserController::class, 'idNumber']);
    Route::get('permissions/list', [PermissionController::class, 'getPermissionList']);
    Route::apiResource('permissions', PermissionController::class);

    Route::get('roles/list/', [RoleController::class, 'getAvailableRoles']);
    Route::apiResource('roles', RoleController::class);

    Route::patch('users/{id}/toggle-status', [UserController::class, 'toggleStatus']);
    Route::apiResource('users', UserController::class);

    // Countries
    Route::prefix('countries')->group(function () {
        Route::patch('{id}/toggle-status', [CountryController::class, 'toggleStatus']);
        Route::get('list', [CountryController::class, 'getActiveList']);
    });
    Route::apiResource('countries', CountryController::class);

    // Provinces
    Route::prefix('provinces')->group(function () {
        Route::patch('{id}/toggle-status', [ProvinceController::class, 'toggleStatus']);
        Route::get('list', [ProvinceController::class, 'getProvinceList']);
    });
    Route::apiResource('provinces', ProvinceController::class);

    // Zonals (Zones)
    Route::prefix('zonals')->group(function () {
        Route::patch('{id}/toggle-status', [ZonalController::class, 'toggleStatus']);
        Route::get('list', [ZonalController::class, 'getZonalList']);
    });
    Route::apiResource('zonals', ZonalController::class);

    // Regions
    Route::prefix('regions')->group(function () {
        Route::patch('{id}/toggle-status', [RegionController::class, 'toggleStatus']);
        Route::get('list', [RegionController::class, 'getRegionList']);
    });
    Route::apiResource('regions', RegionController::class);

    // Branches
    Route::prefix('branches')->group(function () {
        Route::patch('{id}/toggle-status', [BranchController::class, 'toggleStatus']);
        Route::get('list', [BranchController::class, 'getBranchList']);
    });
    Route::apiResource('branches', BranchController::class);

    // Departments
    Route::prefix('departments')->group(function () {
        Route::get('{id}/designations', [DepartmentController::class, 'getDesignations']);
        Route::patch('{id}/toggle-status', [DepartmentController::class, 'toggleStatus']);
    });
    Route::apiResource('departments', DepartmentController::class);

    // Designations
    Route::prefix('designations')->group(function () {
        Route::get('list', [DesignationController::class, 'getDesignationList']);
        Route::patch('{id}/toggle-status', [DesignationController::class, 'toggleStatus']);
    });
    Route::apiResource('designations', DesignationController::class);

    // Document Types
    Route::prefix('document-types')->group(function () {
        Route::get('list', [DocumentTypeController::class, 'getDocumentTypeList']);
        Route::patch('{id}/toggle-status', [DocumentTypeController::class, 'toggleStatus']);
    });
    Route::apiResource('document-types', DocumentTypeController::class);

    // Loan Products
    Route::apiResource('loan-products', LoanProductController::class);
    Route::prefix('loan-products')->group(function () {
        Route::get('{id}/preview-schedule', [LoanProductController::class, 'previewSchedule']);
    });

    // Loan configuration
    Route::get('repayment-plans', [LoanConfigController::class, 'plans']);
    Route::post('repayment-plans', [LoanConfigController::class, 'storePlan']);
    Route::put('repayment-plans/{plan}', [LoanConfigController::class, 'updatePlan']);
    Route::get('loan-configs', [LoanConfigController::class, 'groups']);
    Route::post('loan-configs', [LoanConfigController::class, 'storeGroup']);
    Route::get('loan-configs/{group}', [LoanConfigController::class, 'show']);
    Route::put('loan-configs/{group}', [LoanConfigController::class, 'updateGroup']);
    Route::get('loan-options', [LoanConfigController::class, 'options']);
    Route::post('loan-calculator', [LoanConfigController::class, 'calculate']);

    // Group loans
    Route::get('group-loans', [GroupLoanController::class, 'index']);
    Route::post('group-loans', [GroupLoanController::class, 'store']);
    Route::post('group-loans/preview', [GroupLoanController::class, 'preview']);
    Route::get('group-loans/{id}', [GroupLoanController::class, 'show']);
    Route::get('group-loans/{id}/timeline', [GroupLoanController::class, 'timeline']);
    Route::post('group-loans/{id}/approve', [GroupLoanController::class, 'approve']);
    Route::post('group-loans/{id}/reject', [GroupLoanController::class, 'reject']);
    Route::post('group-loans/{id}/send-back', [GroupLoanController::class, 'sendBack']);
    Route::get('loans/{id}/timeline', [LoanController::class, 'timeline']);

    // Loans
    Route::post('loans/{id}/payments', [LoanController::class, 'pay']);
    Route::get('loans/{id}', [LoanController::class, 'show']);
    Route::get('loans', [LoanController::class, 'index']);
    Route::post('loans', [LoanController::class, 'store']);
    Route::post('loans/preview', [LoanController::class, 'preview']);
    Route::put('loans/{id}', [LoanController::class, 'update']);
    Route::post('loans/{id}/send-back', [LoanController::class, 'sendBack']);
    Route::post('loans/{id}/submit', [LoanController::class, 'submit']);
    Route::post('loans/{id}/print-documents', [LoanController::class, 'printDocuments']);
    Route::post('loans/{id}/approve', [LoanController::class, 'approve']);
    Route::post('loans/{id}/reject', [LoanController::class, 'reject']);
    Route::post('loans/{id}/collect-fee', [LoanController::class, 'collectFee']);
    Route::post('loans/{id}/disburse', [LoanController::class, 'disburse']);
    Route::post('loans/{id}/reschedule', [LoanController::class, 'reschedule']);
    Route::post('loans/{id}/cancel', [LoanController::class, 'cancel']);
    Route::post('loans/{id}/write-off', [LoanController::class, 'writeOff']);
    Route::get('loans/{id}/schedule', [LoanController::class, 'schedule']);
    Route::get('loans/{id}/transactions', [LoanController::class, 'transactions']);
    Route::get('loans/{id}/documents', [LoanController::class, 'documents']);

    // Groups (loan groups)
    Route::apiResource('groups', GroupController::class);
    Route::put('groups/{id}/repayment-settings', [GroupController::class, 'updateRepaymentSettings']);
    Route::get('groups/{id}/repayment-settings/history', [GroupController::class, 'repaymentSettingHistory']);
    Route::post('groups/{id}/members', [GroupController::class, 'addMember']);
    Route::post('groups/{id}/members/{memberId}/exit', [GroupController::class, 'exitMember']);
    Route::get('groups/{id}/leadership', [LeadershipController::class, 'group']);
    Route::get('groups/{id}/leadership/as-of', [LeadershipController::class, 'groupAsOf']);
    Route::post('groups/{id}/leadership', [LeadershipController::class, 'changeGroup']);
    Route::get('groups/{id}/attendance', [GroupController::class, 'attendance']);

    // Centres
    Route::apiResource('centres', App\Http\Controllers\V1\CentreController::class);
    Route::post('centres/{id}/collection-sheet', [CentreController::class, 'collectionSheet']);
    Route::get('centres/{id}/leadership', [LeadershipController::class, 'centre']);
    Route::post('centres/{id}/leadership', [LeadershipController::class, 'changeCentre']);

    // System Notifications
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::get('unread-count', [NotificationController::class, 'unreadCount']);
        Route::patch('{id}/read', [NotificationController::class, 'markAsRead']);
        Route::post('mark-all-read', [NotificationController::class, 'markAllAsRead']);
        Route::delete('{id}', [NotificationController::class, 'destroy']);
    });

    // Activity Logs
    Route::apiResource('activity-logs', ActivityLogController::class)->only(['index', 'show']);

    // Database & Data Export
    Route::prefix('database')->group(function () {
        Route::get('export', [DatabaseController::class, 'export']);
        Route::get('export-data', [DatabaseController::class, 'exportData']);
        Route::get('export-table/{table}', [DatabaseController::class, 'exportTable']);
        Route::get('export-all-tables', [DatabaseController::class, 'exportAllTables']);
    });

    // Bulk Import
    Route::prefix('import')->group(function () {
        Route::get('tables', [ImportController::class, 'listTables']);
        Route::get('catalog', [ImportController::class, 'index']);
        Route::get('template/{table}', [ImportController::class, 'downloadTemplate']);
        Route::post('{table}', [ImportController::class, 'import']);
    });

    // Import and export of business records
    Route::get('data-import/types', [App\Http\Controllers\V1\DataTransferController::class, 'types']);
    Route::get('data-import/templates/{type}', [App\Http\Controllers\V1\DataTransferController::class, 'template']);
    Route::get('data-import/batches/{id}', [App\Http\Controllers\V1\DataTransferController::class, 'batch']);
    Route::post('data-import/batches/{id}/apply', [App\Http\Controllers\V1\DataTransferController::class, 'apply']);
    Route::post('data-import/{type}', [App\Http\Controllers\V1\DataTransferController::class, 'validateFile']);
    Route::get('exports/{entity}', [App\Http\Controllers\V1\DataTransferController::class, 'export']);

    Route::get('dashboard', [App\Http\Controllers\V1\DashboardController::class, 'index']);
    Route::get('dashboard/centre/{id}', [App\Http\Controllers\V1\DashboardController::class, 'centre']);

    // Members
    Route::get('lookups', App\Http\Controllers\V1\LookupController::class);
    Route::get('members', [MemberController::class, 'index']);
    Route::post('members', [MemberController::class, 'store']);
    Route::put('members/{id}', [MemberController::class, 'update']);
    Route::delete('members/{id}', [MemberController::class, 'destroy']);
    Route::get('members/{id}/sensitive', [MemberController::class, 'sensitive']);
    Route::get('members/{id}/photos/{type}', [MemberController::class, 'photo']);
    Route::get('members/{id}', [MemberController::class, 'show']);
    Route::get('members/{id}/repayment-record', [MemberController::class, 'repaymentRecord']);
    Route::post('members/{id}/repayment-remarks', [MemberController::class, 'remark']);
    Route::get('members/{id}/eligibility', [MemberController::class, 'eligibility']);
    Route::get('members/{id}/score-history', [MemberController::class, 'scoreHistory']);

    // Collection Sheets
    Route::get('collection-sheets', [CollectionSheetController::class, 'index']);
    Route::post('collection-sheets/{id}/submit', [CollectionSheetController::class, 'submit']);
    Route::post('collection-sheets/{id}/verify', [CollectionSheetController::class, 'verify']);
    Route::get('loans/{id}/repayments', [CollectionSheetController::class, 'repayments']);
    Route::post('collection-sheets/{id}/send-back', [CollectionSheetController::class, 'sendBack']);
    Route::post('repayments/{id}/reverse', [CollectionSheetController::class, 'reverse']);

    // Documents
    Route::get('document-templates', [App\Http\Controllers\V1\DocumentTemplateController::class, 'index']);
    Route::put('document-templates/{id}', [App\Http\Controllers\V1\DocumentTemplateController::class, 'update']);
    Route::get('document-templates/schema', [App\Http\Controllers\V1\DocumentTemplateController::class, 'schema']);
    Route::post('document-templates/preview', [App\Http\Controllers\V1\DocumentTemplateController::class, 'preview']);
    Route::post('document-templates/{code}/draft', [App\Http\Controllers\V1\DocumentTemplateController::class, 'draft']);
    Route::get('document-templates/{id}', [App\Http\Controllers\V1\DocumentTemplateController::class, 'show']);
    Route::put('document-templates/{id}/draft', [App\Http\Controllers\V1\DocumentTemplateController::class, 'saveDraft']);
    Route::post('document-templates/{id}/logo', [App\Http\Controllers\V1\DocumentTemplateController::class, 'logo']);
    Route::post('document-templates/{id}/publish', [App\Http\Controllers\V1\DocumentTemplateController::class, 'publish']);
    Route::get('document-templates/{id}/test-print', [App\Http\Controllers\V1\DocumentTemplateController::class, 'testPrint']);
    Route::get('documents', [DocumentController::class, 'index']);
    Route::post('documents', [DocumentController::class, 'generate']);
    Route::get('documents/lookup', [DocumentController::class, 'lookup']);
    Route::get('documents/pending-signed', [DocumentController::class, 'pendingSigned']);
    Route::get('documents/{id}/print', [DocumentController::class, 'print']);
    Route::get('documents/{id}/download', [DocumentController::class, 'download']);
    Route::post('documents/{id}/reprint', [DocumentController::class, 'reprint']);
    Route::get('documents/{id}/signers', [DocumentController::class, 'signers']);
    Route::patch('documents/{id}/signers/{signerId}', [DocumentController::class, 'markSigner']);

    // Signed Copies
    Route::post('signed-copies', [App\Http\Controllers\V1\SignedCopyController::class, 'store']);
    Route::get('signed-copies/{id}/download', [App\Http\Controllers\V1\SignedCopyController::class, 'download']);
    Route::post('signed-copies/{id}/verify', [App\Http\Controllers\V1\SignedCopyController::class, 'verify']);
    Route::post('signed-copies/{id}/reject', [App\Http\Controllers\V1\SignedCopyController::class, 'reject']);

    // Reports
});

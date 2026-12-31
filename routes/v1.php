<?php

use App\Http\Controllers\V1\AccountController;
use App\Http\Controllers\V1\ActivityLogController;
use App\Http\Controllers\V1\ActivityPinController;
use App\Http\Controllers\V1\ApprovalLevelController;
use App\Http\Controllers\V1\AuthController;
use App\Http\Controllers\V1\BranchController;
use App\Http\Controllers\V1\CentreController;
use App\Http\Controllers\V1\CollectionSheetController;
use App\Http\Controllers\V1\CountryController;
use App\Http\Controllers\V1\CustomFieldController;
use App\Http\Controllers\V1\DashboardController;
use App\Http\Controllers\V1\DatabaseController;
use App\Http\Controllers\V1\DepartmentController;
use App\Http\Controllers\V1\DepartmentDesignationController;
use App\Http\Controllers\V1\DesignationController;
use App\Http\Controllers\V1\DocumentController;
use App\Http\Controllers\V1\DocumentTemplateController;
use App\Http\Controllers\V1\DocumentTypeController;
use App\Http\Controllers\V1\EmployeeHierarchyController;
use App\Http\Controllers\V1\ExtensionPlanController;
use App\Http\Controllers\V1\GroupController;
use App\Http\Controllers\V1\GroupLoanController;
use App\Http\Controllers\V1\GroupLoanPaymentController;
use App\Http\Controllers\V1\ImportController;
use App\Http\Controllers\V1\LoanController;
use App\Http\Controllers\V1\LoanDueDateController;
use App\Http\Controllers\V1\LoanDocumentController;
use App\Http\Controllers\V1\LoanExtensionController;
use App\Http\Controllers\V1\LoanPaymentController;
use App\Http\Controllers\V1\LoanProductController;
use App\Http\Controllers\V1\LoanTypeController;
use App\Http\Controllers\V1\MemberController;
use App\Http\Controllers\V1\MemberDocumentController;
use App\Http\Controllers\V1\MemberGroupCategoryController;
use App\Http\Controllers\V1\MemberGroupController;
use App\Http\Controllers\V1\NotificationController;
use App\Http\Controllers\V1\NotificationRuleController;
use App\Http\Controllers\V1\OptionsController;
use App\Http\Controllers\V1\PasswordChangeRequestController;
use App\Http\Controllers\V1\PermissionController;
use App\Http\Controllers\V1\ProvinceController;
use App\Http\Controllers\V1\RegionController;
use App\Http\Controllers\V1\RepaymentPlanController;
use App\Http\Controllers\V1\RepaymentPlanDocumentController;
use App\Http\Controllers\V1\ReportController;
use App\Http\Controllers\V1\RoleController;
use App\Http\Controllers\V1\ScanController;
use App\Http\Controllers\V1\SettingController;
use App\Http\Controllers\V1\SignedScanController;
use App\Http\Controllers\V1\StaffImportController;
use App\Http\Controllers\V1\StaffUserController;
use App\Http\Controllers\V1\TerritoryController;
use App\Http\Controllers\V1\UserController;
use App\Http\Controllers\V1\ZonalController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\ExplainBlockedDelete;
use App\Http\Middleware\HideProtectedColumns;
use App\Http\Middleware\LoginLockout;
use App\Http\Middleware\RequireActivityPin;
use App\Http\Middleware\SetLocale;
use App\Services\Reports\ReportService;
use Illuminate\Support\Facades\Route;

// Ids are numbers. Without this the kit's {id} routes, registered first, swallow every /list route.
foreach (['permission', 'role', 'user', 'country', 'province', 'zonal', 'region', 'branch', 'department',
    'designation', 'group', 'activity_log', 'document_type', 'territory', 'approval_level', 'repayment_plan',
    'centre', 'member_group', 'member', 'custom_field', 'loan', 'group_loan', 'collection_sheet', 'loan_payment', 'document_template', 'document', 'notification_rule'] as $parameter) {
    Route::pattern($parameter, '[0-9]+');
}

foreach (['loan_type', 'loan_product'] as $parameter) {
    Route::pattern($parameter, '[0-9]+');
}

/* public routes */

Route::prefix('v1')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
});

/* protected routes */
Route::middleware(['auth:api'])->prefix('v1')->group(function () {

    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::get('options', [OptionsController::class, 'index']);

    Route::get('permissions/list', [PermissionController::class, 'getPermissionList']);
    Route::apiResource('permissions', PermissionController::class);

    Route::get('roles/list/', [RoleController::class, 'getAvailableRoles']);
    Route::apiResource('roles', RoleController::class);

    Route::patch('users/{id}/toggle-status', [UserController::class, 'toggleStatus']);
    Route::apiResource('users', UserController::class);

    // Countries
    Route::apiResource('countries', CountryController::class);
    Route::prefix('countries')->group(function () {
        Route::patch('{id}/toggle-status', [CountryController::class, 'toggleStatus']);
        Route::get('list', [CountryController::class, 'getActiveList']);
    });

    // Provinces
    Route::apiResource('provinces', ProvinceController::class);
    Route::prefix('provinces')->group(function () {
        Route::patch('{id}/toggle-status', [ProvinceController::class, 'toggleStatus']);
        Route::get('list', [ProvinceController::class, 'getProvinceList']);
    });

    // Zonals (Zones)
    Route::apiResource('zonals', ZonalController::class);
    Route::prefix('zonals')->group(function () {
        Route::patch('{id}/toggle-status', [ZonalController::class, 'toggleStatus']);
        Route::get('list', [ZonalController::class, 'getZonalList']);
    });

    // Regions
    Route::apiResource('regions', RegionController::class);
    Route::prefix('regions')->group(function () {
        Route::patch('{id}/toggle-status', [RegionController::class, 'toggleStatus']);
        Route::get('list', [RegionController::class, 'getRegionList']);
    });

    // Branches
    Route::apiResource('branches', BranchController::class);
    Route::prefix('branches')->group(function () {
        Route::patch('{id}/toggle-status', [BranchController::class, 'toggleStatus']);
        Route::get('list', [BranchController::class, 'getBranchList']);
    });

    // Departments
    // The kit has the method but no route for the short list, and its controller has no permission for it.
    Route::get('departments/list', [DepartmentController::class, 'getDepartmentList'])->middleware('permission:Department Index');
    Route::apiResource('departments', DepartmentController::class);
    Route::prefix('departments')->group(function () {
        Route::get('{id}/designations', [DepartmentController::class, 'getDesignations']);
        Route::patch('{id}/toggle-status', [DepartmentController::class, 'toggleStatus']);
    });

    // Designations
    Route::apiResource('designations', DesignationController::class);
    Route::prefix('designations')->group(function () {
        Route::get('list', [DesignationController::class, 'getActiveList']);
        Route::patch('{id}/toggle-status', [DesignationController::class, 'toggleStatus']);
    });

    // Groups
    Route::apiResource('groups', GroupController::class);
    Route::prefix('groups')->group(function () {
        Route::get('list', [GroupController::class, 'getActiveList']);
        Route::patch('{id}/toggle-status', [GroupController::class, 'toggleStatus']);
    });

    // Employee Hierarchy
    Route::prefix('employees')->group(function () {
        Route::get('{id}/manager-history', [EmployeeHierarchyController::class, 'getHistory']);
        Route::post('{id}/reassign-manager', [EmployeeHierarchyController::class, 'reassignManager']);
        Route::get('{id}/hierarchy-as-of', [EmployeeHierarchyController::class, 'getHierarchyAsOf']);
    });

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

    // Document Types
    Route::prefix('document-types')->group(function () {
        Route::get('list', [DocumentTypeController::class, 'getDocumentTypeList']);
        Route::patch('{id}/toggle-status', [DocumentTypeController::class, 'toggleStatus']);
    });
    Route::apiResource('document-types', DocumentTypeController::class);
    // Users: the kit's paths, with staff ID numbers protected. Registered again, these replace the kit's.
    Route::patch('users/{id}/toggle-status', [StaffUserController::class, 'toggleStatus']);
    Route::apiResource('users', StaffUserController::class);

    // The kit route names a method DesignationController does not have. Registered again with the real one.
    Route::get('designations/list', [DesignationController::class, 'getDesignationList']);

    // Staff are never imported: the kit importer would save their ID numbers in clear text.
    Route::post('import/{table}', [StaffImportController::class, 'import']);

    // Repayment Plans
    Route::prefix('repayment-plans')->group(function () {
        Route::get('list', [RepaymentPlanController::class, 'getRepaymentPlanList']);
        Route::post('preview', [RepaymentPlanController::class, 'preview']);
        Route::post('{id}/approve', [RepaymentPlanController::class, 'approve']);
        Route::post('{id}/activate', [RepaymentPlanController::class, 'activate']);
        Route::post('{id}/archive', [RepaymentPlanController::class, 'archive']);
        Route::post('{id}/new-version', [RepaymentPlanController::class, 'newVersion']);
        Route::post('{id}/calculate', [RepaymentPlanController::class, 'calculate']);
        Route::get('{id}/document-types', [RepaymentPlanDocumentController::class, 'show']);
        Route::put('{id}/document-types', [RepaymentPlanDocumentController::class, 'sync']);
    });
    Route::apiResource('repayment-plans', RepaymentPlanController::class);

    // Account
    Route::post('change-password', [AccountController::class, 'changePassword']);
    Route::post('users/{id}/logout-everywhere', [AccountController::class, 'logoutEverywhere']);
    Route::get('users/{id}/id-number', [AccountController::class, 'idNumber']);
    Route::get('password-change-requests', [PasswordChangeRequestController::class, 'index']);
    Route::post('password-change-requests', [PasswordChangeRequestController::class, 'store'])->middleware('throttle:5,1,password-request');
    Route::post('password-change-requests/{id}/approve', [PasswordChangeRequestController::class, 'approve']);
    Route::post('password-change-requests/{id}/reject', [PasswordChangeRequestController::class, 'reject']);

    // Extension plans: the terms an extension request picks from. Only a plan no request used can be deleted.
    Route::post('extension-plans/preview', [ExtensionPlanController::class, 'preview']);
    Route::delete('extension-plans/{id}', [ExtensionPlanController::class, 'destroy'])->whereNumber('id');
    Route::patch('extension-plans/{id}/toggle-status', [ExtensionPlanController::class, 'toggleStatus']);
    Route::apiResource('extension-plans', ExtensionPlanController::class)->except('destroy');
    Route::get('loans/{id}/extension-plans', [ExtensionPlanController::class, 'forLoan']);
    Route::get('group-loans/{id}/extension-plans', [ExtensionPlanController::class, 'forGroupLoan']);

    // Settings
    Route::get('settings', [SettingController::class, 'index']);
    Route::put('settings/{key}', [SettingController::class, 'update']);

    // Territories
    Route::prefix('territories')->group(function () {
        Route::get('list', [TerritoryController::class, 'getTerritoryList']);
        Route::patch('{id}/toggle-status', [TerritoryController::class, 'toggleStatus']);
    });
    Route::apiResource('territories', TerritoryController::class);

    // Approval Levels
    Route::prefix('approval-levels')->group(function () {
        Route::get('list', [ApprovalLevelController::class, 'getApprovalLevelList']);
        Route::patch('{id}/toggle-status', [ApprovalLevelController::class, 'toggleStatus']);
    });
    Route::apiResource('approval-levels', ApprovalLevelController::class);

    // Loan Types and Loan Products
    Route::prefix('loan-types')->group(function () {
        Route::get('list', [LoanTypeController::class, 'getLoanTypeList']);
        Route::patch('{id}/toggle-status', [LoanTypeController::class, 'toggleStatus']);
    });
    Route::apiResource('loan-types', LoanTypeController::class);
    Route::prefix('loan-products')->group(function () {
        Route::get('list', [LoanProductController::class, 'getLoanProductList']);
        Route::patch('{id}/toggle-status', [LoanProductController::class, 'toggleStatus']);
    });
    Route::apiResource('loan-products', LoanProductController::class);

    // The kit route names a method DepartmentController does not have. Registered again with a real one.
    Route::get('departments/{id}/designations', [DepartmentDesignationController::class, 'index']);

    // Centres
    Route::prefix('centres')->group(function () {
        Route::get('list', [CentreController::class, 'getCentreList']);
        Route::patch('{id}/toggle-status', [CentreController::class, 'toggleStatus']);
        Route::get('next-code', [CentreController::class, 'nextCode']);
        Route::get('{id}/leaders', [CentreController::class, 'leaders']);
        Route::post('{id}/leaders', [CentreController::class, 'changeLeader']);
    });
    Route::apiResource('centres', CentreController::class);

    // Member Group Categories
    Route::prefix('member-group-categories')->group(function () {
        Route::get('list', [MemberGroupCategoryController::class, 'getMemberGroupCategoryList']);
        Route::patch('{id}/toggle-status', [MemberGroupCategoryController::class, 'toggleStatus']);
    });
    Route::apiResource('member-group-categories', MemberGroupCategoryController::class);

    // Member Groups
    Route::prefix('member-groups')->group(function () {
        Route::get('list', [MemberGroupController::class, 'getMemberGroupList']);
        Route::patch('{id}/toggle-status', [MemberGroupController::class, 'toggleStatus']);
        Route::get('next-code', [MemberGroupController::class, 'nextCode']);
        Route::get('{id}/leaders', [MemberGroupController::class, 'leaders']);
        Route::get('{id}/members', [MemberGroupController::class, 'members']);
        Route::post('{id}/leaders', [MemberGroupController::class, 'changeLeader']);
    });
    Route::apiResource('member-groups', MemberGroupController::class);

    // Members
    Route::prefix('members')->group(function () {
        Route::get('list', [MemberController::class, 'getMemberList']);
        Route::patch('{id}/toggle-status', [MemberController::class, 'toggleStatus']);
        Route::get('{id}/identity', [MemberController::class, 'identity']);
        Route::get('{id}/previous-applications', [MemberController::class, 'previousApplications']);
        Route::get('{id}/repayment-record', [MemberController::class, 'repaymentRecord']);
        Route::post('{id}/restore', [MemberController::class, 'restore']);
        Route::get('{id}/bank-account', [MemberController::class, 'bankAccount']);
        Route::post('{id}/exit-group', [MemberController::class, 'exitGroup']);
        Route::post('{id}/transfer', [MemberController::class, 'transfer']);
        Route::patch('{id}/risk-flag', [MemberController::class, 'riskFlag']);
        Route::post('{id}/submit', [MemberController::class, 'submit']);
        Route::post('{id}/review', [MemberController::class, 'review']);
        Route::post('{id}/approve', [MemberController::class, 'approve']);
        Route::post('{id}/hold', [MemberController::class, 'hold']);
        Route::post('{id}/reopen-request', [MemberController::class, 'reopenRequest']);
        Route::post('{id}/reopen-accept', [MemberController::class, 'reopenAccept']);
        Route::post('{id}/reopen-refuse', [MemberController::class, 'reopenRefuse']);
        Route::post('{id}/reject', [MemberController::class, 'reject']);
        Route::get('{id}/events', [MemberController::class, 'events']);
        Route::get('{id}/documents', [MemberDocumentController::class, 'index']);
        Route::post('{id}/documents', [MemberDocumentController::class, 'store']);
    });
    Route::apiResource('members', MemberController::class);

    // Member Documents
    Route::prefix('member-documents')->group(function () {
        Route::get('{id}/download', [MemberDocumentController::class, 'download']);
        Route::get('{id}/preview', [MemberDocumentController::class, 'preview']);
        Route::delete('{id}', [MemberDocumentController::class, 'destroy']);
        Route::post('{id}/verify', [MemberDocumentController::class, 'verify']);
        Route::post('{id}/reject', [MemberDocumentController::class, 'reject']);
    });

    // Loan Documents
    Route::prefix('loan-documents')->group(function () {
        Route::get('{id}/download', [LoanDocumentController::class, 'download']);
        Route::get('{id}/preview', [LoanDocumentController::class, 'preview']);
        Route::delete('{id}', [LoanDocumentController::class, 'destroy']);
        Route::post('{id}/verify', [LoanDocumentController::class, 'verify']);
        Route::post('{id}/reject', [LoanDocumentController::class, 'reject']);
    });

    // Custom Fields
    Route::prefix('custom-fields')->group(function () {
        Route::get('list', [CustomFieldController::class, 'getCustomFieldList']);
        Route::patch('{id}/toggle-status', [CustomFieldController::class, 'toggleStatus']);
    });
    Route::apiResource('custom-fields', CustomFieldController::class);

    // Loans
    Route::prefix('loans')->group(function () {
        Route::post('preview', [LoanController::class, 'preview']);
        Route::get('eligibility', [LoanController::class, 'eligibility']);
        Route::post('{id}/written-off-override', [LoanController::class, 'writtenOffOverride']);
        Route::get('{id}/documents', [LoanDocumentController::class, 'index']);
        Route::post('{id}/documents', [LoanDocumentController::class, 'store']);
        Route::post('{id}/submit', [LoanController::class, 'submit']);
        Route::post('{id}/review', [LoanController::class, 'review']);
        Route::post('{id}/approve', [LoanController::class, 'approve']);
        Route::post('{id}/hold', [LoanController::class, 'hold']);
        Route::post('{id}/reopen-request', [LoanController::class, 'reopenRequest']);
        Route::post('{id}/reopen-accept', [LoanController::class, 'reopenAccept']);
        Route::post('{id}/reopen-refuse', [LoanController::class, 'reopenRefuse']);
        Route::post('{id}/reject', [LoanController::class, 'reject']);
        Route::post('{id}/disburse', [LoanController::class, 'disburse']);
        Route::post('{id}/cancel', [LoanController::class, 'cancel']);
        Route::post('{id}/collect-fee', [LoanController::class, 'collectFee']);
        Route::post('{id}/reschedule', [LoanController::class, 'reschedule']);
        Route::post('{id}/write-off', [LoanController::class, 'writeOff']);
        Route::post('{id}/close', [LoanController::class, 'close']);
        Route::post('{id}/payments', [LoanPaymentController::class, 'store']);
        Route::get('{id}/schedule', [LoanController::class, 'schedule']);
        Route::get('{id}/payments', [LoanController::class, 'payments']);
        Route::get('{id}/events', [LoanController::class, 'events']);
    });
    Route::apiResource('loans', LoanController::class);

    // Due dates, chosen loan by loan
    Route::post('loan-due-dates/preview', [LoanDueDateController::class, 'preview']);
    Route::get('loans/{id}/due-dates', [LoanDueDateController::class, 'show']);
    Route::put('loans/{id}/due-dates', [LoanDueDateController::class, 'update']);
    Route::get('group-loans/{id}/due-dates', [LoanDueDateController::class, 'showGroup']);
    Route::put('group-loans/{id}/due-dates', [LoanDueDateController::class, 'updateGroup']);

    // Extensions of a running loan
    Route::get('loan-extensions', [LoanExtensionController::class, 'queue']);
    Route::get('loans/{id}/extensions', [LoanExtensionController::class, 'index']);
    Route::post('loans/{id}/extensions/preview', [LoanExtensionController::class, 'preview']);
    Route::post('loans/{id}/extensions', [LoanExtensionController::class, 'store']);
    foreach (['review' => 'review', 'approve' => 'approve', 'hold' => 'hold', 'reopen-request' => 'reopenRequest',
        'reopen-accept' => 'reopenAccept', 'reopen-refuse' => 'reopenRefuse', 'reject' => 'reject'] as $path => $method) {
        Route::post("loan-extensions/{id}/{$path}", [LoanExtensionController::class, $method])->whereNumber('id');
        Route::post("group-loans/{id}/extensions/{ref}/{$path}", [LoanExtensionController::class, $method]);
    }

    // Collections
    Route::post('centres/{id}/collection-sheets', [CollectionSheetController::class, 'open']);
    Route::prefix('collection-sheets')->group(function () {
        Route::post('{id}/submit', [CollectionSheetController::class, 'submit']);
        Route::post('{id}/verify', [CollectionSheetController::class, 'verify']);
        Route::post('{id}/send-back', [CollectionSheetController::class, 'sendBack']);
    });
    Route::apiResource('collection-sheets', CollectionSheetController::class)->except('destroy');
    Route::post('loan-payments/{id}/reverse', [LoanPaymentController::class, 'reverse']);

    // Document Templates
    Route::prefix('document-templates')->group(function () {
        Route::get('catalog', [DocumentTemplateController::class, 'catalog']);
        Route::post('assets', [DocumentTemplateController::class, 'uploadAsset']);
        Route::get('assets/{id}', [DocumentTemplateController::class, 'asset']);
        Route::get('{id}/versions', [DocumentTemplateController::class, 'versions']);
        Route::post('{id}/draft', [DocumentTemplateController::class, 'draft']);
        Route::post('{id}/preview', [DocumentTemplateController::class, 'preview']);
        Route::post('{id}/publish', [DocumentTemplateController::class, 'publish']);
        Route::get('forms', [DocumentTemplateController::class, 'forms']);
        Route::get('printable', [DocumentTemplateController::class, 'printable']);
        Route::delete('forms/{code}', [DocumentTemplateController::class, 'destroyForm']);
        Route::put('{id}/rename', [DocumentTemplateController::class, 'rename']);
        Route::post('{id}/archive', [DocumentTemplateController::class, 'archive']);
    });
    Route::apiResource('document-templates', DocumentTemplateController::class);

    // Documents
    Route::post('loans/{id}/forms', [DocumentController::class, 'printLoan']);
    Route::post('members/{id}/forms', [DocumentController::class, 'printMember']);
    Route::post('collection-sheets/{id}/forms', [DocumentController::class, 'printSheet']);
    Route::prefix('documents')->group(function () {
        Route::get('/', [DocumentController::class, 'index']);
        // Scan to open, and signed scans matched by their codes.
        // Not {token}: the sign-in library would read a route value of that name as the JWT.
        Route::get('scan/{code}', [ScanController::class, 'show'])->middleware('throttle:document-scan');
        Route::get('signed-scans', [SignedScanController::class, 'index']);
        Route::post('signed-scans', [SignedScanController::class, 'store']);
        Route::get('signed-scans/{id}/file', [SignedScanController::class, 'file'])->whereNumber('id');
        Route::post('signed-scans/{id}/match', [SignedScanController::class, 'match'])->whereNumber('id');
        Route::get('{id}/download', [DocumentController::class, 'download']);
        Route::post('{id}/reprint', [DocumentController::class, 'reprint']);
        Route::get('{id}/signed-copy', [DocumentController::class, 'signedCopy']);
        Route::post('{id}/signed-copy', [DocumentController::class, 'uploadSignedCopy']);
        Route::post('{id}/signed-copy/verify', [DocumentController::class, 'verifySignedCopy']);
        Route::post('{id}/signed-copy/reject', [DocumentController::class, 'rejectSignedCopy']);
    });

    // Group Loans
    Route::prefix('group-loans')->group(function () {
        Route::post('preview', [GroupLoanController::class, 'preview']);
        Route::post('{id}/written-off-override', [GroupLoanController::class, 'writtenOffOverride']);
        Route::post('{id}/submit', [GroupLoanController::class, 'submit']);
        Route::post('{id}/review', [GroupLoanController::class, 'review']);
        Route::post('{id}/approve', [GroupLoanController::class, 'approve']);
        Route::post('{id}/hold', [GroupLoanController::class, 'hold']);
        Route::post('{id}/reopen-request', [GroupLoanController::class, 'reopenRequest']);
        Route::post('{id}/reopen-accept', [GroupLoanController::class, 'reopenAccept']);
        Route::post('{id}/reopen-refuse', [GroupLoanController::class, 'reopenRefuse']);
        Route::post('{id}/reject', [GroupLoanController::class, 'reject']);
        Route::post('{id}/disburse', [GroupLoanController::class, 'disburse']);
    });
    Route::apiResource('group-loans', GroupLoanController::class)->except('update');

    // Shared group loans: payments to the whole loan, and extensions of all its shares
    Route::get('group-loans/{id}/payments', [GroupLoanPaymentController::class, 'index']);
    Route::post('group-loans/{id}/payments', [GroupLoanPaymentController::class, 'store']);
    Route::post('group-loans/{id}/payments/{batch}/reverse', [GroupLoanPaymentController::class, 'reverse']);
    Route::get('group-loans/{id}/extensions', [LoanExtensionController::class, 'groupIndex']);
    Route::post('group-loans/{id}/extensions/preview', [LoanExtensionController::class, 'groupPreview']);
    Route::post('group-loans/{id}/extensions', [LoanExtensionController::class, 'groupStore']);

    // Notification Rules
    Route::prefix('notification-rules')->group(function () {
        Route::get('deliveries', [NotificationRuleController::class, 'deliveries']);
        Route::patch('{id}/toggle-status', [NotificationRuleController::class, 'toggleStatus']);
    });
    Route::apiResource('notification-rules', NotificationRuleController::class);

    // Dashboard and reports. One route per report, so each has its own permissions.
    Route::get('dashboard', [DashboardController::class, 'index']);
    foreach (ReportService::REPORTS as $report => $label) {
        Route::get("reports/{$report}", [ReportController::class, 'show'])->defaults('report', $report)->middleware("permission:{$label} Report Index");
        Route::get("reports/{$report}/export", [ReportController::class, 'export'])->defaults('report', $report)->middleware("permission:{$label} Report Export");
    }

    // Activity Log PIN. The two activity-log routes are registered again so that the PIN guards them.
    Route::get('activity-log-pin', [ActivityPinController::class, 'status']);
    Route::post('activity-log-pin/unlock', [ActivityPinController::class, 'unlock'])->middleware('throttle:5,1,activity-pin');
    Route::put('activity-log-pin', [ActivityPinController::class, 'update']);
    Route::apiResource('activity-logs', ActivityLogController::class)->only(['index', 'show'])->middleware(RequireActivityPin::class);
});

// The permission checks the kit controllers declare but never run: they pass ['only' => [...]] where
// Laravel expects only: [...]. See docs/KIT_BUG_REPORT.md. Same names, attached to the routes instead.
$crud = fn (string $module) => [
    'store' => "{$module} Create", 'update' => "{$module} Update", 'destroy' => "{$module} Delete",
    'toggleStatus' => "{$module} Toggle Status", '*' => "{$module} Index",
];
$kitPermissions = [
    CountryController::class => $crud('Country'),
    ProvinceController::class => $crud('Province'),
    ZonalController::class => $crud('Zonal'),
    RegionController::class => $crud('Region'),
    DepartmentController::class => $crud('Department'),
    DesignationController::class => $crud('Designation'),
    GroupController::class => $crud('Group'),
    ActivityLogController::class => ['*' => 'Activity Log Index'],
    NotificationController::class => [
        'index' => 'Notification Index', 'unreadCount' => 'Notification Index', '*' => 'Notification Mark Read',
    ],
    EmployeeHierarchyController::class => ['reassignManager' => 'Employee Hierarchy Reassign', '*' => 'Employee Hierarchy View'],
    DocumentTypeController::class => ['getDocumentTypeList' => 'Document Type Index'], // the rest works as copied
];

// bootstrap/app.php is a kit file, so the Kanthuvatti middleware is attached to the v1 routes here.
foreach (Route::getRoutes() as $route) {
    if (! str_starts_with($route->uri(), 'api/v1/')) {
        continue;
    }
    if ($route->uri() === 'api/v1/login') {
        $route->middleware([SetLocale::class, LoginLockout::class]);

        continue;
    }
    $route->middleware([SetLocale::class, HideProtectedColumns::class, EnsureAccountActive::class, EnsurePasswordChanged::class]);

    if (in_array('DELETE', $route->methods(), true)) {
        $route->middleware(ExplainBlockedDelete::class);
    }

    $map = $kitPermissions[$route->getControllerClass()] ?? [];
    if ($permission = $map[$route->getActionMethod()] ?? $map['*'] ?? null) {
        $route->middleware("permission:{$permission}");
    }
}

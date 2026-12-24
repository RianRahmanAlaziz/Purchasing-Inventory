<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\CompanyInventoryController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\DistributionController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeSelfController;
use App\Http\Controllers\Api\V1\GoodsReceiptController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\ItemController;
use App\Http\Controllers\Api\V1\MaintenanceActivityHistoryController;
use App\Http\Controllers\Api\V1\MaintenanceAssetController;
use App\Http\Controllers\Api\V1\MaintenanceAssetDisposalController;
use App\Http\Controllers\Api\V1\MaintenanceAssetRegistrationController;
use App\Http\Controllers\Api\V1\MaintenanceAssignedWorkOrderController;
use App\Http\Controllers\Api\V1\MaintenanceAtkCountController;
use App\Http\Controllers\Api\V1\MaintenanceAtkProcurementController;
use App\Http\Controllers\Api\V1\MaintenanceAtkReportController;
use App\Http\Controllers\Api\V1\MaintenanceComplianceController;
use App\Http\Controllers\Api\V1\MaintenanceDocumentFileController;
use App\Http\Controllers\Api\V1\MaintenanceDocumentMonitoringController;
use App\Http\Controllers\Api\V1\MaintenanceDocumentWorkflowController;
use App\Http\Controllers\Api\V1\MaintenanceFacilityCheckController;
use App\Http\Controllers\Api\V1\MaintenanceGaReportingController;
use App\Http\Controllers\Api\V1\MaintenanceItemClassificationController;
use App\Http\Controllers\Api\V1\MaintenanceLeaseController;
use App\Http\Controllers\Api\V1\MaintenanceMeterReadingController;
use App\Http\Controllers\Api\V1\MaintenanceNationalHolidayController;
use App\Http\Controllers\Api\V1\MaintenanceNotificationController;
use App\Http\Controllers\Api\V1\MaintenanceOpeningAssetController;
use App\Http\Controllers\Api\V1\MaintenanceOpeningWorkbookController;
use App\Http\Controllers\Api\V1\MaintenanceOperationalCalendarController;
use App\Http\Controllers\Api\V1\MaintenanceOperationalControlController;
use App\Http\Controllers\Api\V1\MaintenanceOperationalReminderController;
use App\Http\Controllers\Api\V1\MaintenancePlanController;
use App\Http\Controllers\Api\V1\MaintenancePreventiveReminderController;
use App\Http\Controllers\Api\V1\MaintenanceRequestCancellationController;
use App\Http\Controllers\Api\V1\MaintenanceRequestController;
use App\Http\Controllers\Api\V1\MaintenanceRequestConversionController;
use App\Http\Controllers\Api\V1\MaintenanceRequestDecisionController;
use App\Http\Controllers\Api\V1\MaintenanceRequestResolutionController;
use App\Http\Controllers\Api\V1\MaintenanceRequestReviewController;
use App\Http\Controllers\Api\V1\MaintenanceServiceEvidenceController;
use App\Http\Controllers\Api\V1\MaintenanceServiceScheduleController;
use App\Http\Controllers\Api\V1\MaintenanceVehicleExemptionController;
use App\Http\Controllers\Api\V1\MaintenanceVehicleLoanController;
use App\Http\Controllers\Api\V1\MaintenanceVehicleLoanCustodyController;
use App\Http\Controllers\Api\V1\MaintenanceVehicleLoanDecisionController;
use App\Http\Controllers\Api\V1\MaintenanceVehicleOperationalHistoryController;
use App\Http\Controllers\Api\V1\MaintenanceVehicleProfileController;
use App\Http\Controllers\Api\V1\MaintenanceWorkOrderAssignmentController;
use App\Http\Controllers\Api\V1\MaintenanceWorkOrderCancellationController;
use App\Http\Controllers\Api\V1\MaintenanceWorkOrderController;
use App\Http\Controllers\Api\V1\MaintenanceWorkOrderEvidenceController;
use App\Http\Controllers\Api\V1\MaintenanceWorkOrderExecutionController;
use App\Http\Controllers\Api\V1\MaintenanceWorkOrderPartController;
use App\Http\Controllers\Api\V1\MaintenanceWorkOrderVerificationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Http\Controllers\Api\V1\PurchaseOrderInvoiceController;
use App\Http\Controllers\Api\V1\PurchaseOrderSuggestionController;
use App\Http\Controllers\Api\V1\RbacAuditController;
use App\Http\Controllers\Api\V1\ReceivingPurchaseOrderController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\StockAdjustmentController;
use App\Http\Controllers\Api\V1\StockMovementController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\TaxOptionController;
use App\Http\Controllers\Api\V1\TaxRateController;
use App\Http\Controllers\Api\V1\TaxTypeController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserRoleController;
use App\Http\Middleware\EnsureActiveAccount;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

Route::get('/health', HealthController::class)->name('health');

Route::prefix('auth')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1')->name('auth.login');

    Route::middleware(['auth:sanctum', EnsureActiveAccount::class])->group(function (): void {
        Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
    });
});

Route::middleware(['auth:sanctum', EnsureActiveAccount::class])->group(function (): void {
    Route::get('/erp/apps', ApplicationController::class)->name('erp.apps.index');
    $masterAccess = RoleMiddleware::using('super_admin');
    require __DIR__ . '/inventory.php';
    require __DIR__ . '/item-import.php';
    Route::get('/inventory/companies', [CompanyInventoryController::class, 'companies'])
        ->middleware(PermissionMiddleware::using('inventory.view|items.view|inventory.adjust|inventory.reconcile|grn.create|grn.view|distribution.create|inventory.transfer.view|inventory.transfer.create|inventory.transfer.send|inventory.transfer.receive|assets.view|assets.manage'));
    Route::get('/inventory/overview', [CompanyInventoryController::class, 'overview'])->middleware('can:inventory.view');
    Route::post('/inventory/reconcile', [CompanyInventoryController::class, 'reconcile'])->middleware('can:inventory.reconcile');

    // =========================================================
    // MAINTENANCE MODULE
    // =========================================================

    Route::prefix('maintenance')->name('maintenance.')->group(function (): void {
        Route::get('/asset-disposals', [MaintenanceAssetDisposalController::class, 'index'])->middleware('can:maintenance.asset-disposals.view')->name('asset-disposals.index');
        Route::post('/asset-disposals', [MaintenanceAssetDisposalController::class, 'store'])->middleware('can:maintenance.asset-disposals.create')->name('asset-disposals.store');
        Route::get('/asset-disposals/{disposal}', [MaintenanceAssetDisposalController::class, 'show'])->whereNumber('disposal')->middleware('can:maintenance.asset-disposals.view')->name('asset-disposals.show');
        Route::post('/asset-disposals/{disposal}/{operation}', [MaintenanceAssetDisposalController::class, 'transition'])->whereNumber('disposal')->whereIn('operation', ['approve', 'reject', 'cancel', 'complete'])->name('asset-disposals.transition');
        Route::post('/vehicle-loans/{loan}/handover', [MaintenanceVehicleLoanCustodyController::class, 'handover'])->whereNumber('loan')->name('vehicle-loans.handover');
        Route::post('/vehicle-loans/{loan}/return', [MaintenanceVehicleLoanCustodyController::class, 'receiveReturn'])->whereNumber('loan')->name('vehicle-loans.return');
        Route::post('/vehicle-loans/{loan}/approve', [MaintenanceVehicleLoanDecisionController::class, 'approve'])->whereNumber('loan')->name('vehicle-loans.approve');
        Route::post('/vehicle-loans/{loan}/reject', [MaintenanceVehicleLoanDecisionController::class, 'reject'])->whereNumber('loan')->name('vehicle-loans.reject');
        Route::post('/vehicle-loans/{loan}/cancel', [MaintenanceVehicleLoanDecisionController::class, 'cancel'])->whereNumber('loan')->name('vehicle-loans.cancel');
        Route::get('/vehicle-loans/vehicles', [MaintenanceVehicleLoanController::class, 'vehicles'])->name('vehicle-loans.vehicles');
        Route::post('/vehicle-loans', [MaintenanceVehicleLoanController::class, 'store'])->name('vehicle-loans.store');
        Route::get('/vehicle-loans', [MaintenanceVehicleLoanController::class, 'index'])->name('vehicle-loans.index');
        Route::get('/my-vehicle-loans', [MaintenanceVehicleLoanController::class, 'mine'])->name('vehicle-loans.mine');
        Route::get('/vehicle-loans/{loan}', [MaintenanceVehicleLoanController::class, 'show'])->whereNumber('loan')->name('vehicle-loans.show');
        Route::get('/atk/low-stock', [MaintenanceAtkProcurementController::class, 'lowStock'])->name('atk.low-stock');
        Route::post('/atk/procurement-proposals', [MaintenanceAtkProcurementController::class, 'store'])->name('atk.procurement-proposals.store');
        Route::get('/atk/procurement-proposals', [MaintenanceAtkProcurementController::class, 'index'])->name('atk.procurement-proposals.index');
        Route::post('/atk/counts', [MaintenanceAtkCountController::class, 'store'])->name('atk.counts.store');
        Route::get('/atk/counts', [MaintenanceAtkCountController::class, 'index'])->name('atk.counts.index');
        Route::get('/atk/summary', [MaintenanceAtkReportController::class, 'summary'])->name('atk.summary');
        Route::get('/atk/movements', [MaintenanceAtkReportController::class, 'movements'])->name('atk.movements');
        Route::post('/work-orders/{maintenanceWorkOrder}/parts', [MaintenanceWorkOrderPartController::class, 'store'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.parts.store');
        Route::get('/work-orders/{maintenanceWorkOrder}/parts', [MaintenanceWorkOrderPartController::class, 'index'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.parts.index');
        Route::post('/work-orders/{maintenanceWorkOrder}/parts/{part}/return', [MaintenanceWorkOrderPartController::class, 'returnPart'])
            ->whereNumber(['maintenanceWorkOrder', 'part'])->name('work-orders.parts.return');
        Route::post('/work-orders/{maintenanceWorkOrder}/parts/{part}/issue', [MaintenanceWorkOrderPartController::class, 'issue'])
            ->whereNumber(['maintenanceWorkOrder', 'part'])->name('work-orders.parts.issue');
        Route::get('/work-orders/{maintenanceWorkOrder}/parts/{part}/transactions', [MaintenanceWorkOrderPartController::class, 'transactions'])
            ->whereNumber(['maintenanceWorkOrder', 'part'])->name('work-orders.parts.transactions');
        Route::post('/work-orders/{maintenanceWorkOrder}/evidence', [MaintenanceWorkOrderEvidenceController::class, 'store'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.evidence.store');
        Route::get('/work-orders/{maintenanceWorkOrder}/evidence', [MaintenanceWorkOrderEvidenceController::class, 'index'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.evidence.index');
        Route::get('/work-orders/{maintenanceWorkOrder}/evidence/{evidence}/download', [MaintenanceWorkOrderEvidenceController::class, 'download'])
            ->whereNumber(['maintenanceWorkOrder', 'evidence'])->name('work-orders.evidence.download');
        Route::get('/my-work-orders', [MaintenanceAssignedWorkOrderController::class, 'index'])
            ->name('my-work-orders.index');
        Route::get('/my-work-orders/{maintenanceWorkOrder}', [MaintenanceAssignedWorkOrderController::class, 'show'])
            ->whereNumber('maintenanceWorkOrder')->name('my-work-orders.show');
        Route::get('/requests/{maintenanceRequest}/history', [MaintenanceActivityHistoryController::class, 'requestHistory'])
            ->whereNumber('maintenanceRequest')->name('requests.history');
        Route::get('/work-orders/{maintenanceWorkOrder}/history', [MaintenanceActivityHistoryController::class, 'workOrderHistory'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.history');
        Route::post('/work-orders/{maintenanceWorkOrder}/cancel', MaintenanceWorkOrderCancellationController::class)
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.cancel');
        Route::post('/work-orders/{maintenanceWorkOrder}/return-for-rework', [MaintenanceWorkOrderVerificationController::class, 'returnForRework'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.return-for-rework');
        Route::post('/work-orders/{maintenanceWorkOrder}/close', [MaintenanceWorkOrderVerificationController::class, 'close'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.close');
        Route::post('/work-orders/{maintenanceWorkOrder}/start', [MaintenanceWorkOrderExecutionController::class, 'start'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.start');
        Route::post('/work-orders/{maintenanceWorkOrder}/complete', [MaintenanceWorkOrderExecutionController::class, 'complete'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.complete');
        Route::post('/work-orders/{maintenanceWorkOrder}/assign', [MaintenanceWorkOrderAssignmentController::class, 'assign'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.assign');
        Route::post('/work-orders/{maintenanceWorkOrder}/reassign', [MaintenanceWorkOrderAssignmentController::class, 'reassign'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.reassign');
        Route::get('/work-orders', [MaintenanceWorkOrderController::class, 'index'])->name('work-orders.index');
        Route::get('/work-orders/{maintenanceWorkOrder}', [MaintenanceWorkOrderController::class, 'show'])
            ->whereNumber('maintenanceWorkOrder')->name('work-orders.show');
        Route::post('/requests/{maintenanceRequest}/convert-to-work-order', MaintenanceRequestConversionController::class)
            ->whereNumber('maintenanceRequest')->name('requests.convert-to-work-order');
        Route::post('/requests/{maintenanceRequest}/cancel', MaintenanceRequestCancellationController::class)
            ->whereNumber('maintenanceRequest')->name('requests.cancel');
        Route::post('/requests/{maintenanceRequest}/close-without-wo', MaintenanceRequestResolutionController::class)
            ->whereNumber('maintenanceRequest')->name('requests.close-without-wo');
        Route::post('/requests/{maintenanceRequest}/approve', [MaintenanceRequestDecisionController::class, 'approve'])
            ->whereNumber('maintenanceRequest')->name('requests.approve');
        Route::post('/requests/{maintenanceRequest}/reject', [MaintenanceRequestDecisionController::class, 'reject'])
            ->whereNumber('maintenanceRequest')->name('requests.reject');
        Route::post('/requests/{maintenanceRequest}/review', MaintenanceRequestReviewController::class)
            ->whereNumber('maintenanceRequest')->name('requests.review');

        // ---------------------------------------------
        // KLASIFIKASI CALON ASET
        // ---------------------------------------------

        Route::patch('/item-classifications/{item}', MaintenanceItemClassificationController::class)
            ->whereNumber('item')
            ->middleware('can:maintenance.asset-items.classify')
            ->name('item-classifications.update');

        // ---------------------------------------------
        // MASTER ASET
        // ---------------------------------------------

        Route::get('/assets', [MaintenanceAssetController::class, 'index'])
            ->middleware('can:maintenance.assets.view')
            ->name('assets.index');

        Route::get('/assets/{asset}', [MaintenanceAssetController::class, 'show'])
            ->whereNumber('asset')
            ->middleware('can:maintenance.assets.view')
            ->name('assets.show');

        Route::patch('/assets/{asset}', [MaintenanceAssetController::class, 'update'])
            ->whereNumber('asset')
            ->middleware('can:maintenance.assets.manage')
            ->name('assets.update');

        // =========================================================
        // MAINTENANCE — Kandidat & Registrasi Aset dari GRN
        // =========================================================

        Route::get('/asset-candidates', [MaintenanceAssetRegistrationController::class, 'candidates'])
            ->middleware([
                'can:maintenance.assets.candidates.view',
                'can:maintenance.assets.view-all-companies',
            ])->name('asset-candidates.index');

        Route::post('/asset-registrations/from-grn', [MaintenanceAssetRegistrationController::class, 'store'])
            ->middleware([
                'can:maintenance.assets.register-from-receipt',
                'can:maintenance.assets.manage-all-companies',
            ])->name('asset-registrations.from-grn');

        // =========================================================
        // MAINTENANCE — MASTER KENDARAAN & ALAT BERAT
        // =========================================================

        Route::get('/vehicle-profiles', [MaintenanceVehicleProfileController::class, 'index'])
            ->middleware('can:maintenance.vehicles.view')
            ->name('vehicle-profiles.index');

        Route::post('/vehicle-profiles', [MaintenanceVehicleProfileController::class, 'store'])
            ->middleware('can:maintenance.vehicles.manage')
            ->name('vehicle-profiles.store');

        Route::get('/vehicle-profiles/{profile}', [MaintenanceVehicleProfileController::class, 'show'])
            ->whereNumber('profile')
            ->middleware('can:maintenance.vehicles.view')
            ->name('vehicle-profiles.show');

        Route::patch('/vehicle-profiles/{profile}', [MaintenanceVehicleProfileController::class, 'update'])
            ->whereNumber('profile')
            ->middleware('can:maintenance.vehicles.manage')
            ->name('vehicle-profiles.update');

        Route::get('/vehicle-profiles/{profile}/maintenance-plans', [MaintenancePlanController::class, 'index'])
            ->whereNumber('profile')->name('plans.index');
        Route::post('/vehicle-profiles/{profile}/maintenance-plans', [MaintenancePlanController::class, 'store'])
            ->whereNumber('profile')->name('plans.store');
        Route::get('/maintenance-plans/{plan}/versions', [MaintenancePlanController::class, 'versions'])
            ->whereNumber('plan')->name('plans.versions');
        Route::post('/maintenance-plans/{plan}/versions', [MaintenancePlanController::class, 'publish'])
            ->whereNumber('plan')->name('plans.publish');

        Route::get('/service-submissions', [MaintenanceServiceEvidenceController::class, 'index'])
            ->name('service-submissions.index');
        Route::get('/maintenance-plans/{plan}/service-submissions', [MaintenanceServiceEvidenceController::class, 'forPlan'])
            ->whereNumber('plan')->name('service-submissions.for-plan');
        Route::post('/maintenance-plans/{plan}/service-submissions', [MaintenanceServiceEvidenceController::class, 'store'])
            ->whereNumber('plan')->name('service-submissions.store');
        Route::get('/service-submissions/{submission}', [MaintenanceServiceEvidenceController::class, 'show'])
            ->whereNumber('submission')->name('service-submissions.show');
        Route::post('/service-submissions/{submission}/approve', [MaintenanceServiceEvidenceController::class, 'approve'])
            ->whereNumber('submission')->name('service-submissions.approve');
        Route::post('/service-submissions/{submission}/reject', [MaintenanceServiceEvidenceController::class, 'reject'])
            ->whereNumber('submission')->name('service-submissions.reject');
        Route::get('/maintenance-plans/{plan}/service-records', [MaintenanceServiceEvidenceController::class, 'records'])
            ->whereNumber('plan')->name('service-records.index');
        Route::get('/maintenance-plans/{plan}/service-cycles', [MaintenanceServiceEvidenceController::class, 'cycles'])
            ->whereNumber('plan')->name('service-cycles.index');

        // MAINTENANCE — Document workflow (private file endpoints follow separately)
        Route::get('/vehicle-profiles/{profile}/document-requirements', [MaintenanceDocumentWorkflowController::class, 'requirements'])
            ->name('document-requirements.index');
        Route::get('/document-requirements/{requirement}', [MaintenanceDocumentWorkflowController::class, 'requirement'])
            ->name('document-requirements.show');
        Route::post('/vehicle-profiles/{profile}/document-rules/{type}', [MaintenanceDocumentWorkflowController::class, 'proposeRule'])
            ->name('document-rules.store');
        Route::get('/document-requirements/{requirement}/rules', [MaintenanceDocumentWorkflowController::class, 'rules'])
            ->name('document-rules.index');
        Route::get('/document-rules/{rule}', [MaintenanceDocumentWorkflowController::class, 'rule'])
            ->name('document-rules.show');
        Route::post('/document-rules/{rule}/approve', [MaintenanceDocumentWorkflowController::class, 'approveRule'])
            ->name('document-rules.approve');
        Route::post('/document-rules/{rule}/reject', [MaintenanceDocumentWorkflowController::class, 'rejectRule'])
            ->name('document-rules.reject');
        Route::get('/document-requirements/{requirement}/versions', [MaintenanceDocumentWorkflowController::class, 'versions'])
            ->name('document-versions.index');
        Route::post('/document-requirements/{requirement}/versions', [MaintenanceDocumentWorkflowController::class, 'submitVersion'])
            ->name('document-versions.store');
        Route::get('/document-versions/{version}', [MaintenanceDocumentWorkflowController::class, 'version'])
            ->name('document-versions.show');
        Route::post('/document-versions/{version}/approve', [MaintenanceDocumentWorkflowController::class, 'approveVersion'])
            ->name('document-versions.approve');
        Route::post('/document-versions/{version}/reject', [MaintenanceDocumentWorkflowController::class, 'rejectVersion'])
            ->name('document-versions.reject');
        Route::get('/document-requirements/{requirement}/checks', [MaintenanceDocumentWorkflowController::class, 'checks'])
            ->name('document-checks.index');
        Route::post('/document-requirements/{requirement}/checks', [MaintenanceDocumentWorkflowController::class, 'submitCheck'])
            ->name('document-checks.store');
        Route::get('/document-checks/{check}', [MaintenanceDocumentWorkflowController::class, 'check'])
            ->name('document-checks.show');
        Route::post('/document-checks/{check}/approve', [MaintenanceDocumentWorkflowController::class, 'approveCheck'])
            ->name('document-checks.approve');
        Route::post('/document-checks/{check}/reject', [MaintenanceDocumentWorkflowController::class, 'rejectCheck'])
            ->name('document-checks.reject');

        Route::post('/document-versions/{version}/file', [MaintenanceDocumentFileController::class, 'store'])
            ->name('document-files.store');
        Route::get('/document-versions/{version}/file/download', [MaintenanceDocumentFileController::class, 'download'])
            ->name('document-files.download');
        Route::get('/document-versions/{version}/file/events', [MaintenanceDocumentFileController::class, 'events'])
            ->name('document-files.events');
        Route::get('/document-monitoring', MaintenanceDocumentMonitoringController::class)
            ->name('document-monitoring.index');

        Route::get('/notifications', [MaintenanceNotificationController::class, 'index'])->name('notifications.index');
        Route::patch('/notifications/read-all', [MaintenanceNotificationController::class, 'markAllRead'])->name('notifications.read-all');
        Route::patch('/notifications/{notification}/read', [MaintenanceNotificationController::class, 'markRead'])
            ->whereUuid('notification')->name('notifications.read');

        // Preventive reminder administration; no dispatch or collection endpoint.
        Route::get('/companies/{company}/preventive-reminder-configs', [MaintenancePreventiveReminderController::class, 'configs'])
            ->name('preventive-reminder-configs.index');
        Route::post('/companies/{company}/preventive-reminder-configs', [MaintenancePreventiveReminderController::class, 'publish'])
            ->name('preventive-reminder-configs.store');
        Route::get('/companies/{company}/preventive-reminder-configs/effective', [MaintenancePreventiveReminderController::class, 'effective'])
            ->name('preventive-reminder-configs.effective');
        Route::get('/preventive-reminder-signals', [MaintenancePreventiveReminderController::class, 'signals'])
            ->name('preventive-reminder-signals.index');
        Route::get('/preventive-reminder-signals/{signal}', [MaintenancePreventiveReminderController::class, 'signal'])
            ->name('preventive-reminder-signals.show');
        Route::get('/preventive-reminder-signals/{signal}/events', [MaintenancePreventiveReminderController::class, 'signalEvents'])
            ->name('preventive-reminder-signals.events');
        Route::get('/preventive-reminder-deliveries', [MaintenancePreventiveReminderController::class, 'deliveries'])
            ->name('preventive-reminder-deliveries.index');
        Route::get('/preventive-reminder-deliveries/{delivery}', [MaintenancePreventiveReminderController::class, 'delivery'])
            ->name('preventive-reminder-deliveries.show');
        Route::get('/preventive-reminder-deliveries/{delivery}/events', [MaintenancePreventiveReminderController::class, 'deliveryEvents'])
            ->name('preventive-reminder-deliveries.events');

        Route::get('/service-schedules', MaintenanceServiceScheduleController::class)
            ->name('service-schedules.index');

        Route::get('/operational-calendars', [MaintenanceOperationalCalendarController::class, 'index'])
            ->name('operational-calendars.index');
        Route::post('/operational-calendars', [MaintenanceOperationalCalendarController::class, 'store'])
            ->name('operational-calendars.store');
        Route::get('/operational-calendars/{calendar}/versions', [MaintenanceOperationalCalendarController::class, 'versions'])
            ->whereNumber('calendar')->name('operational-calendars.versions');
        Route::post('/operational-calendars/{calendar}/versions', [MaintenanceOperationalCalendarController::class, 'publish'])
            ->whereNumber('calendar')->name('operational-calendars.publish');
        Route::get('/national-holiday-sets', [MaintenanceNationalHolidayController::class, 'index'])
            ->name('national-holiday-sets.index');
        Route::get('/national-holiday-sets/{holidaySet}', [MaintenanceNationalHolidayController::class, 'show'])
            ->whereNumber('holidaySet')->name('national-holiday-sets.show');
        Route::post('/national-holiday-sets', [MaintenanceNationalHolidayController::class, 'store'])
            ->name('national-holiday-sets.store');

        Route::get('/vehicle-profiles/{profile}/operational-enrollments', [MaintenanceVehicleOperationalHistoryController::class, 'enrollments'])
            ->whereNumber('profile')->name('operational-enrollments.index');
        Route::post('/vehicle-profiles/{profile}/operational-enrollments', [MaintenanceVehicleOperationalHistoryController::class, 'enroll'])
            ->whereNumber('profile')->name('operational-enrollments.store');
        Route::get('/vehicle-profiles/{profile}/pic-assignments', [MaintenanceVehicleOperationalHistoryController::class, 'assignments'])
            ->whereNumber('profile')->name('pic-assignments.index');
        Route::post('/vehicle-profiles/{profile}/pic-assignments', [MaintenanceVehicleOperationalHistoryController::class, 'assign'])
            ->whereNumber('profile')->name('pic-assignments.store');

        Route::get('/vehicle-exemptions', [MaintenanceVehicleExemptionController::class, 'index'])
            ->name('vehicle-exemptions.index');
        Route::post('/vehicle-exemptions', [MaintenanceVehicleExemptionController::class, 'store'])
            ->name('vehicle-exemptions.store');
        Route::get('/vehicle-exemptions/{exemption}', [MaintenanceVehicleExemptionController::class, 'show'])
            ->whereNumber('exemption')->name('vehicle-exemptions.show');
        Route::post('/vehicle-exemptions/{exemption}/approve', [MaintenanceVehicleExemptionController::class, 'approve'])
            ->whereNumber('exemption')->name('vehicle-exemptions.approve');
        Route::post('/vehicle-exemptions/{exemption}/reject', [MaintenanceVehicleExemptionController::class, 'reject'])
            ->whereNumber('exemption')->name('vehicle-exemptions.reject');

        Route::get('/operational-control', MaintenanceOperationalControlController::class)
            ->name('operational-control.index');
        Route::get('/operational-control/compliance', MaintenanceComplianceController::class)
            ->name('operational-control.compliance');
        Route::get('/vehicle-profiles/{profile}/operational-reminders', [MaintenanceOperationalReminderController::class, 'index'])
            ->whereNumber('profile')->name('operational-reminders.index');
        Route::post('/vehicle-profiles/{profile}/operational-reminders', [MaintenanceOperationalReminderController::class, 'store'])
            ->whereNumber('profile')->name('operational-reminders.store');

        Route::prefix('vehicle-profiles/{profile}/meter-readings')->whereNumber('profile')
            ->name('meter-readings.')->group(function (): void {
                Route::get('/', [MaintenanceMeterReadingController::class, 'index'])->name('index');
                Route::get('/latest', [MaintenanceMeterReadingController::class, 'latest'])->name('latest');
                Route::get('/{reading}', [MaintenanceMeterReadingController::class, 'show'])
                    ->whereNumber('reading')->name('show');
                Route::post('/', [MaintenanceMeterReadingController::class, 'store'])->name('store');
                Route::post('/{reading}/corrections', [MaintenanceMeterReadingController::class, 'correct'])
                    ->whereNumber('reading')->name('correct');
            });

        Route::get('/requests', [MaintenanceRequestController::class, 'index'])->name('requests.index');
        Route::post('/requests', [MaintenanceRequestController::class, 'store'])->name('requests.store');
        Route::get('/requests/{maintenanceRequest}', [MaintenanceRequestController::class, 'show'])->whereNumber('maintenanceRequest')->name('requests.show');
        Route::prefix('facility-checks')->name('facility-checks.')->group(function (): void {
            Route::get('/', [MaintenanceFacilityCheckController::class, 'index'])->name('index');
            Route::post('/', [MaintenanceFacilityCheckController::class, 'store'])->name('store');
            Route::get('/{check}', [MaintenanceFacilityCheckController::class, 'show'])->whereNumber('check')->name('show');
            Route::post('/{check}/complete', [MaintenanceFacilityCheckController::class, 'complete'])->whereNumber('check')->name('complete');
            Route::post('/{check}/cancel', [MaintenanceFacilityCheckController::class, 'cancel'])->whereNumber('check')->name('cancel');
            Route::post('/{check}/followup', [MaintenanceFacilityCheckController::class, 'followup'])->whereNumber('check')->name('followup');
        });

        Route::prefix('leases')->name('leases.')->group(function (): void {
            Route::get('/', [MaintenanceLeaseController::class, 'index'])->name('index');
            Route::post('/', [MaintenanceLeaseController::class, 'store'])->name('store');
            Route::get('/due', [MaintenanceLeaseController::class, 'due'])->name('due');
            Route::get('/{lease}', [MaintenanceLeaseController::class, 'show'])->whereNumber('lease')->name('show');
            Route::post('/{lease}/terms/{term}/monitor', [MaintenanceLeaseController::class, 'monitor'])->whereNumber(['lease', 'term'])->name('monitor');
            Route::get('/{lease}/terms/{term}/history', [MaintenanceLeaseController::class, 'history'])->whereNumber(['lease', 'term'])->name('history');
            Route::post('/{lease}/files', [MaintenanceLeaseController::class, 'upload'])->whereNumber('lease')->name('files.upload');
            Route::get('/{lease}/files/{file}/download', [MaintenanceLeaseController::class, 'download'])->whereNumber(['lease', 'file'])->name('files.download');
        });

        Route::get('/ga-dashboard/companies', [MaintenanceGaReportingController::class, 'companies'])->name('ga-dashboard.companies');
        Route::get('/ga-dashboard', [MaintenanceGaReportingController::class, 'dashboard'])->name('ga-dashboard.show');
        Route::get('/ga-dashboard/export', [MaintenanceGaReportingController::class, 'dashboardExport'])->name('ga-dashboard.export');
        Route::get('/ga-reports/audit', [MaintenanceGaReportingController::class, 'audit'])->name('ga-reports.audit');
        Route::get('/ga-reports/audit/export', [MaintenanceGaReportingController::class, 'auditExport'])->name('ga-reports.audit.export');

        Route::get('/opening-asset-candidates', [MaintenanceOpeningAssetController::class, 'candidates',])->name('opening-asset-candidates.index');
        Route::post('/asset-registrations/opening', [MaintenanceOpeningAssetController::class, 'store',])->name('asset-registrations.opening');

        Route::get('/opening-assets/import/template', [MaintenanceOpeningWorkbookController::class, 'template'])->name('opening-assets.import.template');
        Route::post('/opening-assets/import/preview', [MaintenanceOpeningWorkbookController::class, 'preview'])->name('opening-assets.import.preview');
        Route::post('/opening-assets/import', [MaintenanceOpeningWorkbookController::class, 'store'])->name('opening-assets.import.store');
        Route::get('/assets/export', [MaintenanceOpeningWorkbookController::class, 'export'])->name('assets.export');
    });

    Route::prefix('notifications')->name('notifications.')->group(function (): void {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::patch('/read-all', [NotificationController::class, 'markAllRead'])->name('read-all');
        Route::patch('/{notification}/read', [NotificationController::class, 'markRead'])->whereUuid('notification')->name('read');
    });

    Route::prefix('authorization')->middleware('can:roles.manage')->group(function (): void {
        Route::get('/roles', [RoleController::class, 'index']);
        Route::post('/roles', [RoleController::class, 'store']);
        Route::patch('/roles/{role}', [RoleController::class, 'update']);
        Route::get('/permissions', [PermissionController::class, 'index']);
        Route::post('/permissions', [PermissionController::class, 'store']);
        Route::patch('/permissions/{permission}', [PermissionController::class, 'update']);
        Route::put('/users/{user}/roles', [UserRoleController::class, 'update'])->whereNumber('user');
        Route::get('/audit-logs', RbacAuditController::class);
    });

    Route::prefix('users')->name('users.')->group(function (): void {
        Route::get('/{user}/maintenance-scope', [\App\Http\Controllers\Api\V1\MaintenanceCompanyScopeController::class, 'show'])->whereNumber('user')->middleware('can:maintenance.company-scopes.manage');
        Route::put('/{user}/maintenance-scope', [\App\Http\Controllers\Api\V1\MaintenanceCompanyScopeController::class, 'update'])->whereNumber('user')->middleware('can:maintenance.company-scopes.manage');
        Route::get('/', [UserController::class, 'index'])->middleware('can:users.view')->name('index');
        Route::post('/', [UserController::class, 'store'])->middleware(['can:users.manage', 'can:roles.manage'])->name('store');
        Route::patch('/{user}', [UserController::class, 'update'])->whereNumber('user')
            ->middleware(['can:users.manage', 'can:roles.manage'])->name('update');
    });

    Route::get('/employees/me', EmployeeSelfController::class)->name('employees.me');

    Route::prefix('invoices')->name('invoices.')->group(function (): void {
        Route::get('/', [InvoiceController::class, 'index'])->middleware('can:invoices.view')->name('index');
        Route::post('/', [InvoiceController::class, 'store'])->middleware('can:invoices.manage')->name('store');
        Route::get('/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')->middleware('can:invoices.view')->name('show');
        Route::get('/{invoice}/download', [InvoiceController::class, 'download'])->whereNumber('invoice')->middleware('can:invoices.view')->name('download');
        Route::patch('/{invoice}', [InvoiceController::class, 'update'])->whereNumber('invoice')->middleware('can:invoices.manage')->name('update');
        Route::delete('/{invoice}', [InvoiceController::class, 'destroy'])->whereNumber('invoice')->middleware('can:invoices.manage')->name('destroy');
    });

    Route::prefix('payments')->name('payments.')->group(function (): void {
        Route::get('/', [PaymentController::class, 'index'])->middleware('can:payments.view')->name('index');
        Route::post('/', [PaymentController::class, 'store'])->middleware('can:payments.manage')->name('store');
        Route::get('/{payment}', [PaymentController::class, 'show'])->whereNumber('payment')->middleware('can:payments.view')->name('show');
        Route::patch('/{payment}', [PaymentController::class, 'update'])->whereNumber('payment')->middleware('can:payments.manage')->name('update');
        Route::delete('/{payment}', [PaymentController::class, 'destroy'])->whereNumber('payment')->middleware('can:payments.manage')->name('destroy');
        Route::post('/{payment}/verify', [PaymentController::class, 'verify'])->whereNumber('payment')->middleware('can:payments.verify')->name('verify');
        Route::post('/{payment}/reject', [PaymentController::class, 'reject'])->whereNumber('payment')->middleware('can:payments.verify')->name('reject');
    });

    Route::prefix('documents')->name('documents.')->group(function (): void {
        Route::get('/', [DocumentController::class, 'index'])->middleware('can:documents.view')->name('index');
        Route::post('/', [DocumentController::class, 'store'])->middleware('can:documents.manage')->name('store');
        Route::get('/{document}', [DocumentController::class, 'show'])->whereNumber('document')->middleware('can:documents.view')->name('show');
        Route::patch('/{document}', [DocumentController::class, 'update'])->whereNumber('document')->middleware('can:documents.manage')->name('update');
        Route::delete('/{document}', [DocumentController::class, 'destroy'])->whereNumber('document')->middleware('can:documents.manage')->name('destroy');
        Route::get('/{document}/download', [DocumentController::class, 'download'])->whereNumber('document')->middleware('can:documents.view')->name('download');
        foreach (['send', 'receive', 'verify'] as $action) {
            Route::post('/{document}/' . $action, [DocumentController::class, 'transition'])->whereNumber('document')->defaults('action', $action)
                ->middleware('can:documents.' . $action)->name($action);
        }
    });

    Route::prefix('companies')->name('companies.')->middleware($masterAccess)->group(function (): void {
        Route::get('/', [CompanyController::class, 'index'])->middleware('can:companies.view')->name('index');
        Route::post('/', [CompanyController::class, 'store'])->middleware('can:companies.manage')->name('store');
        Route::get('/{company}', [CompanyController::class, 'show'])->whereNumber('company')->middleware('can:companies.view')->name('show');
        Route::patch('/{company}', [CompanyController::class, 'update'])->whereNumber('company')->middleware('can:companies.manage')->name('update');
        Route::delete('/{company}', [CompanyController::class, 'destroy'])->whereNumber('company')->middleware('can:companies.manage')->name('destroy');
        Route::post('/{company}/activate', [CompanyController::class, 'activate'])->whereNumber('company')->middleware('can:companies.view')->name('activate');
    });

    Route::prefix('dashboard')->name('dashboard.')
        ->middleware('can:reports.view')
        ->group(function (): void {
            Route::get('/overview', [DashboardController::class, 'overview'])->name('overview');
            Route::get('/activity', [DashboardController::class, 'activity'])->name('activity');
            Route::get('/low-stock', [DashboardController::class, 'lowStock'])->middleware('can:inventory.view')->name('low-stock');
        });

    Route::prefix('departments')->name('departments.')->middleware($masterAccess)->group(function (): void {
        Route::get('/', [DepartmentController::class, 'index'])->middleware('can:departments.view')->name('index');
        Route::get('/{department}', [DepartmentController::class,  'show'])->middleware('can:departments.view')->name('show');
        Route::post('/', [DepartmentController::class, 'store'])->middleware('can:departments.manage')->name('store');
        Route::patch('/{department}', [DepartmentController::class, 'update'])->middleware('can:departments.manage')->name('update');
        Route::delete('/{department}', [DepartmentController::class, 'destroy'])->middleware('can:departments.manage')->name('destroy');
    });

    Route::prefix('employees')->name('employees.')->middleware($masterAccess)->group(function (): void {
        Route::get('/', [EmployeeController::class, 'index'])->middleware('can:employees.view')->name('index');
        Route::post('/', [EmployeeController::class, 'store'])->middleware('can:employees.manage')->name('store');
        Route::get('/{employee}', [EmployeeController::class, 'show'])->whereNumber('employee')->middleware('can:employees.view')->name('show');
        Route::patch('/{employee}', [EmployeeController::class, 'update'])->whereNumber('employee')->middleware('can:employees.manage')->name('update');
        Route::delete('/{employee}', [EmployeeController::class, 'destroy'])->whereNumber('employee')->middleware('can:employees.manage')->name('destroy');
    });

    Route::prefix('suppliers')->name('suppliers.')->middleware($masterAccess)->group(function (): void {
        Route::get('/suggest', [SupplierController::class, 'suggest'])->middleware('can:suppliers.view')->name('suggest');
        Route::get('/', [SupplierController::class,  'index'])->middleware('can:suppliers.view')->name('index');
        Route::post('/', [SupplierController::class, 'store'])->middleware('can:suppliers.create')->name('store');
        Route::get('/{supplier}/purchase-orders', [SupplierController::class,  'purchaseOrders'])->whereNumber('supplier')->middleware(['can:suppliers.view', 'can:po.view'])->name('purchase-orders');
        Route::get('/{supplier}', [SupplierController::class,  'show'])->whereNumber('supplier')->middleware('can:suppliers.view')->name('show');
        Route::patch('/{supplier}', [SupplierController::class,  'update'])->whereNumber('supplier')->middleware('can:suppliers.update')->name('update');
        Route::delete('/{supplier}', [SupplierController::class,  'destroy'])->whereNumber('supplier')->middleware('can:suppliers.delete')->name('destroy');
    });

    Route::prefix('categories')->name('categories.')->group(function (): void {
        Route::get('/', [CategoryController::class,  'index'])->middleware('can:categories.view')->name('index');
        Route::post('/', [CategoryController::class,  'store'])->middleware('can:categories.manage')->name('store');
        Route::get('/{category}', [CategoryController::class,   'show'])->whereNumber('category')->middleware('can:categories.view')->name('show');
        Route::patch('/{category}', [CategoryController::class, 'update'])->whereNumber('category')->middleware('can:categories.manage')->name('update');
        Route::delete('/{category}', [CategoryController::class, 'destroy'])->whereNumber('category')->middleware('can:categories.manage')->name('destroy');
    });

    Route::prefix('items')->name('items.')->group(function () use ($masterAccess): void {
        Route::get('/', [ItemController::class, 'index'])->middleware('can:items.view')->name('index');
        Route::post('/', [ItemController::class,  'store'])->name('store');
        Route::get('/category-options', [CategoryController::class, 'itemOptions'])->name('category-options');
        Route::get('/{item}', [ItemController::class, 'show'])->whereNumber('item')->middleware('can:items.view')->name('show');
        Route::patch('/{item}', [ItemController::class, 'update'])->whereNumber('item')->middleware([$masterAccess, 'can:items.manage'])->name('update');
        Route::delete('/{item}', [ItemController::class, 'destroy'])->whereNumber('item')->middleware([$masterAccess, 'can:items.manage'])->name('destroy');
    });

    Route::post('/items/{item}/stock-adjustments', [StockAdjustmentController::class, 'store'])->whereNumber('item')->middleware('can:inventory.adjust')->name('inventory.adjustments.store');
    Route::get('/stock-adjustments', [StockAdjustmentController::class, 'index'])->middleware('can:inventory.view')->name('inventory.adjustments.index');
    Route::get('/stock-adjustments/{stockAdjustment}', [StockAdjustmentController::class, 'show'])->whereNumber('stockAdjustment')->middleware('can:inventory.view')->name('inventory.adjustments.show');
    Route::get('/stock-movements', [StockMovementController::class, 'index'])->middleware('can:inventory.view')->name('inventory.movements.index');

    Route::get('/taxes/options', TaxOptionController::class)->middleware('can:taxes.view')->name('taxes.options');

    Route::prefix('tax-types')->name('tax-types.')->middleware($masterAccess)->group(function (): void {
        Route::get('/', [TaxTypeController::class, 'index'])->middleware('can:taxes.view')->name('index');
        Route::post('/', [TaxTypeController::class, 'store'])->middleware('can:taxes.manage')->name('store');
        Route::get('/{taxType}', [TaxTypeController::class, 'show'])->whereNumber('taxType')->middleware('can:taxes.view')->name('show');
        Route::patch('/{taxType}', [TaxTypeController::class, 'update'])->whereNumber('taxType')->middleware('can:taxes.manage')->name('update');
        Route::delete('/{taxType}', [TaxTypeController::class, 'destroy'])->whereNumber('taxType')->middleware('can:taxes.manage')->name('destroy');
    });

    Route::prefix('tax-rates')->name('tax-rates.')->middleware($masterAccess)->group(function (): void {
        Route::get('/', [TaxRateController::class, 'index'])->middleware('can:taxes.view')->name('index');
        Route::post('/', [TaxRateController::class, 'store'])->middleware('can:taxes.manage')->name('store');
        Route::post('/import/refnusa', [TaxRateController::class, 'importRefnusa'])->middleware('can:taxes.manage')->name('import.refnusa');
        Route::get('/{taxRate}', [TaxRateController::class, 'show'])->whereNumber('taxRate')->middleware('can:taxes.view')->name('show');
        Route::patch('/{taxRate}', [TaxRateController::class, 'update'])->whereNumber('taxRate')->middleware('can:taxes.manage')->name('update');
        Route::delete('/{taxRate}', [TaxRateController::class, 'destroy'])->whereNumber('taxRate')->middleware('can:taxes.manage')->name('destroy');
    });

    Route::prefix('purchase-orders')->name('purchase-orders.')->group(function (): void {
        Route::get('/suggestions/companies', [CompanyController::class, 'index'])
            ->middleware(['can:po.view', 'can:companies.view'])->name('suggestions.companies');
        Route::middleware(['can:po.view', PermissionMiddleware::using(['po.create', 'po.update'])])->group(function (): void {
            Route::get('/suggestions/employees', [PurchaseOrderSuggestionController::class, 'employees'])->name('suggestions.employees');
            Route::get('/suggestions/departments', [PurchaseOrderSuggestionController::class, 'departments'])->name('suggestions.departments');
        });
        Route::get('/suggestions/suppliers', [PurchaseOrderSuggestionController::class, 'suppliers'])
            ->middleware(['can:po.view', 'can:suppliers.view'])->name('suggestions.suppliers');
        Route::get('/suggestions/items', [PurchaseOrderSuggestionController::class, 'items'])
            ->middleware(['can:po.view', 'can:items.view'])->name('suggestions.items');
        Route::get('/suggestions/categories', [CategoryController::class, 'options'])
            ->middleware(['can:po.view', 'can:items.manage'])->name('suggestions.categories');
        Route::get('/approvals', [PurchaseOrderController::class, 'approvals'])
            ->middleware(['can:po.view', RoleMiddleware::using(['hr', 'general_manager', 'super_admin'])])->name('approvals.index');
        Route::get('/', [PurchaseOrderController::class, 'index'])->middleware('can:po.view')->name('index');
        Route::post('/', [PurchaseOrderController::class, 'store'])->middleware('can:po.create')->name('store');
        Route::get('/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->whereNumber('purchaseOrder')->middleware('can:po.view')->name('show');
        Route::post('/{purchaseOrder}/invoice-document', [PurchaseOrderInvoiceController::class, 'store'])
            ->whereNumber('purchaseOrder')->middleware(['can:po.view', 'can:po.update'])->name('invoice-document.store');
        Route::get('/{purchaseOrder}/invoice-document', [PurchaseOrderInvoiceController::class, 'download'])
            ->whereNumber('purchaseOrder')->middleware('can:po.view')->name('invoice-document.download');
        Route::patch('/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->whereNumber('purchaseOrder')->middleware('can:po.update')->name('update');
        Route::delete('/{purchaseOrder}', [PurchaseOrderController::class, 'destroy'])->whereNumber('purchaseOrder')->middleware('can:po.update')->name('destroy');
        Route::post('/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit'])->whereNumber('purchaseOrder')->middleware('can:po.submit')->name('submit');
        Route::post('/{purchaseOrder}/approvals/{step}/approve', [PurchaseOrderController::class, 'approve'])->whereNumber('purchaseOrder')->whereIn('step', ['hr', 'gm'])->name('approvals.approve');
        Route::post('/{purchaseOrder}/approvals/{step}/reject', [PurchaseOrderController::class, 'reject'])->whereNumber('purchaseOrder')->whereIn('step', ['hr', 'gm'])->name('approvals.reject');
        Route::post('/{purchaseOrder}/send', [PurchaseOrderController::class, 'send'])->whereNumber('purchaseOrder')->middleware('can:po.send')->name('send');
        Route::post('/{purchaseOrder}/supplier-confirm', [PurchaseOrderController::class, 'supplierConfirm'])->whereNumber('purchaseOrder')->middleware('can:po.supplier-confirm')->name('supplier-confirm');
        Route::post('/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('purchaseOrder')->middleware('can:po.update')->name('cancel');
        Route::post('/{purchaseOrder}/cancellations/{cancellation}/{decision}', [PurchaseOrderController::class, 'decideCancellation'])
            ->whereNumber(['purchaseOrder', 'cancellation'])->whereIn('decision', ['approve', 'reject'])
            ->middleware(['can:po.view', RoleMiddleware::using('hr')])->name('cancellations.decide');
    });

    Route::prefix('orders')->name('orders.')->middleware('can:orders.view')->group(function (): void {
        Route::get('/', [OrderController::class, 'index'])->name('index');
        Route::get('/summary', [OrderController::class, 'summary'])->name('summary');
        Route::get('/{order}', [OrderController::class, 'show'])->whereNumber('order')->name('show');
        Route::get('/{order}/invoice-document', [PurchaseOrderInvoiceController::class, 'downloadForOrder'])->whereNumber('order')->name('invoice-document.download');
        Route::get('/{order}/receipts', [OrderController::class, 'receipts'])->whereNumber('order')->name('receipts');
    });

    Route::prefix('goods-receipts')->name('goods-receipts.')->group(function (): void {
        Route::get('/purchase-orders', [ReceivingPurchaseOrderController::class, 'index'])->middleware('can:grn.create')->name('purchase-orders.index');
        Route::get('/purchase-orders/{purchaseOrder}', [ReceivingPurchaseOrderController::class, 'show'])->whereNumber('purchaseOrder')->middleware('can:grn.create')->name('purchase-orders.show');
        Route::get('/', [GoodsReceiptController::class, 'index'])->middleware('can:grn.view')->name('index');
        Route::post('/', [GoodsReceiptController::class, 'store'])->middleware('can:grn.create')->name('store');
        Route::get('/{goodsReceipt}', [GoodsReceiptController::class,  'show'])->whereNumber('goodsReceipt')->middleware('can:grn.view')->name('show');
        Route::patch('/{goodsReceipt}', [GoodsReceiptController::class,  'update'])->whereNumber('goodsReceipt')->middleware('can:grn.create')->name('update');
        Route::post('/{goodsReceipt}/confirm', [GoodsReceiptController::class,   'confirm'])->whereNumber('goodsReceipt')->middleware('can:grn.confirm')->name('confirm');
        Route::post('/{goodsReceipt}/corrections', [GoodsReceiptController::class, 'correct'])->whereNumber('goodsReceipt')->middleware(['can:grn.create', 'can:inventory.adjust'])->name('corrections.store');
    });

    Route::prefix('distributions')->name('distributions.')->group(function (): void {
        Route::get('/recipients', [DistributionController::class, 'recipients'])->name('recipients');
        Route::get('/', [DistributionController::class, 'index'])->name('index');
        Route::post('/', [DistributionController::class, 'store'])->name('store');

        Route::get('/{distribution}', [DistributionController::class, 'show'])->whereNumber('distribution')->name('show');
        Route::patch('/{distribution}/transaction-number', [DistributionController::class, 'transactionNumber'])->whereNumber('distribution')->middleware('can:distribution.create')->name('transaction-number.update');
        Route::post('/{distribution}/approve', [DistributionController::class, 'approve'])->whereNumber('distribution')->middleware('can:distribution.approve')->name('approve');
        Route::post('/{distribution}/reject', [DistributionController::class, 'reject'])->whereNumber('distribution')->middleware('can:distribution.reject')->name('reject');
        Route::post('/{distribution}/prepare', [DistributionController::class, 'prepare'])->whereNumber('distribution')->middleware('can:distribution.prepare')->name('prepare');
        Route::post('/{distribution}/send', [DistributionController::class, 'send'])->whereNumber('distribution')->middleware('can:distribution.send')->name('send');
        // Self-service: tanpa permission operasional, identitas penerima wajib cocok di Action.
        Route::post('/{distribution}/receive', [DistributionController::class, 'receive'])->whereNumber('distribution')->name('receive');
    });
});

<?php
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\EnforceEdition;
use App\Http\Controllers\RestoFlowController as RF;
use App\Http\Controllers\RestoFlowOperationsController as Ops;
use App\Http\Controllers\RestoFlowCashController as Cash;
use App\Http\Controllers\RestoFlowClosingController as Closing;
use App\Http\Controllers\FinancialAuditController as FinancialAuditLog;
use App\Http\Controllers\ManagerOnboardingController as ManagerOnboarding;
use App\Http\Controllers\TakeawayController as Takeaway;
use App\Http\Controllers\PrinterManagementController as Printing;
use App\Http\Controllers\SaaSAdminController as SaaSAdmin;
use App\Http\Controllers\SubscriptionNoticeController as SubscriptionNotices;
use App\Http\Controllers\FloorPlanController as FloorPlan;
use App\Http\Controllers\TableReservationController as Reservations;
use App\Http\Controllers\CustomerFeedbackController as Feedback;
use App\Http\Controllers\TableSessionController as TableSessions;
use App\Http\Controllers\SyncController as Sync;
use App\Http\Controllers\GroupOwnerController as GroupOwner;
use App\Http\Controllers\SyncEnrollmentController as SyncEnrollment;
use App\Http\Controllers\SyncCloudController as SyncCloud;
use App\Http\Controllers\SyncFinancialController as SyncFinancial;
use App\Http\Controllers\BillingWebhookController as BillingWebhook;
use App\Http\Controllers\SaasLicenseController as SaasLicense;
Route::get('/health', fn () => [
    'status' => 'ok', 'service' => 'restoflow-'.config('edition.mode'),
    'edition' => config('edition.mode'),
]);
// Public endpoint, but only explicitly registered provider adapters may accept events.
Route::middleware(EnforceEdition::class.':v3')->group(function () {
    Route::post('/billing/webhooks/{provider}', [BillingWebhook::class, 'receive'])
        ->where('provider', '[a-z0-9][a-z0-9_-]{0,39}')
        ->middleware('throttle:billing-webhooks');
    Route::post('/sync/v1/events',[Sync::class,'ingest'])->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/financial-events',[SyncFinancial::class,'ingest'])->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/financial-watermarks',[SyncFinancial::class,'reportWatermark'])->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/license/grant',[SaasLicense::class,'issue'])->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/license/apply',[SaasLicense::class,'apply'])->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/keys',[SyncCloud::class,'installKeyRing'])->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/devices/{installationUuid}/revoke',[SyncCloud::class,'revokeInstallation'])
        ->whereUuid('installationUuid')->middleware('throttle:sync-ingest');
    Route::get('/sync/v1/events/pending',[SyncCloud::class,'pending'])->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/events/{eventUuid}/ack',[SyncCloud::class,'acknowledge'])->whereUuid('eventUuid')->middleware('throttle:sync-ingest');
    Route::post('/sync/v1/enroll',[SyncEnrollment::class,'registerBranch'])->middleware('throttle:sync-enrollment');
});
Route::post('/login/{space}',[RF::class,'login'])->whereIn('space',['business','admin'])->middleware('throttle:8,1');
Route::middleware(EnforceEdition::class.':v3')->group(function () {
    Route::post('/group-owner/invitations/accept',[GroupOwner::class,'acceptInvitation'])->middleware('throttle:group-owner-invitation-accept');
    Route::post('/business/manager-invitations/accept',[ManagerOnboarding::class,'acceptInvitation'])->middleware('throttle:manager-invitation-accept');
});
Route::get('/menu/{token}',[RF::class,'menu'])->middleware('throttle:120,1');
Route::post('/menu/{token}/orders',[RF::class,'placeOrder'])->middleware('throttle:12,1');
Route::post('/tracking',[RF::class,'tracking'])->middleware('throttle:60,1');
Route::middleware(EnforceEdition::class.':v3')->group(function () {
    Route::post('/tracking/feedback',[Feedback::class,'submit'])->middleware('throttle:12,1');
});
Route::post('/menu/{token}/service',[Ops::class,'requestService'])->middleware('throttle:8,1');
Route::middleware(['auth:sanctum', EnforceEdition::class.':staff', 'throttle:120,1'])->group(function(){
    Route::post('/logout',[RF::class,'logout']);
    Route::get('/user',[RF::class,'user']);
    Route::prefix('admin')->middleware(EnforceEdition::class.':v3')->group(function(){
        Route::get('/restaurants',[RF::class,'restaurants']);Route::post('/restaurants',[RF::class,'createRestaurant'])->middleware('throttle:10,1');Route::patch('/restaurants/{id}',[RF::class,'updateRestaurant'])->whereNumber('id');
        Route::get('/saas/dashboard',[SaaSAdmin::class,'dashboard']);
        Route::get('/saas/plans',[SaaSAdmin::class,'plans']);Route::post('/saas/plans',[SaaSAdmin::class,'createPlan'])->middleware('throttle:30,1');Route::patch('/saas/plans/{id}',[SaaSAdmin::class,'updatePlan'])->whereNumber('id')->middleware('throttle:30,1');
        Route::get('/saas/catalog',[SaaSAdmin::class,'catalog']);Route::post('/saas/catalog',[SaaSAdmin::class,'createCatalogItem'])->middleware('throttle:30,1');Route::patch('/saas/catalog/{id}',[SaaSAdmin::class,'updateCatalogItem'])->whereNumber('id')->middleware('throttle:30,1');
        Route::put('/saas/restaurants/{restaurantId}/subscription',[SaaSAdmin::class,'updateSubscription'])->whereNumber('restaurantId')->middleware('throttle:30,1');
        Route::get('/saas/restaurants/{restaurantId}/events',[SaaSAdmin::class,'events'])->whereNumber('restaurantId');
        Route::get('/saas/groups',[SaaSAdmin::class,'groups']);Route::post('/saas/groups',[SaaSAdmin::class,'createGroup'])->middleware('throttle:30,1');
        Route::put('/saas/groups/{groupId}/members',[SaaSAdmin::class,'updateGroupMembers'])->whereNumber('groupId')->middleware('throttle:30,1');
        Route::post('/saas/groups/{groupId}/owner-invitations',[SaaSAdmin::class,'inviteGroupOwner'])->whereNumber('groupId')->middleware('throttle:group-owner-invites');
        Route::get('/saas/groups/{groupId}/report',[SaaSAdmin::class,'groupReport'])->whereNumber('groupId');
    });
    Route::prefix('business')->group(function(){
        Route::middleware(EnforceEdition::class.':v3')->group(function () {
            Route::get('/subscription/notices',[SubscriptionNotices::class,'index']);
            Route::get('/sync/status',[Sync::class,'status']);
            Route::post('/sync/branches/{branchId}/enroll',[SyncEnrollment::class,'enrollBranch'])->whereNumber('branchId')->middleware('throttle:sync-provision');
            Route::post('/sync/branches/{branchId}/devices',[Sync::class,'provisionDevice'])->whereNumber('branchId')->middleware('throttle:sync-provision');
            Route::post('/sync/devices/{deviceUuid}/revoke',[Sync::class,'revokeDevice'])->whereUuid('deviceUuid')->middleware('throttle:sync-provision');
            Route::post('/sync/branches/{branchId}/rotate-key',[Sync::class,'rotateBranchKey'])->whereNumber('branchId')->middleware('throttle:sync-provision');
            Route::post('/sync/branches/{branchId}/approvers',[Sync::class,'assignBranchApprover'])->whereNumber('branchId')->middleware('throttle:sync-provision');
            Route::delete('/sync/branches/{branchId}/approvers/{managerId}',[Sync::class,'revokeBranchApprover'])
                ->whereNumber(['branchId','managerId'])->middleware('throttle:sync-provision');
            Route::get('/sync/conflicts',[Sync::class,'conflicts']);
            Route::post('/sync/conflicts/{eventUuid}/decision',[Sync::class,'decideConflict'])
                ->whereUuid('eventUuid')->middleware('throttle:12,1');
        });
        Route::get('/printing',[Printing::class,'index']);
        Route::middleware(EnforceEdition::class.':v3')->group(function () {
            Route::post('/printing/branches',[Printing::class,'createBranch'])->middleware('throttle:12,1');
            Route::patch('/printing/branches/{id}',[Printing::class,'updateBranch'])->whereNumber('id');
        });
        Route::post('/printing/printers',[Printing::class,'createPrinter'])->middleware('throttle:12,1');
        Route::patch('/printing/printers/{id}',[Printing::class,'updatePrinter'])->whereNumber('id');
        Route::post('/printing/routes',[Printing::class,'saveRoute'])->middleware('throttle:30,1');
        Route::delete('/printing/routes/{id}',[Printing::class,'deleteRoute'])->whereNumber('id');
        Route::post('/printing/printers/{id}/test',[Printing::class,'testPrint'])->whereNumber('id')->middleware('throttle:6,1');
        Route::post('/printing/jobs/{id}/retry',[Printing::class,'retry'])->whereNumber('id')->middleware('throttle:12,1');
        Route::get('/takeaway',[Takeaway::class,'index']);
        Route::patch('/takeaway/payment-mode',[Takeaway::class,'updatePaymentMode'])
            ->middleware([EnforceEdition::class.':v3', 'throttle:12,1']);
        Route::post('/takeaway/orders',[Takeaway::class,'create'])->middleware('throttle:12,1');
        Route::patch('/takeaway/orders/{id}',[Takeaway::class,'updateStatus'])->whereNumber('id');
        Route::patch('/takeaway/orders/{id}/items',[Takeaway::class,'modifyItems'])->whereNumber('id');
        Route::post('/takeaway/items/{itemId}',[Takeaway::class,'updateItem'])->whereNumber('itemId');
        Route::post('/takeaway/orders/{id}/payments',[Takeaway::class,'pay'])->whereNumber('id')->middleware('throttle:12,1');
        Route::middleware(EnforceEdition::class.':v3')->group(function () {
            Route::get('/manager-invitations',[ManagerOnboarding::class,'invitations']);
            Route::post('/manager-invitations',[ManagerOnboarding::class,'createInvitation'])->middleware('throttle:manager-invites');
            Route::get('/pack05/readiness',[ManagerOnboarding::class,'readiness']);
            Route::post('/pack05/activate',[ManagerOnboarding::class,'activate'])->middleware('throttle:pack05-activation');
        });
        Route::get('/closing/preview',[Closing::class,'preview']);
        Route::get('/closing/history',[Closing::class,'history']);
        Route::get('/closing/history/{id}',[Closing::class,'show'])->whereNumber('id');
        Route::patch('/closing/settings',[Closing::class,'updateCutoff']);
        Route::post('/closing',[Closing::class,'close'])->middleware('throttle:12,1');
        Route::get('/cash/overview',[Cash::class,'overview']);
        Route::post('/cash/approval-pin',[Cash::class,'setApprovalPin'])->middleware('throttle:financial-approvals');
        Route::patch('/cash/approval-policy',[Cash::class,'updateApprovalPolicy']);
        Route::post('/cash/drawers',[Cash::class,'createDrawer']);
        Route::middleware(EnforceEdition::class.':v3')->group(function () {
            Route::patch('/cash/drawers/{drawerId}/branch',[Cash::class,'assignDrawerBranch'])->whereNumber('drawerId');
        });
        Route::post('/cash/movements',[Cash::class,'createMovement'])->middleware('throttle:financial-approvals');
        Route::get('/audit',[FinancialAuditLog::class,'index']);
        Route::get('/operations',[Ops::class,'operations']);
        Route::middleware(EnforceEdition::class.':lite')->group(function () {
            Route::get('/daily-summary', [Closing::class, 'dailySummary']);
            Route::get('/operations/tables/{id}/menu', [RF::class, 'staffTableMenu'])->whereNumber('id');
            Route::post('/operations/tables/{id}/orders', [RF::class, 'placeStaffOrder'])
                ->whereNumber('id')->middleware('throttle:30,1');
        });
        Route::get('/employees',[Ops::class,'employees']);
        Route::post('/employees',[Ops::class,'createEmployee']);
        Route::patch('/employees/{id}',[Ops::class,'updateEmployee'])->whereNumber('id');
        Route::post('/employees/{id}/reset-password',[Ops::class,'resetEmployeePassword'])->whereNumber('id')->middleware('throttle:employee-password-reset');
        Route::patch('/operations/orders/{id}',[Ops::class,'transition'])->whereNumber('id');
        Route::patch('/operations/orders/{id}/items',[Ops::class,'modifyOrderItems'])->whereNumber('id');
        Route::post('/operations/items/{id}/ready',[Ops::class,'markItemReady'])->whereNumber('id');
        Route::post('/operations/requests/{id}/resolve',[Ops::class,'updateServiceRequest'])->whereNumber('id');
        Route::post('/operations/tables/{id}/payments',[Ops::class,'pay'])->whereNumber('id');
        Route::get('/dashboard',[RF::class,'dashboard']);Route::patch('/settings',[RF::class,'settings']);
        Route::post('/categories',[RF::class,'createCategory']);Route::post('/products',[RF::class,'createProduct']);Route::patch('/products/{id}',[RF::class,'updateProduct'])->whereNumber('id');
        Route::middleware(EnforceEdition::class.':v3')->group(function () {
            Route::get('/catalog',[RF::class,'centralCatalog']);Route::post('/catalog/import',[RF::class,'importCatalogProduct'])->middleware('throttle:30,1');
            Route::get('/branches/{branchId}/products',[RF::class,'branchProducts'])->whereNumber('branchId');
            Route::put('/branches/{branchId}/products/{productId}/override',[RF::class,'saveBranchProductOverride'])->whereNumber('branchId')->whereNumber('productId');
        });
        Route::post('/products/{productId}/options',[RF::class,'createProductOption'])->whereNumber('productId');Route::patch('/product-options/{optionId}',[RF::class,'updateProductOption'])->whereNumber('optionId');
        Route::patch('/products/{productId}/food-info',[RF::class,'updateProductFoodDeclarations'])->whereNumber('productId');
        Route::patch('/product-options/{optionId}/food-info',[RF::class,'updateOptionFoodDeclarations'])->whereNumber('optionId');
        Route::post('/products/{productId}/option-groups',[RF::class,'createProductOptionGroup'])->whereNumber('productId');Route::patch('/option-groups/{groupId}',[RF::class,'updateProductOptionGroup'])->whereNumber('groupId');
        Route::post('/tables',[RF::class,'createTable']);Route::post('/tables/{id}/open',[RF::class,'openTable'])->whereNumber('id');Route::post('/tables/{id}/close',[RF::class,'closeTable'])->whereNumber('id');
        Route::post('/tables/{sourceTableId}/transfer',[TableSessions::class,'transfer'])->whereNumber('sourceTableId')->middleware('throttle:20,1');
        Route::post('/tables/{sourceTableId}/merge',[TableSessions::class,'merge'])->whereNumber('sourceTableId')->middleware('throttle:20,1');
        Route::middleware(EnforceEdition::class.':v3')->group(function () {
            Route::patch('/tables/{id}/branch',[RF::class,'updateTableBranch'])->whereNumber('id');
            Route::post('/floor-zones',[FloorPlan::class,'createZone'])->middleware('throttle:30,1');
            Route::patch('/floor-zones/{zoneId}',[FloorPlan::class,'updateZone'])->whereNumber('zoneId');
            Route::delete('/floor-zones/{zoneId}',[FloorPlan::class,'deleteZone'])->whereNumber('zoneId');
            Route::patch('/floor-zones/{zoneId}/prices/{productId}',[FloorPlan::class,'setZoneProductPrice'])->whereNumber('zoneId')->whereNumber('productId');
            Route::put('/tables/{tableId}/layout',[FloorPlan::class,'placeTable'])->whereNumber('tableId');
            Route::get('/reservations',[Reservations::class,'index']);
            Route::post('/reservations',[Reservations::class,'store'])->middleware('throttle:30,1');
            Route::post('/reservations/{reservationId}/cancel',[Reservations::class,'cancel'])
                ->whereNumber('reservationId')->middleware('throttle:30,1');
            Route::get('/feedback',[Feedback::class,'summary']);
        });
        Route::patch('/orders/{id}',[RF::class,'updateOrder'])->whereNumber('id');
    });
    Route::prefix('group-owner')->middleware(EnforceEdition::class.':v3')->group(function(){
        Route::get('/groups',[GroupOwner::class,'groups']);
        Route::get('/groups/{groupId}/branches',[GroupOwner::class,'branches'])->whereNumber('groupId');
        Route::get('/groups/{groupId}/branches/{branchId}/products',[GroupOwner::class,'branchProducts'])
            ->whereNumber(['groupId','branchId']);
        Route::post('/groups/{groupId}/sync/enrollments',[GroupOwner::class,'createSyncEnrollment'])->whereNumber('groupId')->middleware('throttle:group-owner-sync');
        Route::post('/groups/{groupId}/branches/{branchId}/installations/{installationUuid}/revoke',
            [GroupOwner::class,'revokeSyncInstallation'])->whereNumber(['groupId','branchId'])->whereUuid('installationUuid')
            ->middleware('throttle:group-owner-sync');
        Route::put('/groups/{groupId}/branches/{branchId}/products/{productUuid}/price',
            [GroupOwner::class,'publishBranchPrice'])->whereNumber(['groupId','branchId'])->whereUuid('productUuid')
            ->middleware('throttle:group-owner-sync');
        Route::get('/groups/{groupId}/sync/conflicts',[GroupOwner::class,'syncConflicts'])->whereNumber('groupId');
        Route::get('/groups/{groupId}/branches/{branchId}/financial-reconciliation',
            [GroupOwner::class,'financialReconciliation'])->whereNumber(['groupId','branchId']);
        Route::post('/groups/{groupId}/sync/conflicts/{eventUuid}/decision',[GroupOwner::class,'decideSyncConflict'])
            ->whereNumber('groupId')->whereUuid('eventUuid')->middleware('throttle:group-owner-sync');
    });
});

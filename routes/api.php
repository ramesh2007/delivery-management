<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\ShopifyController;
//admin
use App\Http\Controllers\Api\Admin\OrderStatusApiController;
use App\Http\Controllers\Api\Admin\DriverManagementController;
use App\Http\Controllers\Api\Admin\PaymentsManagementController;
use App\Http\Controllers\Api\Admin\ScheduleController;
use App\Http\Controllers\Api\Admin\PickerAdminController;
use App\Http\Controllers\Api\Admin\PackerAdminController;
use App\Http\Controllers\Api\Admin\ScheduledInstallationController;
use App\Http\Controllers\Api\Admin\InstallationLevelController;
use App\Http\Controllers\Api\Admin\FlagController;
use App\Http\Controllers\Api\Admin\ReturnReplacementController;
use App\Http\Controllers\Api\Admin\ScheduleTechnicianController;
use App\Http\Controllers\Api\Admin\DeliveryScheduleSettingsController;
use App\Http\Controllers\Api\Admin\DeliverySlaSettingsController;
use App\Http\Controllers\Api\Admin\DeliveryBenchmarkSettingsController;

//Mobile App Controllers
use App\Http\Controllers\Api\OrderManagementController;
use App\Http\Controllers\Api\Mobile\PackerManagementController;
use App\Http\Controllers\Api\Mobile\PickerManagementController;
use App\Http\Controllers\Api\Mobile\DeliveryManagementController;
use App\Http\Controllers\Api\Mobile\DiscrepancyController;
use App\Http\Controllers\Api\Mobile\ScheduledInstallationMobileController;
use App\Http\Controllers\Api\Mobile\DashboardController;
use App\Http\Controllers\Api\Mobile\MainwareHousePickerManagementController;

//customer care
use App\Modules\CustomerCare\Controllers\HealthController;
use App\Modules\CustomerCare\Controllers\WhatsAppWebhookController;
use App\Modules\CustomerCare\Controllers\WhatsAppTestController;
use App\Modules\CustomerCare\Controllers\MessengerWebhookController;
use App\Modules\CustomerCare\Controllers\InstagramWebhookController;
use App\Modules\CustomerCare\Controllers\ConversationController;
use App\Modules\CustomerCare\Controllers\CustomerOrderHistoryController;


Route::post('/login', [AuthController::class, 'login']);
Route::post('/users', [UserController::class, 'store']); // Public registration

// Top-level aliases for installation & scheduled orders (backwards compatibility)
Route::match(['get', 'post'], '/orders/status/installation', [OrderStatusApiController::class, 'installationOrders']);
Route::match(['get', 'post'], '/orders/installation', [OrderStatusApiController::class, 'installationOrders']);
Route::match(['get', 'post'], '/orders/status/scheduled-items', [ScheduleController::class, 'scheduledItems']);
Route::match(['get', 'post'], '/orders/scheduled-items', [ScheduleController::class, 'scheduledItems']);

//Admin Routes
Route::prefix('admin')->group(function () {
    Route::get('/ping', [\App\Http\Controllers\Api\ResourceController::class, 'ping']);

    // Dedicated Order Status List Endpoints (Paginated for Large Datasets)
    Route::get('/orders/status/all', [OrderStatusApiController::class, 'all']);
    Route::get('/orders/all', [OrderStatusApiController::class, 'all']);

    Route::get('/orders/status/new', [OrderStatusApiController::class, 'newOrders']);
    Route::get('/orders/new', [OrderStatusApiController::class, 'newOrders']);

    Route::get('/orders/status/ready-to-assign', [OrderStatusApiController::class, 'readyToAssign']);
    Route::get('/orders/ready-to-assign', [OrderStatusApiController::class, 'readyToAssign']);

    Route::get('/orders/status/picking', [OrderStatusApiController::class, 'picking']);
    Route::get('/orders/picking', [OrderStatusApiController::class, 'picking']);

    Route::get('/orders/status/picked', [OrderStatusApiController::class, 'picked']);
    Route::get('/orders/picked', [OrderStatusApiController::class, 'picked']);

    Route::get('/orders/status/packing', [OrderStatusApiController::class, 'packing']);
    Route::get('/orders/packing', [OrderStatusApiController::class, 'packing']);

    Route::get('/orders/status/in-delivery', [OrderStatusApiController::class, 'inDelivery']);
    Route::get('/orders/in-delivery', [OrderStatusApiController::class, 'inDelivery']);
    Route::match(['get', 'post'], '/orders/status/delivered', [OrderStatusApiController::class, 'delivered']);
    //order details by order id 
    Route::match(['get', 'post'], '/order-details/{order_id}', [OrderStatusApiController::class, 'orderDetails']);

    Route::match(['get', 'post'], '/orders/status/installation', [OrderStatusApiController::class, 'installationOrders']);
    Route::match(['get', 'post'], '/orders/installation', [OrderStatusApiController::class, 'installationOrders']);
    Route::match(['get', 'post'], '/orders/status/installation-items', [OrderStatusApiController::class, 'installationOrders']);
    Route::match(['get', 'post'], '/orders/installation-items', [OrderStatusApiController::class, 'installationOrders']);
    Route::match(['get', 'post'], '/orders/status/cancelled-delivery', [OrderStatusApiController::class, 'cancelledDelivery']);
    Route::match(['get', 'post'], '/orders/cancelled-delivery', [OrderStatusApiController::class, 'cancelledDelivery']);



    //driver assignment endpoints
    Route::post('/driver/assign', [DriverManagementController::class, 'assignDriver']);
    Route::post('/orders/assign-driver', [DriverManagementController::class, 'assignDriver']);
    Route::post('/resource/sales-order/assign-driver', [DriverManagementController::class, 'assignDriver']);
    // Driver Management & Order Assignment Endpoints (React.js Frontend & Flutter App)
    Route::get('/get-drivers-list', [DriverManagementController::class, 'index']);
    Route::get('/drivers', [DriverManagementController::class, 'index']);
    // Payment Status Update Endpoint
    Route::post('/orders/update-payment-status', [PaymentsManagementController::class, 'updatePaymentStatus']);



    // Scheduled and Installation Controller

    Route::match(['get', 'post'], '/scheduled-installation', [ScheduledInstallationController::class, 'store']);
    Route::get('/scheduled-installation/list', [ScheduledInstallationController::class, 'index']);

    // Flagged Orders Management Endpoints

    Route::get('/orders/flagged', [FlagController::class, 'index']);

    // Create Return / Replacement Endpoint
    Route::post('/orders/return-replacement', [ReturnReplacementController::class, 'createReturnReplacement']);
    Route::get('/orders/get-return-replacements', [ReturnReplacementController::class, 'getReturnReplacements']);

    // Schedule Endpoints (Assignment & Item-wise Scheduled Listing)
    Route::post('/schedule/assign/{order_item_id?}', [ScheduleController::class, 'assignSchedule']);
    Route::match(['get', 'post'], '/orders/status/scheduled-items', [ScheduleController::class, 'scheduledItems']);
    Route::match(['get', 'post'], '/orders/status/scheduled', [ScheduleController::class, 'scheduledItems']);
    Route::match(['get', 'post'], '/orders/status/scheduled-assigned', [ScheduleController::class, 'scheduledItems']);
    Route::match(['get', 'post'], '/orders/scheduled-items', [ScheduleController::class, 'scheduledItems']);
    Route::match(['get', 'post'], '/schedule/items', [ScheduleController::class, 'scheduledItems']);
    Route::match(['get', 'post'], '/schedule/assigned-items', [ScheduleController::class, 'scheduledItems']);

    //Pickers 
    Route::get('/get-pickers-list', [PickerAdminController::class, 'getPickersList']);
    Route::any('/assign-items-by-picker', [PickerAdminController::class, 'assignItemsByPicker']);
    Route::any('orders/unassign-picker-items', [PickerAdminController::class, 'unassignItemsByPicker']);
    Route::post('/orders/order-wise-picker-unassign', [PickerAdminController::class, 'unassignOrderWithItems']);

    //Packers
    Route::get('/get-packers-list', [PackerAdminController::class, 'getPackersList']);
    Route::post('/orders/assign-packer-items', [PackerAdminController::class, 'assignPackerWithItems']);

    // Scheduled and Installation Controller

    Route::match(['get', 'post'], '/scheduled-installation', [ScheduledInstallationController::class, 'store']);
    Route::get('/scheduled-installation/list', [ScheduledInstallationController::class, 'index']);
    Route::match(['get', 'post'], '/technician-scheduled-list', [ScheduleController::class, 'technicianScheduledList']);
    Route::any('/installation-completed', [ScheduleController::class, 'installationCompleted']);
    Route::get('/installation-itmes/main-warehouse-picked', [ScheduledInstallationController::class, 'mainwarehousePicked']);
    Route::match(['get', 'post'], '/orders/scheduled-items', [ScheduleController::class, 'scheduledItems']);

    // Installation Level - Locations & Teams (Technicians)
    Route::get('/installation/locations', [InstallationLevelController::class, 'locations']);
    Route::get('/installation/teams/{LocationId?}', [InstallationLevelController::class, 'team']);
    Route::any('/check-technician-avaliablity', [ScheduleTechnicianController::class, 'checkTechnicianAvaliable']);
    Route::match(['get', 'post'], '/technician-schedule/create', [ScheduleTechnicianController::class, 'createSchedule']);
    Route::match(['get', 'post'], '/technician-schedule/reschedule', [ScheduleTechnicianController::class, 'rescheduleSchedule']);
    Route::get('/technician-schedule/list', [ScheduleTechnicianController::class, 'listSchedules']);
    Route::get('/technician-schedule/history', [ScheduleTechnicianController::class, 'scheduleHistory']);
    Route::any('/technician-schedule/receive', [ScheduleTechnicianController::class, 'receiveSchedule']);
    Route::any('/technician-schedule/start', [ScheduleTechnicianController::class, 'startInstallation']);
    Route::any('/technician-schedule/complete', [ScheduleTechnicianController::class, 'completeInstallation']);
    Route::post('/technician-schedule/mark-pending', [ScheduleTechnicianController::class, 'markPending']);
    Route::post('/technician-schedule/cancel', [ScheduleTechnicianController::class, 'cancelSchedule']);
    Route::get('/installation-pending', [ScheduleTechnicianController::class, 'installationPending']);
    Route::get('/installation-history/{order_item_id}', [ScheduleTechnicianController::class, 'installationHistory']);


    // Flagged Orders Management Endpoints

    Route::get('/orders/flagged', [FlagController::class, 'index']);

    // Create Return / Replacement Endpoint
    Route::post('/orders/return-replacement', [ReturnReplacementController::class, 'createReturnReplacement']);
    Route::get('/orders/get-return-replacements', [ReturnReplacementController::class, 'getReturnReplacements']);
    //Delivery Sla Settings 
    Route::match(['get', 'post'], '/delivery-schedule-settings', [DeliveryScheduleSettingsController::class, 'createDeliveryScheduleSettings']);
    Route::match(['get', 'post'], '/delivery-sla-settings', [DeliverySlaSettingsController::class, 'getDeliverySlaSettings']);
    Route::match(['get', 'post'], '/delivery-benchmark-settings', [DeliveryBenchmarkSettingsController::class, 'getDeliveryBenchmarkSettings']);

});


// Flutter App Order Management API Endpoints (Sync, Item Status update, Picker Assignment, User Logs)
Route::prefix('mobile')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    //Picker apis.
    Route::get('/orders', [PickerManagementController::class, 'index']);
    Route::get('/orders/{id}', [PickerManagementController::class, 'apiOrdersById']);
    Route::get('/orders-complete/{id}', [PickerManagementController::class, 'apiOrdersComplete']);
    Route::post('/orders/assign-me', [PickerManagementController::class, 'assignOrder']);
    Route::post('/orders/unassign', [PickerManagementController::class, 'unassignOrder']);
    Route::post('/orders/unassign-me', [PickerManagementController::class, 'unassignOrder']);
    Route::post('/orders/items/assign-me', [PickerManagementController::class, 'assignItems']);
    Route::post('/orders/items/unassign', [PickerManagementController::class, 'unassignItems']);
    Route::post('/orders/items/unassign-me', [PickerManagementController::class, 'unassignItems']);
    Route::any('/orders/items/update-status', [PickerManagementController::class, 'updateItemStatus']);
    Route::post('/orders/items/picker/update-status', [PickerManagementController::class, 'pickerupdateItemStatus']);
    //MainwareHousePickerManagementController
    Route::any('/installation-orders/picker', [MainwareHousePickerManagementController::class, 'installationOrdersPicker']);
    Route::any('/mainware-house/picker/assign-installation-orders', [MainwareHousePickerManagementController::class, 'assignInstallationOrdersToPicker']);
    Route::any('/mainware-house/picker/update-status', [MainwareHousePickerManagementController::class, 'updateStatus']);
    Route::get('/mainware-house/picker/{id}', [MainwareHousePickerManagementController::class, 'getInstallationOrdersByPickerId']);
    // Assign and Unassign Picker with Order Items Array API Endpoints
    Route::post('/orders/assign-picker-items', [PickerManagementController::class, 'assignOrderWithItems']);
    Route::post('/orders/picker/assign-items', [PickerManagementController::class, 'assignOrderWithItems']);
    Route::post('/orders/assign-with-items', [PickerManagementController::class, 'assignOrderWithItems']);

    Route::post('/orders/unassign-picker-items', [PickerManagementController::class, 'unassignOrderWithItems']);
    Route::post('/orders/picker/unassign-items', [PickerManagementController::class, 'unassignOrderWithItems']);
    Route::post('/orders/unassign-with-items', [PickerManagementController::class, 'unassignOrderWithItems']);

    // Packer Workflow API Endpoints (Assignment, Barcode Verification, Bag Count & Order Lists)
    Route::get('/orders/packer/ready-to-pack', [PackerManagementController::class, 'getPickedOrdersForPacker']);
    Route::get('/orders/packer/picked/{user_id?}', [PackerManagementController::class, 'getPickedOrdersForPacker']);
    Route::get('/orders-picked/{id?}', [PackerManagementController::class, 'getPickedOrdersForPacker']);

    Route::get('/orders/packer/packed/{user_id?}', [PackerManagementController::class, 'getPackedOrders']);
    Route::get('/orders-packed/{id?}', [PackerManagementController::class, 'getPackedOrders']);
    Route::get('/orders/packed-completed/{id?}', [PackerManagementController::class, 'apiPackerOrdersComplete']);
    Route::get('/orders/packer/complete/{id?}', [PackerManagementController::class, 'apiPackerOrdersComplete']);

    Route::get('/orders/packer/{id}', [PackerManagementController::class, 'apiPackerOrdersById']);

    Route::post('/orders/packer/assign-me', [PackerManagementController::class, 'assignPacker']);
    Route::post('/orders/packer/assign', [PackerManagementController::class, 'assignPacker']);
    Route::post('/orders/packer/unassign-me', [PackerManagementController::class, 'unassignPacker']);
    Route::post('/orders/packer/unassign', [PackerManagementController::class, 'unassignPacker']);

    Route::post('/orders/unassign-packer-items', [PackerManagementController::class, 'unassignPackerWithItems']);
    Route::post('/orders/packer/unassign-items', [PackerManagementController::class, 'unassignPackerWithItems']);
    Route::post('/orders/unassign-packer-with-items', [PackerManagementController::class, 'unassignPackerWithItems']);

    Route::post('/orders/packer/verify-item', [PackerManagementController::class, 'verifyItemBarcode']);
    Route::post('/orders/packer/complete-packing', [PackerManagementController::class, 'completePacking']);

    // Verified Bags API
    Route::post('/orders/packer/verify-bags', [DeliveryManagementController::class, 'verifyBags']);
    Route::post('/orders/verify-bags', [DeliveryManagementController::class, 'verifyBags']);
    Route::get('/orders/verified-bags/{order_number?}', [DeliveryManagementController::class, 'verifyBags']);

    //Order Item Driver side

    Route::post('/orders/driver/assigned', [DeliveryManagementController::class, 'assignedDriver']);
    Route::post('/orders/driver/accepted', [DeliveryManagementController::class, 'orderAccepted']);
    Route::post('/orders/driver/unaccepted', [DeliveryManagementController::class, 'orderUnaccepted']);
    Route::post('/orders/driver/start-delivery', [DeliveryManagementController::class, 'startDelivery']);
    Route::get('/orders/driver/started/{driver_user_id?}', [DeliveryManagementController::class, 'getStartedOrders']);
    Route::post('/orders/driver/update-status', [DeliveryManagementController::class, 'updateDriverStatus']);
    Route::post('/orders/driver/delivered', [DeliveryManagementController::class, 'orderDelivered']);
    Route::post('/orders/driver/mark-as-delivered', [DeliveryManagementController::class, 'markAsDelivered']);
    Route::post('/orders/driver/mark-delivered', [DeliveryManagementController::class, 'markAsDelivered']);
    Route::post('/orders/driver/verify-vs-item', [DeliveryManagementController::class, 'verifyVsItem']);
    Route::post('/orders/driver/verify-virtual-stock', [DeliveryManagementController::class, 'verifyVsItem']);
    Route::post('/orders/driver/cancelled', [DeliveryManagementController::class, 'orderCancelled']);
    Route::post('/orders/driver/refund', [DeliveryManagementController::class, 'orderRefund']);
    Route::post('/orders/driver/exchange', [DeliveryManagementController::class, 'orderExchange']);
    Route::post('/orders/driver/flag', [DeliveryManagementController::class, 'flagDelivery']);
    Route::post('/orders/driver/flag-delivery', [DeliveryManagementController::class, 'flagDelivery']);
    Route::get('/orders/driver/flagged/{driver_user_id?}', [DeliveryManagementController::class, 'getFlaggedOrders']);
    Route::get('/orders/driver/flagged-orders/{driver_user_id?}', [DeliveryManagementController::class, 'getFlaggedOrders']);
    Route::get('/orders/driver/discrepancies/{driver_user_id?}', [DeliveryManagementController::class, 'getDeliveryDiscrepancies']);
    Route::match(['get', 'post'], '/orders/delivered', [OrderStatusApiController::class, 'delivered']);

    // Order Item Discrepancy & Flagging Endpoints
    Route::post('/orders/items/flag-discrepancy', [DiscrepancyController::class, 'flagItemDiscrepancy']);
    Route::get('/orders/items/discrepancies', [DiscrepancyController::class, 'getDiscrepancies']);
    Route::post('/orders/items/resolve-discrepancy', [DiscrepancyController::class, 'resolveDiscrepancy']);

    Route::get('/order-management/orders/{id}', [OrderManagementController::class, 'show']);
    Route::post('/orders/{id}/status', [OrderManagementController::class, 'updateOrderStatus']);
    Route::get('/orders/{id}/logs', [OrderManagementController::class, 'getLogs']);

    // Flutter App API to fetch assigned orders for a driver using driver user id
    Route::get('/driver/assigned-orders/{driver_user_id}', [DeliveryManagementController::class, 'getAssignedOrders']);
    Route::get('/driver-orders/{driver_user_id}', [DeliveryManagementController::class, 'getAssignedOrders']);

    // Flutter App API to update driver status (assigned, accepted, started, delivered, cancelled, refund, exchange)
    Route::post('/driver/update-status', [DeliveryManagementController::class, 'updateDriverStatus']);
    Route::post('/driver-orders/update-status', [DeliveryManagementController::class, 'updateDriverStatus']);

    // Scheduled installations
    Route::match(['get', 'post'], 'scheduled/get/{installer_userid?}', [ScheduledInstallationMobileController::class, 'getScheduledInstallationByInstallerUserId']);
    Route::match(['get', 'post'], 'scheduled/in-progress/{installer_userid?}', [ScheduledInstallationMobileController::class, 'getInProgressInstallationsByInstallerUserId']);
    Route::match(['get', 'post'], 'scheduled/inprogress/{installer_userid?}', [ScheduledInstallationMobileController::class, 'getInProgressInstallationsByInstallerUserId']);
    Route::match(['get', 'post'], 'scheduled/completed/{installer_userid?}', [ScheduledInstallationMobileController::class, 'getCompletedInstallationsByInstallerUserId']);
    Route::post('scheduled/assign', [ScheduledInstallationMobileController::class, 'assignInstaller']);
    Route::match(['get', 'post'], 'scheduled/update-status/{id?}', [ScheduledInstallationMobileController::class, 'updateStatus']);
    Route::match(['get', 'post'], 'scheduled/installed-proof-upload', [ScheduledInstallationMobileController::class, 'InstalledProofimageupload']);
    Route::match(['get', 'post'], 'scheduled/start-installation', [ScheduledInstallationMobileController::class, 'startInstallation']);
    Route::match(['get', 'post'], 'scheduled/started/{installer_userid?}', [ScheduledInstallationMobileController::class, 'getStartedInstallationList']);
    Route::match(['get', 'post'], 'scheduled/flag-order', [ScheduledInstallationMobileController::class, 'flagInstallation']);
    Route::match(['get', 'post'], 'scheduled/flagged/{installer_userid?}', [ScheduledInstallationMobileController::class, 'getFlaggedInstallations']);
    Route::match(['get', 'post'], 'scheduled/markas-delivered', [ScheduledInstallationMobileController::class, 'installationMarkasDelivered']);
    //Mobile Dashboard Endpoints
    Route::match(['get', 'post'], '/picker/dashboard/{picker_id?}', [DashboardController::class, 'pickerDashboard']);
    Route::match(['get', 'post'], '/packer/dashboard/{packer_id?}', [DashboardController::class, 'packerDashboard']);
    Route::match(['get', 'post'], '/driver/dashboard/{driver_id?}', [DashboardController::class, 'driverDashboard']);
    Route::match(['get', 'post'], '/installer/dashboard/{installer_id?}', [DashboardController::class, 'installationDashboard']);

    Route::match(['get', 'post'], 'driver/partially-cancelled', [DeliveryManagementController::class, 'PartiallyCancelledOrder']);
    Route::match(['get', 'post'], 'orders/driver/partially-cancelled', [DeliveryManagementController::class, 'PartiallyCancelledOrder']);
    
});


//Mobile App Routes

// Picker & Packer Management List Endpoints
Route::get('/get-pickers-list', [PickerManagementController::class, 'getPickersList']);
Route::get('/get-packers-list', [PackerManagementController::class, 'getPackersList']);

// Flutter App API to fetch assigned orders for a driver using driver user id
Route::get('/driver/assigned-orders/{driver_user_id}', [DeliveryManagementController::class, 'getAssignedOrders']);
Route::get('/driver-orders/{driver_user_id}', [DeliveryManagementController::class, 'getAssignedOrders']);

// Flutter App API to update driver status (assigned, accepted, started, delivered, cancelled, refund, exchange)
Route::post('/driver/update-status', [DeliveryManagementController::class, 'updateDriverStatus']);
Route::post('/driver-orders/update-status', [DeliveryManagementController::class, 'updateDriverStatus']);

// Flutter App Order Management API Endpoints (Sync, Item Status update, Picker Assignment, User Logs)
Route::get('/orders', [PickerManagementController::class, 'index']);
Route::get('/orders/{id}', [PickerManagementController::class, 'apiOrdersById']);
Route::get('/orders-complete/{id}', [PickerManagementController::class, 'apiOrdersComplete']);
Route::post('/orders/assign-me', [PickerManagementController::class, 'assignOrder']);
Route::post('/orders/unassign', [PickerManagementController::class, 'unassignOrder']);
Route::post('/orders/unassign-me', [PickerManagementController::class, 'unassignOrder']);
Route::post('/orders/items/assign-me', [PickerManagementController::class, 'assignItems']);
Route::post('/orders/items/unassign', [PickerManagementController::class, 'unassignItems']);
Route::post('/orders/items/unassign-me', [PickerManagementController::class, 'unassignItems']);
Route::post('/orders/items/update-status', [PickerManagementController::class, 'updateItemStatus']);

// Assign and Unassign Picker with Order Items Array API Endpoints
Route::post('/orders/assign-picker-items', [PickerManagementController::class, 'assignOrderWithItems']);
Route::post('/orders/picker/assign-items', [PickerManagementController::class, 'assignOrderWithItems']);
Route::post('/orders/assign-with-items', [PickerManagementController::class, 'assignOrderWithItems']);

Route::post('/orders/unassign-picker-items', [PickerManagementController::class, 'unassignOrderWithItems']);
Route::post('/orders/picker/unassign-items', [PickerManagementController::class, 'unassignOrderWithItems']);
Route::post('/orders/unassign-with-items', [PickerManagementController::class, 'unassignOrderWithItems']);

// Packer Workflow API Endpoints (Assignment, Barcode Verification, Bag Count & Order Lists)
Route::get('/orders/packer/ready-to-pack', [PackerManagementController::class, 'getPickedOrdersForPacker']);
Route::get('/orders/packer/picked/{user_id?}', [PackerManagementController::class, 'getPickedOrdersForPacker']);
Route::get('/orders-picked/{id?}', [PackerManagementController::class, 'getPickedOrdersForPacker']);

Route::get('/orders/packer/packed/{user_id?}', [PackerManagementController::class, 'getPackedOrders']);
Route::get('/orders-packed/{id?}', [PackerManagementController::class, 'getPackedOrders']);
Route::get('/orders/packed-completed/{id?}', [PackerManagementController::class, 'apiPackerOrdersComplete']);
Route::get('/orders/packer/complete/{id?}', [PackerManagementController::class, 'apiPackerOrdersComplete']);

Route::get('/orders/packer/{id}', [PackerManagementController::class, 'apiPackerOrdersById']);

Route::post('/orders/packer/assign-me', [PackerManagementController::class, 'assignPacker']);
Route::post('/orders/packer/assign', [PackerManagementController::class, 'assignPacker']);
Route::post('/orders/packer/unassign-me', [PackerManagementController::class, 'unassignPacker']);
Route::post('/orders/packer/unassign', [PackerManagementController::class, 'unassignPacker']);

Route::post('/orders/assign-packer-items', [PackerManagementController::class, 'assignPackerWithItems']);
Route::post('/orders/packer/assign-items', [PackerManagementController::class, 'assignPackerWithItems']);
Route::post('/orders/assign-packer-with-items', [PackerManagementController::class, 'assignPackerWithItems']);

Route::post('/orders/unassign-packer-items', [PackerManagementController::class, 'unassignPackerWithItems']);
Route::post('/orders/packer/unassign-items', [PackerManagementController::class, 'unassignPackerWithItems']);
Route::post('/orders/unassign-packer-with-items', [PackerManagementController::class, 'unassignPackerWithItems']);

Route::post('/orders/packer/verify-item', [PackerManagementController::class, 'verifyItemBarcode']);
Route::post('/orders/packer/complete-packing', [PackerManagementController::class, 'completePacking']);

// Verified Bags API
Route::post('/orders/packer/verify-bags', [DeliveryManagementController::class, 'verifyBags']);
Route::post('/orders/verify-bags', [DeliveryManagementController::class, 'verifyBags']);
Route::get('/orders/verified-bags/{order_number?}', [DeliveryManagementController::class, 'verifyBags']);

//Order Item Driver side

Route::post('/orders/driver/assigned', [DeliveryManagementController::class, 'assignedDriver']);
Route::post('/orders/driver/accepted', [DeliveryManagementController::class, 'orderAccepted']);
Route::post('/orders/driver/unaccepted', [DeliveryManagementController::class, 'orderUnaccepted']);
Route::post('/orders/driver/start-delivery', [DeliveryManagementController::class, 'startDelivery']);
Route::get('/orders/driver/started/{driver_user_id?}', [DeliveryManagementController::class, 'getStartedOrders']);
Route::post('/orders/driver/update-status', [DeliveryManagementController::class, 'updateDriverStatus']);
Route::post('/orders/driver/delivered', [DeliveryManagementController::class, 'orderDelivered']);
Route::post('/orders/driver/mark-as-delivered', [DeliveryManagementController::class, 'markAsDelivered']);
Route::post('/orders/driver/mark-delivered', [DeliveryManagementController::class, 'markAsDelivered']);
Route::post('/orders/driver/cancelled', [DeliveryManagementController::class, 'orderCancelled']);
Route::post('/orders/driver/refund', [DeliveryManagementController::class, 'orderRefund']);
Route::post('/orders/driver/exchange', [DeliveryManagementController::class, 'orderExchange']);
Route::post('/orders/driver/flag', [DeliveryManagementController::class, 'flagDelivery']);
Route::post('/orders/driver/flag-delivery', [DeliveryManagementController::class, 'flagDelivery']);
Route::get('/orders/driver/flagged/{driver_user_id?}', [DeliveryManagementController::class, 'getFlaggedOrders']);
Route::get('/orders/driver/flagged-orders/{driver_user_id?}', [DeliveryManagementController::class, 'getFlaggedOrders']);
Route::get('/orders/driver/discrepancies/{driver_user_id?}', [DeliveryManagementController::class, 'getDeliveryDiscrepancies']);

// Order Item Discrepancy & Flagging Endpoints
Route::post('/orders/items/flag-discrepancy', [DiscrepancyController::class, 'flagItemDiscrepancy']);
Route::get('/orders/items/discrepancies', [DiscrepancyController::class, 'getDiscrepancies']);
Route::post('/orders/items/resolve-discrepancy', [DiscrepancyController::class, 'resolveDiscrepancy']);
Route::get('/order-management/orders/{id}', [OrderManagementController::class, 'show']);
Route::post('/orders/{id}/status', [OrderManagementController::class, 'updateOrderStatus']);
Route::get('/orders/{id}/logs', [OrderManagementController::class, 'getLogs']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);

    // User status list routes
    Route::get('/users/active', [UserController::class, 'activeUsers']);
    Route::get('/users/inactive', [UserController::class, 'inactiveUsers']);

    // User CRUD routes (excluding store since it is public registration)
    Route::apiResource('users', UserController::class)->except(['store']);
    Route::post('/users/{id}/roles', [UserController::class, 'assignRoles']);

    // Role CRUD & Assignment routes
    Route::apiResource('roles', RoleController::class);
    Route::post('/roles/{id}/permissions', [RoleController::class, 'assignPermissions']);

    // Permission CRUD routes
    Route::apiResource('permissions', PermissionController::class);

    // Profile route
    Route::get('/profile', [AuthController::class, 'profile']);

    // Test routes for role & permission authorization middleware
    Route::get('/test-role', function () {
        return response()->json(['message' => 'Access granted. You have the admin role!']);
    })->middleware('role:admin');

    Route::get('/test-permission', function () {
        return response()->json(['message' => 'Access granted. You have the edit-users permission!']);
    })->middleware('permission:edit-users');



    // Admin Routes
    Route::get('/resource/Sales Order', [\App\Http\Controllers\Api\ResourceController::class, 'salesOrder']);
    Route::get('/resource/sales-order', [\App\Http\Controllers\Api\ResourceController::class, 'salesOrder']);
    Route::any('/resource/Sales Order/{orderId}', [\App\Http\Controllers\Api\ResourceController::class, 'salesOrderDetail'])
        ->where('orderId', '.*');
    Route::any('/resource/sales-order/{orderId}', [\App\Http\Controllers\Api\ResourceController::class, 'salesOrderDetail'])
        ->where('orderId', '.*');

});

//Backend Processing apis to sync shopify.
// Shopify Sync & Order Management endpoints
Route::post('/shopify/sync-orders', [OrderManagementController::class, 'syncShopify']);
Route::get('/shopify/status', [ShopifyController::class, 'apiStatus']);
Route::get('/shopify/products', [ShopifyController::class, 'apiProducts']);
Route::get('/shopify/orders', [ShopifyController::class, 'apiOrders']);
Route::get('/shopify/orders/{id}', [ShopifyController::class, 'apiOrder']);
Route::post('/shopify/orders/{id}/sync-fulfillment', [ShopifyController::class, 'apiSyncFulfillment']);
Route::post('/shopify/webhooks/orders-create', [ShopifyController::class, 'handleOrderWebhook']);
Route::post('/shopify/webhooks/orders-update', [ShopifyController::class, 'handleOrderWebhook']);
Route::post('/shopify/webhooks/orders-paid', [ShopifyController::class, 'handleOrderWebhook']);
Route::post('/shopify/webhooks/orders-fulfilled', [ShopifyController::class, 'handleOrderWebhook']);
Route::post('/shopify/webhooks', [ShopifyController::class, 'handleOrderWebhook']);
Route::post('/webhooks/shopify/orders', [ShopifyController::class, 'handleOrderWebhook']);
Route::post('/webhooks/shopify/orders-create', [ShopifyController::class, 'handleOrderWebhook']);
Route::post('/webhooks/shopify', [ShopifyController::class, 'handleOrderWebhook']);
// Shopify Sync Logs & Error Tracking endpoints
Route::get('/shopify/sync-logs', [ShopifyController::class, 'apiSyncLogs']);
Route::get('/shopify/sync-logs/{id}', [ShopifyController::class, 'apiSyncLogDetail']);
Route::post('/shopify/sync-logs/{id}/retry', [ShopifyController::class, 'retrySyncLog']);
Route::delete('/shopify/sync-logs', [ShopifyController::class, 'clearSyncLogs']);

// ERPNext Order Sync & Failover Switch (controlled by ORDER_SYNC_MODE=erp|shopify)
Route::prefix('erp')->group(function () {
    Route::get('/sync-mode', [\App\Http\Controllers\Api\ErpOrderController::class, 'syncMode']);
    Route::post('/orders/sync', [\App\Http\Controllers\Api\ErpOrderController::class, 'syncOrder']);
    Route::post('/orders/cancel', [\App\Http\Controllers\Api\ErpOrderController::class, 'cancelOrder']);
    Route::post('/orders/pull', [\App\Http\Controllers\Api\ErpOrderController::class, 'pullOrders']);
});

Route::get('/demo/order-management/orders/{order}', [\App\Http\Controllers\Api\ResourceController::class, 'salesOrderDetail'])
    ->where('order', '.*');
Route::get('/admin/order/{order}', [\App\Http\Controllers\Api\ResourceController::class, 'salesOrderDetail'])
    ->where('order', '.*');
Route::get('/order-details/{order}', [\App\Http\Controllers\Api\ResourceController::class, 'salesOrderDetail'])
    ->where('order', '.*');

/*
|--------------------------------------------------------------------------
| Customer Care Module Routes
|--------------------------------------------------------------------------
*/

Route::prefix('customer-care')->group(function () {

    Route::get('/health', [HealthController::class, 'index']);
    Route::prefix('whatsapp')->group(function () {
        Route::get('/webhook', [WhatsAppWebhookController::class, 'verify']);
        Route::post('/webhook', [WhatsAppWebhookController::class, 'receive']);
        Route::get('/webhook/logs', [WhatsAppWebhookController::class, 'logs']);
        Route::post('/test-send', [WhatsAppTestController::class, 'send']);
    });
    Route::prefix('messenger')->group(function () {
        Route::get('/webhook', [MessengerWebhookController::class, 'verify']);
        Route::get('/webhook/logs', [MessengerWebhookController::class, 'logs']);
        Route::post('/webhook', [MessengerWebhookController::class, 'receive']);
        Route::get('/conversations', [ConversationController::class, 'messengerIndex']);
        Route::get('/subscribe', [MessengerWebhookController::class, 'subscribe']);
        Route::get('/debug', [MessengerWebhookController::class, 'debug']);
        Route::match(['get', 'post'], '/sync', [MessengerWebhookController::class, 'sync']);
    });

    Route::prefix('instagram')->group(function () {
        Route::get('/webhook', [InstagramWebhookController::class, 'verify']);
        Route::get('/webhook/logs', [InstagramWebhookController::class, 'logs']);
        Route::post('/webhook', [InstagramWebhookController::class, 'receive']);
        Route::get('/conversations', [ConversationController::class, 'instagramIndex']);
    });

    // Conversations & Messages (for React.js Customer Care Dashboard)
    Route::prefix('conversations')->group(function () {
        Route::get('/', [ConversationController::class, 'index']);
        Route::post('/start', [ConversationController::class, 'startNew']);
        Route::get('/{id}', [ConversationController::class, 'show']);
        Route::get('/{id}/messages', [ConversationController::class, 'messages']);
        Route::post('/{id}/reply', [ConversationController::class, 'reply']);
        Route::post('/{id}/read', [ConversationController::class, 'markAsRead']);
    });
});

// Customer Care Order History Route
Route::prefix('customer-care')->group(function () {
    Route::get('/customers/{phone}/orders', [CustomerOrderHistoryController::class, 'index']);
});
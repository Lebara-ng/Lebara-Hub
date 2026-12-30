<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BootstrapController;
use App\Http\Controllers\Api\ContentController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\ItController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\LinkController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\TrackerController;
use Illuminate\Support\Facades\Route;

// ---------- signed out ----------
Route::middleware('throttle:30,1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login']);
    Route::get('auth/setup', [AuthController::class, 'checkSetup']);
    Route::post('auth/setup', [AuthController::class, 'completeSetup']);
    Route::post('auth/reset-request', [AuthController::class, 'requestReset']);
});

// ---------- signed in ----------
Route::middleware(['auth:sanctum', 'active', 'throttle:240,1'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('me/password', [AuthController::class, 'changePassword']);
    Route::patch('me', [ProfileController::class, 'update']);
    Route::patch('me/prefs', [ProfileController::class, 'prefs']);

    Route::get('bootstrap', [BootstrapController::class, 'show']);

    // Users & access (Admin, CEO, COO, CSO)
    Route::post('admin/users', [AdminController::class, 'storeUser']);
    Route::put('admin/users/{user}', [AdminController::class, 'updateUser']);
    Route::post('admin/users/{user}/setup-link', [AdminController::class, 'setupLink']);
    Route::post('admin/users/{user}/reset-password', [AdminController::class, 'resetPassword']);
    Route::put('admin/partners/{user}/access', [AdminController::class, 'partnerAccess']);
    Route::put('admin/teams', [AdminController::class, 'teams']);
    Route::put('admin/month-tags', [AdminController::class, 'saveMonthTag']);
    Route::delete('admin/month-tags/{year}/{month}', [AdminController::class, 'clearMonthTag'])->whereNumber(['year', 'month']);

    // Department document links
    Route::post('departments/{dept}/links', [LinkController::class, 'store']);
    Route::put('links/{link}', [LinkController::class, 'update']);
    Route::delete('links/{link}', [LinkController::class, 'destroy']);

    // Content: news, events, guides, products
    Route::post('content/{type}', [ContentController::class, 'store'])->whereIn('type', ['news', 'events', 'guides', 'products']);
    Route::put('content/{type}/{id}', [ContentController::class, 'update'])->whereIn('type', ['news', 'events', 'guides', 'products'])->whereNumber('id');
    Route::delete('content/{type}/{id}', [ContentController::class, 'destroy'])->whereIn('type', ['news', 'events', 'guides', 'products'])->whereNumber('id');
    Route::post('events/{event}/rsvp', [ContentController::class, 'rsvp']);
    Route::post('notifications/read-all', [ContentController::class, 'readAll']);
    Route::post('notifications/{notification}/read', [ContentController::class, 'readNotification']);

    // Leave
    Route::post('leave', [LeaveController::class, 'store']);
    Route::post('leave/{leave}/decide', [LeaveController::class, 'decide']);

    // Expense claims and payment requests (files are served from routes/web.php)
    Route::post('expenses', [ExpenseController::class, 'store']);
    Route::post('payments', [ExpenseController::class, 'storePayment']);
    Route::post('claims/{ref}/decide', [ExpenseController::class, 'decide']);

    // IT Helpdesk + equipment (HR)
    Route::post('tickets', [ItController::class, 'store']);
    Route::patch('tickets/{ref}', [ItController::class, 'update']);
    Route::post('tickets/{ref}/escalate', [ItController::class, 'escalate']);
    Route::post('equipment-requests', [ItController::class, 'storeEquipment']);
    Route::post('equipment-requests/{ref}/decide', [ItController::class, 'decideEquipment']);

    // Finance
    Route::post('finance-enquiries', [FinanceController::class, 'store']);
    Route::post('finance-enquiries/{ref}/reply', [FinanceController::class, 'reply']);

    // Attendance + HR planner
    Route::get('attendance/network', [AttendanceController::class, 'network']);
    Route::post('attendance/clock-in', [AttendanceController::class, 'clockIn']);
    Route::post('attendance/clock-out', [AttendanceController::class, 'clockOut']);
    Route::put('hr/wfh', [AttendanceController::class, 'setWfh']);
    Route::delete('hr/wfh/{user}', [AttendanceController::class, 'clearWfh']);
    Route::post('hr/trips', [AttendanceController::class, 'addTrip']);
    Route::delete('hr/trips/{trip}', [AttendanceController::class, 'removeTrip']);
    Route::put('hr/office-network', [AttendanceController::class, 'officeNetwork']);
    Route::put('hr/work-start', [AttendanceController::class, 'workStart']);

    // Daily tracker
    Route::post('tracker', [TrackerController::class, 'store']);
    Route::delete('tracker/{submission}', [TrackerController::class, 'withdraw']);
    Route::post('tracker/{submission}/decide', [TrackerController::class, 'decide']);
    Route::post('tracker/{submission}/comments', [TrackerController::class, 'comment']);
    Route::post('tracker/remind', [TrackerController::class, 'remind']);

    // Inventory
    Route::post('inventory', [InventoryController::class, 'store']);
    Route::post('inventory/{code}/move', [InventoryController::class, 'move']);
    Route::post('inventory-requests', [InventoryController::class, 'request']);
    Route::post('inventory-requests/{ref}/decide', [InventoryController::class, 'decideRequest']);
    Route::post('inventory-requests/{ref}/issue', [InventoryController::class, 'issueRequest']);
});

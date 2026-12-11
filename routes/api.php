<?php

use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FaceImageController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\TaskController;
use App\Models\Company;
use App\Models\Department;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

Route::post('/login', [AuthController::class, 'login']);

// Self Password Reset
Route::post('/reset-password', function (Request $request) {
    $data = $request->validate([
        'login' => 'required|string',
        'password' => 'required|string|min:6',
    ]);
    $field = filter_var($data['login'], FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
    $user = \App\Models\User::where($field, $data['login'])->first();
    if (!$user) {
        return response()->json(['message' => 'User not found'], 404);
    }
    $user->update(['password' => Hash::make($data['password'])]);
    return response()->json(['ok' => true, 'message' => 'Password reset successfully!']);
});

Route::middleware('api.token')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/profile/update', [AuthController::class, 'updateProfile']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/team', [AuthController::class, 'team']);

    Route::middleware('throttle:face-punch')->group(function () {
        Route::post('/attendance/punch', [AttendanceController::class, 'punch']);
        Route::post('/attendance/recognize-and-punch', [AttendanceController::class, 'recognizeAndPunch']);
        Route::post('/attendance/recognize', [AttendanceController::class, 'recognizeAndPunch']);
    });
    Route::get('/attendance/today', [AttendanceController::class, 'today']);
    Route::get('/attendance/geofence-status', [AttendanceController::class, 'geofenceStatus']);
    Route::get('/attendance/history', [AttendanceController::class, 'history']);
    Route::get('/attendance/statistics', [AttendanceController::class, 'statistics']);
    Route::get('/attendance/monthly-report', [AttendanceController::class, 'monthlyReport']);
    Route::post('/attendance/manual-store', [AttendanceController::class, 'manualStore']);
    Route::post('/attendance/{punch}/update', [AttendanceController::class, 'updatePunch']);
    Route::delete('/attendance/{punch}', [AttendanceController::class, 'destroyPunch']);
    Route::match(['get', 'post'], '/attendance/check-forgot-punchout', [AttendanceController::class, 'checkForgotPunchout']);
    Route::post('/register-fcm-token', [AttendanceController::class, 'registerFcmToken']);
    Route::post('/fcm-token', [AttendanceController::class, 'registerFcmToken']);
    Route::post('/user/fcm-token', [AttendanceController::class, 'registerFcmToken']);

    Route::get('/leaves', [LeaveController::class, 'index']);
    Route::post('/leaves', [LeaveController::class, 'store']);
    Route::post('/leaves/{leaveRequest}/status', [LeaveController::class, 'updateStatus']);

    // Requests Module Routes
    Route::get('/requests/dashboard', [\App\Http\Controllers\Api\RequestController::class, 'dashboard']);
    Route::get('/requests', [\App\Http\Controllers\Api\RequestController::class, 'index']);
    Route::post('/requests/leave', [\App\Http\Controllers\Api\RequestController::class, 'storeLeave']);
    Route::post('/requests/loan', [\App\Http\Controllers\Api\RequestController::class, 'storeLoan']);
    Route::post('/requests/{id}/status', [\App\Http\Controllers\Api\RequestController::class, 'updateStatus']);

    Route::get('/tasks', [TaskController::class, 'index']);
    Route::post('/tasks', [TaskController::class, 'store']);
    Route::get('/tasks/{task}', [TaskController::class, 'show'])->whereNumber('task');
    Route::put('/tasks/{task}', [TaskController::class, 'updateDescription'])->whereNumber('task');
    Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->whereNumber('task');
    Route::post('/tasks/{task}/delete', [TaskController::class, 'destroy'])->whereNumber('task');
    Route::post('/tasks/{task}/status', [TaskController::class, 'updateStatus'])->whereNumber('task');
    Route::post('/tasks/{task}/reply', [TaskController::class, 'reply'])->whereNumber('task');
    Route::post('/tasks/{task}/reassign', [TaskController::class, 'reassign'])->whereNumber('task');
    Route::post('/tasks/{task}/remind', [TaskController::class, 'remind'])->whereNumber('task');
    Route::post('/tasks/{task}/pin', [TaskController::class, 'togglePin'])->whereNumber('task');
    Route::get('/tasks/{task}/pin', [TaskController::class, 'togglePin'])->whereNumber('task');
    Route::post('/tasks/{task}/toggle-pin', [TaskController::class, 'togglePin'])->whereNumber('task');
    Route::post('/tasks/{task}/reopen', [TaskController::class, 'reopen'])->whereNumber('task');
    Route::post('/tasks/{task}/update-deadline', [TaskController::class, 'updateDeadline'])->whereNumber('task');
    Route::post('/tasks/{task}/deadline', [TaskController::class, 'updateDeadline'])->whereNumber('task');
    Route::post('/tasks/{task}/update-description', [TaskController::class, 'updateDescription'])->whereNumber('task');
    Route::post('/tasks/{task}/update', [TaskController::class, 'updateDescription'])->whereNumber('task');
    Route::post('/tasks/{task}/update-category', [TaskController::class, 'updateCategory'])->whereNumber('task');
    Route::post('/tasks/{task}/attachment', [TaskController::class, 'uploadAttachment'])->whereNumber('task');
    Route::post('/tasks/{task}/attachments', [TaskController::class, 'uploadAttachment'])->whereNumber('task');
    Route::delete('/tasks/attachments/{attachment}', [TaskController::class, 'deleteAttachment'])->whereNumber('attachment');
    Route::post('/tasks/attachments/{attachment}/delete', [TaskController::class, 'deleteAttachment'])->whereNumber('attachment');
    Route::delete('/tasks/replies/{reply}/attachment', [TaskController::class, 'deleteReplyAttachment'])->whereNumber('reply');
    Route::post('/tasks/replies/{reply}/attachment/delete', [TaskController::class, 'deleteReplyAttachment'])->whereNumber('reply');
    Route::get('/tasks/{task}/replies-pdf', [\App\Http\Controllers\TaskController::class, 'exportRepliesPdf'])->whereNumber('task');
    Route::get('/department-employees', [TaskController::class, 'departmentEmployees']);
    Route::get('/task-categories', [TaskController::class, 'categories']);
    Route::post('/task-categories', [TaskController::class, 'storeCategory']);

    Route::get('/payroll', [PayrollController::class, 'me']);
    Route::post('/location/ping', [LocationController::class, 'ping']);

    // Live Tracking Timeline API routes (with Bearer token)
    Route::post('/tracking/store', [LocationController::class, 'storeTimeline']);
    Route::post('/tracking/timeline', [LocationController::class, 'storeTimeline']);
    Route::get('/tracking/timeline', [LocationController::class, 'getTimeline']);

    // Face Images & On-Device Neural Embeddings API routes
    Route::get('/face-images', [FaceImageController::class, 'index']);
    Route::post('/face-images/upload', [FaceImageController::class, 'upload']);
    Route::post('/face-images', [FaceImageController::class, 'upload']);
    Route::delete('/face-images/{id}', [FaceImageController::class, 'destroy']);
    Route::post('/face-images/delete', [FaceImageController::class, 'deleteMultiple']);
    Route::get('/face-images/registered-staff', [FaceImageController::class, 'registeredStaff']);
    Route::get('/face-embeddings/pending', [FaceImageController::class, 'pendingEmbeddings']);
    Route::post('/face-embeddings/store', [FaceImageController::class, 'storeEmbeddings']);

    Route::get('/masters', function () {
        return response()->json([
            'companies' => Company::orderBy('name')->get(['id', 'name']),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
        ]);
    });
});

// Live Tracking Timeline API routes (Accessible directly with user_id / employee_code or Bearer token)
Route::post('/tracking/store', [LocationController::class, 'storeTimeline']);
Route::post('/tracking/timeline', [LocationController::class, 'storeTimeline']);
Route::get('/tracking/timeline', [LocationController::class, 'getTimeline']);

// Face Images & Recognition API routes (Accessible directly with user_id / employee_code or Bearer token)
Route::post('/face-images/upload', [FaceImageController::class, 'upload']);
Route::post('/face-images', [FaceImageController::class, 'upload']);
Route::get('/face-images', [FaceImageController::class, 'index']);
Route::delete('/face-images/{id}', [FaceImageController::class, 'destroy']);
Route::post('/face-images/delete', [FaceImageController::class, 'deleteMultiple']);
Route::get('/face-images/registered-staff', [FaceImageController::class, 'registeredStaff']);

// Export Replies PDF (accessible via browser with query token)
Route::get('/tasks/{task}/replies-pdf', [\App\Http\Controllers\TaskController::class, 'exportRepliesPdf'])->whereNumber('task');

// FCM Token registration fallback routes
Route::post('/register-fcm-token', [AttendanceController::class, 'registerFcmToken']);
Route::post('/fcm-token', [AttendanceController::class, 'registerFcmToken']);

// Forgot punchout webhook for external / server cron
Route::get('/attendance/cron/check-forgot-punchout', [AttendanceController::class, 'checkForgotPunchout']);




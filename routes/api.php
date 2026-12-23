<?php

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\OfficeConfigController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\UploadController;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Support\Facades\Route;

// Public Authentication Routes (dilengkapi rate-limiting anti brute-force)
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:30,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:60,1');
Route::get('/login', function () {
    return response()->json(['message' => 'Unauthenticated.'], 401);
})->name('login');

// Konfigurasi Kantor & Geofence Publik (dapat dibaca klien sebelum & sesudah login untuk radar presensi & profil kantor)
Route::get('/office-config', [OfficeConfigController::class, 'show'])->middleware('throttle:60,1');

// Reset Password Mandiri Publik (kode verifikasi 6 digit dikirim ke email terdaftar)
Route::post('/forgot-password/request-code', [AuthController::class, 'requestPasswordResetCode'])->middleware('throttle:5,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:10,1');

// Rute fallback akses lampiran publik melalui prefix /api
Route::get('/storage/uploads/{filename}', function ($filename) {
    $cleanFilename = basename($filename);
    $path = storage_path('app/public/uploads/'.$cleanFilename);
    if (! file_exists($path) || ! is_file($path)) {
        abort(404, 'Berkas lampiran tidak ditemukan.');
    }

    return response()->file($path);
})->where('filename', '[a-zA-Z0-9_\.-]+');

// Authenticated Routes (diizinkan juga untuk akun PENDING_APPROVAL saat onboarding & cek status)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/user-status', [AuthController::class, 'checkUserStatus']);
    Route::match(['put', 'post'], '/profile', [AuthController::class, 'updateProfile']);
    Route::post('/logout', [AuthController::class, 'logout']);
});

// Authenticated + Active Account Routes (hanya untuk pengguna dengan status ACTIVE & full token)
Route::middleware(['auth:sanctum', EnsureUserIsActive::class])->group(function () {
    // Upload Berkas (terautentikasi & tervalidasi MIME/ekstensi/ukuran)
    Route::post('/upload', [UploadController::class, 'upload'])->middleware('throttle:30,1');
    Route::post('/upload/document', [UploadController::class, 'upload'])->middleware('throttle:30,1');

    // Pengiriman Email Notifikasi (terautentikasi, rate-limited, & anti open-relay)
    Route::post('/send-email', [EmailController::class, 'sendEmail'])->middleware('throttle:20,1');

    // Konfigurasi Kantor & Geofence (write khusus SUPER_ADMIN)
    Route::match(['put', 'post'], '/office-config', [OfficeConfigController::class, 'update'])->middleware('role:SUPER_ADMIN');

    // Data Pengguna (field sensitif & pending accounts disaring untuk non-admin di controller)
    Route::get('/users', [AuthController::class, 'getUsers']);

    // Rute Khusus Admin & Super Admin (ditegakkan di middleware route + controller)
    Route::middleware('role:SUPER_ADMIN,ADMIN')->group(function () {
        Route::match(['put', 'post'], '/users/{id}/approve', [AuthController::class, 'approveUser']);
        Route::match(['put', 'post'], '/users/{id}/role', [AuthController::class, 'updateUserRole']);
        Route::match(['put', 'post'], '/users/{id}/employment-type', [AuthController::class, 'updateEmploymentType']);
        Route::match(['put', 'post'], '/users/{id}/reset-password', [AuthController::class, 'resetUserPassword'])->where('id', '.*');
        Route::match(['put', 'post'], '/users/reset-password', [AuthController::class, 'resetUserPassword']);
        Route::post('/users/{id}/reject', [AuthController::class, 'rejectUser']);
        Route::delete('/users/{id}', [AuthController::class, 'deleteUser']);

        Route::delete('/attendance', [AttendanceController::class, 'destroy']);
        Route::delete('/attendance/today', [AttendanceController::class, 'destroy']);

        Route::post('/leaves/{id}/approve', [LeaveController::class, 'approve']);
        Route::post('/leaves/{id}/reject', [LeaveController::class, 'reject']);

        Route::post('/kanban-tasks', [TaskController::class, 'storeKanbanTask']);

        Route::post('/leaderboard/adjustments', [LeaderboardController::class, 'storeAdjustment']);
    });

    // Leaderboard poin karyawan bulanan
    Route::get('/leaderboard', [LeaderboardController::class, 'index']);
    Route::get('/leaderboard/winners', [LeaderboardController::class, 'winners']);
    Route::get('/leaderboard/points', [LeaderboardController::class, 'points']);
    Route::get('/leaderboard/notifications', [LeaderboardController::class, 'notifications']);

    // Presensi (perhitungan Haversine, jam masuk WIB & keterlambatan otoritatif di server)
    Route::get('/attendance', [AttendanceController::class, 'index']);
    Route::get('/attendance/today', [AttendanceController::class, 'today']);
    Route::post('/attendance', [AttendanceController::class, 'store']);

    // Pengajuan Cuti / Izin / WFH / Dinas Luar
    Route::get('/leaves', [LeaveController::class, 'index']);
    Route::post('/leaves', [LeaveController::class, 'store']);
    Route::delete('/leaves/{id}', [LeaveController::class, 'destroy']);

    // Logbook Harian & Tugas Proyek (Kanban)
    Route::get('/daily-logs', [TaskController::class, 'getDailyLogs']);
    Route::post('/daily-logs', [TaskController::class, 'saveDailyLog']);
    Route::delete('/daily-logs', [TaskController::class, 'deleteDailyLog']);
    Route::get('/kanban-tasks', [TaskController::class, 'getKanbanTasks']);
    Route::match(['put', 'post'], '/kanban-tasks/{id}', [TaskController::class, 'updateKanbanTask']);
    Route::delete('/kanban-tasks/{id}', [TaskController::class, 'deleteKanbanTask']);

    // Ruang Diskusi & Obrolan Tim
    Route::get('/chat/topics', [ChatController::class, 'getTopics']);
    Route::post('/chat/topics', [ChatController::class, 'storeTopic']);
    Route::match(['put', 'post'], '/chat/topics/{id}', [ChatController::class, 'updateTopic']);
    Route::delete('/chat/topics/{id}', [ChatController::class, 'deleteTopic']);
    Route::get('/chat/messages', [ChatController::class, 'getMessages']);
    Route::post('/chat/messages', [ChatController::class, 'sendMessage']);
    Route::delete('/chat/messages/{id}', [ChatController::class, 'deleteMessage']);
});

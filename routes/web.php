<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Fallback rute forgot-password jika reverse-proxy Nginx memotong prefix /api
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:10,1');
Route::post('/api/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:10,1');

// Rute streaming berkas lampiran dari disk publik (PDF, gambar, dokumen)
Route::get('/storage/uploads/{filename}', function ($filename) {
    $cleanFilename = basename($filename);
    $path = storage_path('app/public/uploads/'.$cleanFilename);
    if (! file_exists($path) || ! is_file($path)) {
        abort(404, 'Berkas lampiran tidak ditemukan.');
    }

    return response()->file($path);
})->where('filename', '[a-zA-Z0-9_\.-]+');

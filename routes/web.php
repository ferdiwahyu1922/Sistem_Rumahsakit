<?php

use App\Http\Controllers\NativeController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$nativeRoutes = [
    '/' => 'index.php',
    '/index.php' => 'index.php',
    '/admin.php' => 'admin.php',
    '/admin_berkas.php' => 'admin_berkas.php',
    '/admin_notify.php' => 'admin_notify.php',
    '/admin_patients.php' => 'admin_patients.php',
    '/admin_staff.php' => 'admin_staff.php',
    '/api.php' => 'api.php',
    '/api_mobile.php' => 'api_mobile.php',
    '/berkas_file.php' => 'berkas_file.php',
    '/cetak.php' => 'cetak.php',
    '/lupa_sandi.php' => 'lupa_sandi.php',
    '/pernyataan.php' => 'pernyataan.php',
    '/surat.php' => 'surat.php',
    '/surat_edit.php' => 'surat_edit.php',
];

Route::withoutMiddleware([
    StartSession::class,
    ShareErrorsFromSession::class,
    VerifyCsrfToken::class,
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
])->group(function () use ($nativeRoutes) {
    foreach ($nativeRoutes as $uri => $script) {
        Route::any($uri, [NativeController::class, 'handle'])->defaults('script', $script);
    }
});

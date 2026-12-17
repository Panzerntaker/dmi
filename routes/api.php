<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\InquiryController;
use App\Http\Controllers\Api\PartnerController;
use App\Http\Controllers\Api\ProgramController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Middleware\EnsureAdmin;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API publik + peserta (prefix /api, lihat bootstrap/app.php)
|--------------------------------------------------------------------------
*/

Route::prefix('auth')->group(function (): void {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:auth');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth');

    Route::middleware(['auth:sanctum', 'not.disabled'])->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout'])->middleware('throttle:auth');
        Route::post('resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:auth');
        Route::delete('account', [AuthController::class, 'destroyAccount'])->middleware('throttle:10,1');
    });
});

// Program & mitra institusi: baca publik, tulis khusus admin.
Route::get('programs', [ProgramController::class, 'index']);
Route::get('partners', [PartnerController::class, 'index']);
Route::middleware(['auth:sanctum', 'not.disabled', EnsureAdmin::class, 'token.ability:admin', 'audit.admin'])->group(function (): void {
    Route::post('programs', [ProgramController::class, 'store'])->middleware('throttle:api');
    Route::put('programs/{id}', [ProgramController::class, 'update'])->where('id', '[a-z0-9\-]+')->middleware('throttle:api');
    Route::delete('programs/{id}', [ProgramController::class, 'destroy'])->where('id', '[a-z0-9\-]+')->middleware('throttle:api');

    Route::post('partners', [PartnerController::class, 'store'])->middleware('throttle:api');
    Route::delete('partners/{id}', [PartnerController::class, 'destroy'])
        ->where('id', '[a-z0-9\-]+')
        ->middleware('throttle:api');
});

// Pendaftaran — Wave-26 keputusan owner: WAJIB akun (auth:sanctum +
// verified.if_enforced). Tamu mendapat 401. IntakeService menolak $user null
// sebagai defense-in-depth.
Route::post('registrations', [RegistrationController::class, 'store'])
    ->middleware(['auth:sanctum', 'not.disabled', 'verified.if_enforced', 'throttle:registrations']);
Route::middleware(['auth:sanctum', 'not.disabled'])->group(function (): void {
    // Wave-27: captcha pendaftaran wajib — klien meminta tantangan terikat
    // user_uid-nya lalu mengirim _challenge_token/_challenge_answer (atau
    // cf-turnstile-response bila Turnstile dikonfigurasi) bersama POST.
    Route::get('registrations/challenge', [RegistrationController::class, 'challenge'])
        ->middleware(['verified.if_enforced', 'throttle:registration-challenge']);
    // Saat verifikasi email diaktifkan, riwayat pendaftaran hanya untuk
    // akun yang emailnya terbukti (middleware ini no-op selama MAIL_MAILER=log).
    Route::get('registrations/me', [RegistrationController::class, 'mine'])
        ->middleware('verified.if_enforced');
    // Membatalkan pendaftaran = melepas kursi. Endpoint ini hanya untuk akun
    // yang emailnya terverifikasi saat pengiriman email aktif.
    Route::patch('registrations/{regCode}/cancel', [RegistrationController::class, 'cancel'])
        ->where('regCode', '[A-Z0-9\-]+')
        ->middleware(['throttle:api', 'verified.if_enforced']);
});

// Sertifikat: verifikasi publik + manajemen admin.
Route::get('certificates/{certId}', [CertificateController::class, 'show'])
    ->where('certId', '[A-Za-z0-9\-]+')
    ->middleware('throttle:cert-lookup');

// Pesan kontak admisi
Route::post('inquiries', [InquiryController::class, 'store'])->middleware('throttle:public-forms');

/*
|--------------------------------------------------------------------------
| API admin (auth:sanctum + allowlist admins)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'not.disabled', EnsureAdmin::class, 'token.ability:admin', 'audit.admin'])->group(function (): void {
    Route::get('registrations', [RegistrationController::class, 'index'])->middleware('throttle:api');
    Route::patch('registrations/{regCode}', [RegistrationController::class, 'updateByAdmin'])->where('regCode', '[A-Z0-9\-]+')->middleware('throttle:api');

    Route::get('certificates', [CertificateController::class, 'index'])->middleware('throttle:api');
    Route::post('certificates', [CertificateController::class, 'store'])->middleware('throttle:api');
    Route::patch('certificates/{certId}', [CertificateController::class, 'update'])
        ->where('certId', '[A-Za-z0-9\-]+')
        ->middleware('throttle:api');

    Route::get('inquiries', [InquiryController::class, 'index'])->middleware('throttle:api');
    Route::patch('inquiries/{id}', [InquiryController::class, 'update'])->where('id', '[A-Za-z0-9_\-]+')->middleware('throttle:api');

    Route::get('admins', [AdminController::class, 'index'])->middleware('throttle:api');
    Route::post('admins', [AdminController::class, 'store'])->middleware('throttle:api');
    Route::delete('admins/{uid}', [AdminController::class, 'destroy'])->where('uid', '[A-Za-z0-9_\-]+')->middleware('throttle:api');

    Route::get('users', [AdminUserController::class, 'index'])->middleware('throttle:api');
    Route::patch('users/{uid}/disable', [AdminUserController::class, 'disable'])->where('uid', '[A-Za-z0-9_\-]+')->middleware('throttle:api');
    Route::patch('users/{uid}/enable', [AdminUserController::class, 'enable'])->where('uid', '[A-Za-z0-9_\-]+')->middleware('throttle:api');
    Route::delete('users/{uid}', [AdminUserController::class, 'destroy'])->where('uid', '[A-Za-z0-9_\-]+')->middleware('throttle:api');
});

/*
|--------------------------------------------------------------------------
| PoC better-auth (additive — auth lama tetap Sanctum)
|--------------------------------------------------------------------------
| Prefix /api/better-auth/* terisolasi dari /api/auth/* DMI.
| I-01: seluruh grup digated flag config better_auth.routes_enabled (default
| false); saat nonaktif ketiga rute membalas 404 seragam tanpa menyentuh
| service better-auth.
*/
Route::prefix('better-auth')->middleware('better.auth.enabled')->group(function (): void {
    Route::get('ping', function () {
        return response()->json([
            'ok' => true,
            'service' => 'better-auth-poc',
        ]);
    })->middleware('throttle:better-auth-ping')->name('api.better-auth.ping');

    Route::middleware(['throttle:better-auth-me', 'better.auth'])->get('me', function (\Illuminate\Http\Request $request) {
        $user = $request->attributes->get('better_auth.user', []);
        $session = $request->attributes->get('better_auth.session', []);

        return response()->json([
            'user' => [
                'id' => $user['id'] ?? null,
                'email' => $user['email'] ?? null,
                'name' => $user['name'] ?? null,
                'emailVerified' => $user['emailVerified'] ?? null,
                'image' => $user['image'] ?? null,
                'createdAt' => $user['createdAt'] ?? null,
            ],
            'auth' => [
                'provider' => 'better-auth',
                'sessionId' => $session['id'] ?? null,
                'expiresAt' => $session['expiresAt'] ?? null,
            ],
        ]);
    })->name('api.better-auth.me');
});

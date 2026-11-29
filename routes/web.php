<?php

use App\Http\Controllers\Web\AdminController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\InquiryController;
use App\Http\Controllers\Web\RegistrationController;
use App\Http\Controllers\Web\SiteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rute web — seluruh halaman dirender server (Blade), tanpa SPA
|--------------------------------------------------------------------------
| Halaman aktif dirender Blade. SPA React (public/dist) hanya cadangan untuk
| bundle Vite: aset statis /assets, /css, /images dilayani web server lewat
| try_files ($uri lalu /dist$uri) dan TIDAK pernah masuk ke router Laravel.
*/

Route::get('/', [SiteController::class, 'home'])->name('home');
Route::get('/katalog', [SiteController::class, 'katalog'])->name('katalog');
Route::get('/katalog/{program}', [SiteController::class, 'program'])->name('program');
Route::get('/verifikasi', [SiteController::class, 'verifikasi'])->name('verifikasi');
Route::get('/kontak', [SiteController::class, 'kontak'])->name('kontak');

Route::post('/kontak', [InquiryController::class, 'store'])
    ->middleware('throttle:public-forms')
    ->name('kontak.store');

Route::post('/daftar', [RegistrationController::class, 'store'])
    ->middleware('throttle:public-forms')
    ->name('daftar.store');

Route::middleware('guest')->group(function (): void {
    Route::get('/masuk', [AuthController::class, 'create'])->name('login');
    Route::post('/masuk', [AuthController::class, 'store'])->middleware('throttle:auth');
    Route::get('/daftar-akun', [AuthController::class, 'createRegister'])->name('register');
    Route::post('/daftar-akun', [AuthController::class, 'register'])
        ->middleware('throttle:auth')
        ->name('register.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/keluar', [AuthController::class, 'destroy'])->name('logout');
    Route::get('/akun', [AuthController::class, 'portal'])->name('account');
    Route::patch('/akun/pendaftaran/{regCode}/batal', [AuthController::class, 'cancelRegistration'])
        ->where('regCode', '[A-Za-z0-9\-]+')
        ->name('account.cancel');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'admin.web'])->group(function (): void {
    Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');

    Route::get('/pendaftaran', [AdminController::class, 'registrations'])->name('registrations');
    Route::get('/pendaftaran/ekspor', [AdminController::class, 'exportRegistrations'])
        ->name('registrations.export');
    Route::patch('/pendaftaran/{regCode}', [AdminController::class, 'updateRegistration'])
        ->where('regCode', '[A-Za-z0-9\-]+')
        ->name('registrations.update');
    Route::patch('/pendaftaran/{regCode}/reschedule', [AdminController::class, 'rescheduleRegistration'])
        ->where('regCode', '[A-Za-z0-9\-]+')
        ->name('registrations.reschedule');
    Route::get('/enrolled', [AdminController::class, 'enrolled'])->name('enrolled');

    Route::get('/sertifikat', [AdminController::class, 'certificates'])->name('certificates');
    Route::post('/sertifikat', [AdminController::class, 'storeCertificate'])->name('certificates.store');
    Route::patch('/sertifikat/{certId}', [AdminController::class, 'updateCertificate'])
        ->where('certId', '[A-Za-z0-9\-]+')
        ->name('certificates.update');

    Route::get('/mitra', [AdminController::class, 'partners'])->name('partners');
    Route::post('/mitra', [AdminController::class, 'storePartner'])->name('partners.store');
    Route::delete('/mitra/{id}', [AdminController::class, 'destroyPartner'])
        ->where('id', '[a-z0-9\-]+')
        ->name('partners.destroy');

    Route::get('/pesan', [AdminController::class, 'inquiries'])->name('inquiries');
    Route::patch('/pesan/{id}', [AdminController::class, 'updateInquiry'])->name('inquiries.update');
    Route::post('/akses', [AdminController::class, 'storeAdmin'])->name('admins.store');
    Route::delete('/akses/{uid}', [AdminController::class, 'destroyAdmin'])
        ->where('uid', '[A-Za-z0-9_\-]+')
        ->name('admins.destroy');

    Route::get('/program', [AdminController::class, 'programs'])->name('programs');
    Route::post('/program', [AdminController::class, 'storeProgram'])->name('programs.store');
    Route::patch('/program/{id}', [AdminController::class, 'updateProgram'])
        ->where('id', '[a-z0-9\-]+')
        ->name('programs.update');
    Route::patch('/program/{id}/toggle', [AdminController::class, 'toggleProgram'])
        ->where('id', '[a-z0-9\-]+')
        ->name('programs.toggle');
    Route::delete('/program/{id}', [AdminController::class, 'destroyProgram'])
        ->where('id', '[a-z0-9\-]+')
        ->name('programs.destroy');
});

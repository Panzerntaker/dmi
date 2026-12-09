<?php

use App\Http\Controllers\Web\AccountLinkController;
use App\Http\Controllers\Web\AdminController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\EmailVerificationController;
use App\Http\Controllers\Web\InquiryController;
use App\Http\Controllers\Web\RegistrationController;
use App\Http\Controllers\Web\SiteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rute web — seluruh halaman dirender server (Blade), tanpa SPA
|--------------------------------------------------------------------------
| Seluruh halaman dirender Blade. SPA React sudah dihapus, jadi tidak ada
| catch-all: aset statis (/css, /js, /images, /storage) dilayani web server
| dan TIDAK pernah masuk ke router Laravel.
*/

Route::get('/', [SiteController::class, 'home'])->name('home');
Route::get('/katalog', [SiteController::class, 'katalog'])->name('katalog');
Route::get('/katalog/{program}', [SiteController::class, 'program'])->name('program');
Route::get('/verifikasi', [SiteController::class, 'verifikasi'])
    // Kuota yang sama dengan /api/certificates: mencegah panen registry lewat
    // halaman HTML saat endpoint JSON sedang dibatasi.
    ->middleware('throttle:cert-lookup')
    ->name('verifikasi');
Route::get('/kontak', [SiteController::class, 'kontak'])->name('kontak');

Route::post('/kontak', [InquiryController::class, 'store'])
    ->middleware('throttle:public-forms')
    ->name('kontak.store');

Route::post('/daftar', [RegistrationController::class, 'store'])
    // `registrations` = 3/jam per email + 10/jam per IP + 2/menit per IP.
    // Kuota kursi adalah sumber daya terbatas; tanpa batas per email, satu
    // orang bisa memesan seluruh kursi satu batch dengan email berbeda.
    ->middleware('throttle:registrations')
    ->name('daftar.store');

// Tidak ada halaman GET /daftar: formulir pendaftaran hidup di /katalog dan
// /katalog/{program} sebagai modal. Sebelumnya GET /daftar jatuh ke 405 dan
// pengunjung yang mengetik/menyimpan URL itu melihat halaman error mentah.
Route::get('/daftar', fn () => redirect()->route('katalog', [], 302))->name('daftar');

Route::middleware('guest')->group(function (): void {
    Route::get('/masuk', [AuthController::class, 'create'])->name('login');
    Route::post('/masuk', [AuthController::class, 'store'])->middleware('throttle:login');
    Route::get('/daftar-akun', [AuthController::class, 'createRegister'])->name('register');
    Route::post('/daftar-akun', [AuthController::class, 'register'])
        ->middleware('throttle:auth')
        ->name('register.store');

    Route::get('/lupa-password', [AuthController::class, 'showForgotForm'])->name('password.request');
    Route::post('/lupa-password', [AuthController::class, 'sendResetLink'])
        ->middleware('throttle:auth')
        ->name('password.email');
});

// Formulir reset SENGAJA di luar grup `guest`.
//
// Tautan reset dibuka dari email, dan perangkat itu bisa saja masih punya sesi
// login aktif (perilaku normal: pengguna minta tautan justru karena lupa sandi
// di perangkat lain, lalu membukanya di perangkat yang masih masuk). Kalau
// rutenya di dalam `guest`, pengguna sah mendapat redirect dan reset tidak
// pernah selesai. Keamanannya tetap dipegang token bertanda tangan + email +
// `throttle:auth`, bukan status login.
//
// Konsekuensi yang diinginkan: setelah kata sandi berganti, sesi lama harus
// mati — dijaga `AuthenticateSession` (lihat bootstrap/app.php) yang
// membandingkan hash kata sandi di sesi dengan hash sekarang.
Route::get('/reset-password/{token}', [AuthController::class, 'showResetForm'])->name('password.reset');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:auth')
    ->name('password.update');

// RFC 9116 security.txt — kontak pelaporan kerentanan.
Route::get('/.well-known/security.txt', function (): \Illuminate\Http\Response {
    $expires = now()->addYear()->startOfDay()->toIso8601ZuluString();

    return response(
        implode("\n", [
            'Contact: mailto:'.config('dmi.contact.email'),
            'Contact: https://wa.me/6285161781194',
            'Expires: '.$expires,
            'Preferred-Languages: id, en',
            'Canonical: '.url('/.well-known/security.txt'),
            '',
        ]),
        200,
        ['Content-Type' => 'text/plain; charset=utf-8']
    );
})->name('security.txt');

// Verifikasi email (tautan bertanda tangan dari notifikasi).
Route::middleware('auth')->group(function (): void {
    Route::get('/email/verifikasi', [EmailVerificationController::class, 'notice'])
        ->name('verification.notice');
    Route::post('/email/verifikasi/kirim-ulang', [EmailVerificationController::class, 'send'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
});

// `signed` mencegah orang lain menandai email sebagai terverifikasi hanya
// dengan menebak id + hash. Throttle membatasi percobaan tautan.
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

// `verified.if_enforced` = middleware `verified` yang hanya aktif bila
// pengiriman email benar-benar dikonfigurasi (MAIL_MAILER bukan log/array).
// Tanpa itu, tautan verifikasi tidak pernah sampai dan mengunci peserta di
// luar portalnya sendiri. Dipasang pada area akun + aksi yang menyentuh kursi,
// bukan pada pendaftaran anonim (calon peserta belum punya akun).
Route::middleware(['auth', 'verified.if_enforced'])->group(function (): void {
    Route::post('/keluar', [AuthController::class, 'destroy'])->name('logout');
    Route::get('/akun', [AuthController::class, 'portal'])->name('account');
    Route::patch('/akun/pendaftaran/{regCode}/batal', [AuthController::class, 'cancelRegistration'])
        ->where('regCode', '[A-Za-z0-9\-]+')
        ->name('account.cancel');

    // Penautan pendaftaran tamu lewat kode: pengganti auto-claim saat login
    // yang tidak bisa dibuktikan tanpa verifikasi email.
    Route::post('/akun/tautkan', [AccountLinkController::class, 'store'])
        ->middleware(['throttle:account-link'])
        ->name('account.link');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'admin.web', 'audit.admin'])->group(function (): void {
    Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');
    Route::get('/audit', [AdminController::class, 'auditLog'])->name('audit');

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
    Route::get('/sertifikat/ekspor-bundle', [AdminController::class, 'exportCertificateBundle'])->name('certificates.export');
    Route::post('/sertifikat/pratinjau-digest', [AdminController::class, 'previewCertificateDigest'])
        ->middleware('throttle:api')
        ->name('certificates.preview-digest');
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
    // Setel kata sandi sementara: jalur pemulihan saat reset lewat email mati.
    Route::post('/akses/sandi', [AdminController::class, 'setTemporaryPassword'])
        ->middleware('throttle:admin-write')
        ->name('admins.password');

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

    // Catch-all PALING AKHIR di grup: path admin yang tidak ada harus memberi
    // respons sama dengan path yang ada (302 untuk tamu, 404 untuk non-admin),
    // supaya namespace admin tidak bisa dipetakan tanpa kredensial.
    Route::any('/{any?}', [AdminController::class, 'notFound'])
        ->where('any', '.*')
        ->name('not-found');
});

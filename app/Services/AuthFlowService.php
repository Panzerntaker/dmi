<?php

namespace App\Services;

use App\Jobs\SendPasswordResetLinkJob;
use App\Jobs\SendVerificationEmailJob;
use App\Models\Admin;
use App\Models\User;
use App\Support\LoginLockout;
use App\Support\DbRetry;
use App\Support\MailBudget;
use App\Support\PasswordResetAvailability;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Validated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Alur bisnis auth bersama Web + API (ekstraksi wave-12 lane 2, M-1).
 *
 * Transport (redirect/flash/session/token/JSON/pad/throttle) TETAP di
 * controller; service ini hanya menampung: register (duplikat dummy-hash,
 * transaksi, job verifikasi), attemptLogin (lockout-first, dummy check,
 * rehash, sync role), forgot (gate ketersediaan + reserve + dispatch job),
 * resetPassword (broker + clear lockout SETELAH sukses), resendVerification
 * (sinkron, kontrak 502), syncAdminRole uid-authoritative.
 *
 * Divergensi transport yang SENGAJA dipertahankan (jangan "disatukan"
 * diam-diam): validasi per-endpoint (nama min API 2 vs web 3; max password
 * login web 200), pesan galat per transport, locked 422-web vs 429-API,
 * event Failed/Validated hanya web, gate register = delivery_configured
 * saja vs forgot = PasswordResetAvailability (delivery + host publik).
 */
class AuthFlowService
{
    /**
     * Hash argon2id umpan untuk menyamakan waktu respons saat email tidak
     * terdaftar (anti-enumerasi berbasis timing). Parameter HARUS sama
     * dengan config/hashing.php (`ARGON_MEMORY`, `ARGON_TIME`); satu salinan
     * terpusat di sini menggantikan dua salinan controller (drift hazard).
     */
    public const DUMMY_HASH = '$argon2id$v=19$m=19456,t=2,p=1$MFA0TWNubzIvTk5WamdRRg$KgZGlaxkbleQzrPymXmkRdKj/d5IvaCsZXUziyjL/64';

    public function __construct(
        private readonly MailBudget $budget,
        private readonly PasswordResetAvailability $resetAvailability,
    ) {
    }

    public function emailVerificationEnabled(): bool
    {
        return (bool) config('mail.delivery_configured', false)
            && $this->resetAvailability->appUrlIsPublic();
    }

    /**
     * Registrasi: respons seragam baru/duplikat menjadi urusan controller;
     * di sini: cabang duplikat log + satu argon dummy, cabang baru transaksi
     * + job verifikasi (reserve sebelum dispatch, refund bila push gagal).
     * `verificationAvailable` dihitung SEBELUM cabang duplikat (anti-oracle)
     * dan SEBELUM reserve mengurangi sisa jatah.
     *
     * @param  array{name: string, email: string, password: string, display_name?: string|null}  $data  data tervalidasi controller
     * @return array{created: bool, user: User|null, verificationAvailable: bool}
     */
    public function register(array $data, ?string $ip, string $channel): array
    {
        $displayName = trim((string) ($data['display_name'] ?? $data['name']));
        $email = Str::lower(trim((string) $data['email']));

        $verificationAvailable = $this->emailVerificationEnabled()
            && $this->budget->remaining() > 0;

        if (User::query()->where('email', $email)->exists()) {
            Log::info('auth.register_duplicate', ['email_hash' => sha1($email), 'ip' => $ip]);

            // Samakan biaya komputasi dengan jalur "email baru" (satu argon2id).
            Hash::make((string) $data['password']);

            return ['created' => false, 'user' => null, 'verificationAvailable' => $verificationAvailable];
        }

        try {
            $user = DbRetry::run(fn (): User => DB::transaction(function () use ($displayName, $email, $data): User {
            $created = User::create([
                'display_name' => $displayName,
                'email' => $email,
                'password' => $data['password'],
                'role' => User::ROLE_MEMBER,
                'photo_url' => '',
                'email_verified_at' => null,
            ]);

            // Peran TIDAK PERNAH diberikan saat mendaftar. Dulu ada promosi
            // otomatis bila email pendaftar kebetulan ada di tabel `admins`,
            // sehingga baris allowlist yang belum punya pemilik bisa "diklaim"
            // siapa pun yang mendaftar lebih dulu. uid dibuat server, jadi
            // baris allowlist tidak mungkin sudah menunjuk akun ini sekarang;
            // promosi hanya lewat panel admin (uid) atau AdminSeeder.

            return $created;
            }));
        } catch (\Illuminate\Database\UniqueConstraintViolationException | \Illuminate\Database\QueryException $e) {
            // wave-13: race dua register bersamaan untuk email sama —
            // unique users.email menolak yang kedua. Samakan dengan cabang
            // duplikat (dummy hash sudah? belum: transaksi gagal sebelum
            // hash) — lakukan dummy check + respons generik, bukan 500.
            $msg = $e->getMessage();
            $isDuplicate = $e instanceof \Illuminate\Database\UniqueConstraintViolationException
                || str_contains($msg, 'UNIQUE constraint failed')
                || str_contains($msg, 'Duplicate entry');
            if (! $isDuplicate) {
                throw $e;
            }
            Log::info('auth.register_duplicate', ['email_hash' => sha1($email), 'ip' => $ip]);
            \Illuminate\Support\Facades\Hash::make((string) $data['password']);

            return ['created' => false, 'user' => null, 'verificationAvailable' => $verificationAvailable];
        }

        if ($this->emailVerificationEnabled()) {
            // Registrasi juga mengirim email, jadi WAJIB memakai anggaran yang
            // sama dengan reset & kirim-ulang verifikasi. Push job di dalam
            // request (ms); SMTP disentuh worker (OPFOR100-03). Kegagalan push
            // di-refund dan dilaporkan; respons generik tidak berubah.
            // wave-19 F4: token reservasi diserahkan ke job — worker
            // adalah proses lain dan refund() tanpa token kini no-op.
            try {
                $token = $this->budget->reserve();
            } catch (\Throwable $e) {
                report($e);
                $token = null;
            }
            if ($token !== null) {
                try {
                    dispatch(new SendVerificationEmailJob((int) $user->getKey(), $token))->onConnection('database');
                } catch (\Throwable $e) {
                    report($e);
                    $this->budget->refund($token);
                }
            }
        }

        Log::info('auth.register_created', ['email_hash' => sha1($email), 'ip' => $ip]);

        return ['created' => true, 'user' => $user, 'verificationAvailable' => $verificationAvailable];
    }

    /**
     * Uji kredensial bersama. TIDAK melakukan Auth::login/token/linkage —
     * itu urusan controller setelah kredensial mapan. Urutan kunci:
     * isLocked -> dummy check (kredensial TIDAK dievaluasi, failure TIDAK
     * dicatat) -> lookup -> unknown dummy check -> Hash::check -> rehash.
     * Event Failed/Validated hanya bila $emitAuthEvents (jalur web; perilaku
     * historis dipertahankan).
     *
     * @return array{status: 'authenticated'|'locked'|'failed'|'disabled', user: User|null, minutes: int, reason?: string}
     */
    public function attemptLogin(string $email, string $password, ?string $ip, bool $emitAuthEvents = false): array
    {
        // wave-18 L1-F1: normalisasi NFKC sama dengan kunci lockout agar
        // lookup akun dan bucket lockout tidak terpisah oleh varian
        // Unicode yang kolasi _ci samakan.
        $email = LoginLockout::normalizeEmail($email);

        if (LoginLockout::isLocked($email)) {
            // wave-19 F3: jalur locked SELALU dummy (parameter = config
            // sekarang), bukan hash akun. Memakai hash akun membocorkan
            // parameter hash tersimpan lewat timing (legacy m65536t4
            // ~575ms vs dummy ~28ms) — oracle keberadaan/usia akun.
            $this->checkHashSafe($password, self::DUMMY_HASH);

            $minutes = LoginLockout::remainingMinutes($email);
            Log::warning('auth.login_locked', ['email_hash' => sha1($email), 'ip' => $ip, 'minutes' => $minutes]);

            return ['status' => 'locked', 'user' => null, 'minutes' => $minutes];
        }

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->checkHashSafe($password, self::DUMMY_HASH);
            if ($emitAuthEvents) {
                event(new Failed('web', null, ['email' => $email, 'password' => $password]));
            }

            $this->registerFailedLogin($email, $ip);

            return ['status' => 'failed', 'user' => null, 'minutes' => 0];
        }

        if (! $this->checkHashSafe($password, (string) $user->password)) {
            if ($emitAuthEvents) {
                event(new Failed('web', $user, ['email' => $email, 'password' => $password]));
            }

            $this->registerFailedLogin($email, $ip);

            return ['status' => 'failed', 'user' => null, 'minutes' => 0];
        }

        if ($emitAuthEvents) {
            event(new Validated('web', $user));
        }

        // Evaluasi disabled SETELAH kata sandi cocok agar endpoint login
        // tidak menjadi oracle status akun bagi pihak tanpa kata sandi, dan
        // JANGAN hapus hit lockout bila akun disabled (W41-SEC-01).
        if ($user->isDisabled()) {
            Log::warning('auth.login_disabled', ['uid' => $user->uid, 'ip' => $ip]);

            return [
                'status' => 'disabled',
                'user' => null,
                'minutes' => 0,
                'reason' => (string) $user->disabled_reason,
            ];
        }

        LoginLockout::clear($email);

        // Naikkan hash lama: jalur login memakai Hash::check manual sehingga
        // `rehash_on_login` Laravel tidak berjalan (lihat config/hashing.php).
        // wave-19 F3: needsRehash pada hash asing/korup bisa melempar —
        // sukses check di atas berarti hash ini driver aktif, tapi jaga
        // tetap fail-safe (gagal rehash tidak boleh membatalkan login sah).
        try {
            $needsRehash = Hash::needsRehash((string) $user->password);
        } catch (\Throwable) {
            $needsRehash = false;
        }
        if ($needsRehash) {
            $user->forceFill(['password' => $password])->save();
        }

        return ['status' => 'authenticated', 'user' => $user, 'minutes' => 0];
    }

    /**
     * Sinkronkan peran dari allowlist admin lewat uid (bukan email: email
     * allowlist yang belum diklaim bisa didaftarkan siapa pun). Mengembalikan
     * apakah akun terdaftar di allowlist.
     */
    public function syncAdminRole(User $user): bool
    {
        $isListedAdmin = Admin::query()->where('uid', $user->uid)->exists();
        $expectedRole = $isListedAdmin ? User::ROLE_ADMIN : User::ROLE_MEMBER;

        if ($user->role !== $expectedRole) {
            $user->forceFill(['role' => $expectedRole])->save();
        }

        return $isListedAdmin;
    }

    /**
     * Lupa kata sandi: gate ketersediaan SEBELUM broker (jangan tulis token
     * yang tak akan sampai), reserve, lalu dispatch job. `available` TIDAK
     * PERNAH bergantung status broker (anti-oracle throttle per-email).
     *
     * @return array{available: bool}
     */
    public function sendPasswordResetLink(string $email): array
    {
        $token = $this->resetAvailability->isAvailable() ? $this->budget->reserve() : null;
        $available = $token !== null;

        if ($available) {
            try {
                dispatch(new SendPasswordResetLinkJob(Str::lower(trim($email)), $token))->onConnection('database');
            } catch (\Throwable $e) {
                report($e);
                $this->budget->refund($token);
            }
        }

        return ['available' => $available];
    }

    /**
     * Reset kata sandi via broker. Sukses saja yang membuka kunci login
     * (clear SETELAH broker sukses, bukan di dalam callback). Hash dibuat
     * eksplisit di sini; cast `hashed` pada User mengenali nilai ter-hash
     * sehingga tidak double-hash.
     *
     * @param  array{token: string, email: string, password: string, password_confirmation: string}  $data
     * @return array{status: 'reset'|'invalid', userId: string|null}
     */
    public function resetPassword(array $data): array
    {
        $resettingUserId = null;
        $email = Str::lower(trim((string) $data['email']));

        $existing = User::query()->where('email', $email)->first();
        if ($existing !== null && $existing->isDisabled()) {
            return ['status' => 'invalid', 'userId' => null];
        }

        $status = Password::reset(
            [
                'token' => (string) $data['token'],
                'email' => Str::lower(trim((string) $data['email'])),
                'password' => (string) $data['password'],
                'password_confirmation' => (string) $data['password_confirmation'],
            ],
            function (User $user, string $password) use (&$resettingUserId): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                    'must_change_password' => false,
                ])->save();

                // Semua sesi lama dicabut: token yang bocor tidak lagi berlaku.
                $user->tokens()->delete();

                $resettingUserId = (string) $user->getKey();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return ['status' => 'invalid', 'userId' => null];
        }

        LoginLockout::clear(LoginLockout::normalizeEmail((string) $data['email']));

        return ['status' => 'reset', 'userId' => $resettingUserId];
    }

    /**
     * Kirim ulang verifikasi SECARA SINKRON (kontrak API 502 saat SMTP mati
     * dipertahankan — job async akan mematahkan kontrak itu). RateLimiter
     * 3/300s tetap urusan controller API; jalur web tidak memakai limiter ini
     * dan hanya dibatasi throttle route.
     *
     * @return 'already_verified'|'unavailable'|'budget_exhausted'|'send_failed'|'sent'
     */
    public function resendVerification(User $user): string
    {
        if ($user->isDisabled()) {
            return 'unavailable';
        }

        if ($user->email_verified_at !== null) {
            return 'already_verified';
        }

        if (! $this->emailVerificationEnabled()) {
            return 'unavailable';
        }

        try {
            $reserved = $this->budget->reserve();
        } catch (\Throwable $e) {
            report($e);
            $reserved = null;
        }
        if ($reserved === null) {
            return 'budget_exhausted';
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);
            // SMTP mati tidak boleh membakar jatah harian.
            $this->budget->refund($reserved);

            return 'send_failed';
        }

        return 'sent';
    }

    /**
     * Hash::check aman untuk semua jalur login (wave-19 F3).
     *
     * Hash asing (mis. bcrypt saat driver aktif argon2id) atau korup
     * melempar RuntimeException dari hasher — dulu itu HTTP 500 dan
     * sekaligus oracle keberadaan akun (hanya akun terdaftar yang
     * bisa 500). Di sini: gagal generik = kredensial salah, dilaporkan
     * untuk observasi, dan disamakan waktunya dengan satu dummy check
     * agar jalur gagal-asing tidak terbedakan dari gagal-biasa.
     * Hash tidak sah TIDAK PERNAH dianggap cocok.
     */
    private function checkHashSafe(string $password, string $hashed): bool
    {
        try {
            return Hash::check($password, $hashed);
        } catch (\Throwable $e) {
            report($e);
            try {
                Hash::check($password, self::DUMMY_HASH);
            } catch (\Throwable) {
                // dummy statis valid menurut konstruksi; abaikan bila pun gagal.
            }

            return false;
        }
    }

    private function registerFailedLogin(string $email, ?string $ip): void
    {
        $failures = LoginLockout::registerFailure($email);

        if ($failures < LoginLockout::MAX_FAILURES) {
            Log::info('auth.login_failed', [
                'email_hash' => sha1($email),
                'ip' => $ip,
                'failures' => $failures,
            ]);

            return;
        }

        Log::warning('auth.account_locked', [
            'email_hash' => sha1($email),
            'ip' => $ip,
            'failures' => $failures,
        ]);
    }
}

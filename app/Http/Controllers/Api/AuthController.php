<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthUserResource;
use App\Models\Admin;
use App\Models\User;
use App\Rules\EmailDomainResolves;
use App\Rules\NotDisposableEmail;
use App\Rules\GmailAccountEmail;
use App\Rules\NotReservedEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\LoginLockout;
use App\Support\PasswordResetAvailability;
use App\Support\ResponseFloor;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Hash argon2id umpan untuk menyamakan waktu respons saat email tidak
     * terdaftar (anti-enumerasi berbasis timing).
     *
     * Parameter hash ini HARUS sama dengan config/hashing.php (`ARGON_MEMORY`,
     * `ARGON_TIME`). Bila biaya hash diturunkan tetapi konstanta ini tidak ikut
     * diperbarui, jalur "email tidak ada" justru menjadi jauh lebih lambat
     * daripada jalur normal dan timing oracle kembali terbuka.
     */
    private const DUMMY_HASH = '$argon2id$v=19$m=19456,t=2,p=1$MFA0TWNubzIvTk5WamdRRg$KgZGlaxkbleQzrPymXmkRdKj/d5IvaCsZXUziyjL/64';

    /** @var float|null Waktu mulai forgot; dipakai pad terminate OPFOR80-05. */
    private ?float $forgotStartedAt = null;

    /**
     * Balasan pendaftaran yang SERAGAM untuk email baru maupun yang sudah
     * terdaftar, agar endpoint ini tidak bisa dipakai menebak akun mana yang
     * ada. Register tidak menerbitkan token: klien harus login setelah
     * mendaftar, sama seperti alur web /daftar-akun.
     */
    private const REGISTER_GENERIC_MESSAGE = 'Pendaftaran diterima. Jika email tersebut belum terdaftar, akun Anda sudah aktif dan siap digunakan.';

    /**
     * POST /api/auth/register
     */
    public function register(Request $request): JsonResponse
    {
        // Lantai respons register (OPFOR120-02): cabang baru membayar transaksi
        // + INSERT + blok verifikasi, cabang duplikat hanya exists + satu argon
        // dummy — selisih ~+34-35 ms median terukur bersih (overlap=false).
        // Kedua cabang membayar pad yang sama sebelum respons, memakai config
        // lantai yang sama dengan forgot.
        $registerStartedAt = microtime(true);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'display_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:120'],
            // Tanpa aturan `unique`: pesan "Email sudah terdaftar" adalah oracle
            // enumerasi akun. Pemeriksaan duplikat dilakukan manual di bawah dan
            // responsnya dibuat identik dengan pendaftaran yang berhasil.
            'email' => [
                'required', 'string', 'email:rfc', 'max:160',
                new NotDisposableEmail,
                new EmailDomainResolves,
                new NotReservedEmail,
                // Keputusan Hans: AKUN baru hanya @gmail.com. Pemeriksaan ini
                // berjalan sebelum cek duplikat, jadi tidak bergantung pada
                // ada/tidaknya akun -> bukan oracle enumerasi.
                new GmailAccountEmail,
            ],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        $displayName = trim((string) ($data['display_name'] ?? $data['name']));
        $email = Str::lower(trim((string) $data['email']));

        // Apakah verifikasi email bisa dikirim SEKARANG. Dihitung sebelum cabang
        // duplikat dan dipakai di KEDUA respons, supaya nilainya tidak bergantung
        // pada ada/tidaknya akun — kalau berbeda, field ini sendiri menjadi
        // oracle enumerasi yang justru ditutup oleh respons seragam.
        //
        // Isinya keadaan instalasi (mailer aktif + sisa jatah harian), bukan
        // nasib satu email: dua pendaftaran berurutan pada keadaan yang sama
        // mendapat nilai sama.
        $verificationAvailable = $this->emailVerificationEnabled()
            && app(\App\Support\MailBudget::class)->remaining() > 0;

        // Respons SERAGAM untuk email baru maupun yang sudah terdaftar.
        //
        // Endpoint ini sengaja TIDAK lagi menerbitkan token dan TIDAK
        // mengembalikan objek `user`: kalau email duplikat dibalas tanpa token
        // sementara email baru dibalas dengan token, selisih bentuk respons itu
        // sendiri sudah menjadi oracle enumerasi akun. Klien harus login
        // setelah mendaftar (sama seperti alur web /daftar-akun).
        if (User::query()->where('email', $email)->exists()) {
            Log::info('auth.register_duplicate', ['email_hash' => sha1($email), 'ip' => $request->ip()]);

            // Samakan biaya komputasi dengan jalur "email baru" (satu argon2id),
            // supaya keberadaan akun tidak bisa disimpulkan dari waktu respons.
            Hash::make($data['password']);

            ResponseFloor::pad($registerStartedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

            return response()->json([
                'message' => self::REGISTER_GENERIC_MESSAGE,
                'emailVerificationAvailable' => $verificationAvailable,
            ], 201);
        }

        $user = DB::transaction(function () use ($displayName, $email, $data): User {
            $user = User::create([
                'display_name' => $displayName,
                'email' => $email,
                'password' => $data['password'],
                'role' => User::ROLE_MEMBER,
                'photo_url' => '',
            ]);

            // Peran TIDAK PERNAH diberikan saat mendaftar. Dulu ada promosi
            // otomatis bila email pendaftar kebetulan ada di tabel `admins`,
            // sehingga baris allowlist yang belum punya pemilik bisa "diklaim"
            // siapa pun yang mendaftar lebih dulu. uid dibuat server, jadi
            // baris allowlist tidak mungkin sudah menunjuk akun ini sekarang;
            // promosi hanya lewat panel admin (uid) atau AdminSeeder.
            return $user;
        });

        // Verifikasi email: `email_verified_at` SELALU dibiarkan NULL sampai
        // tautan bertanda tangan diklik. Dulu, saat mailer hanya `log`/`array`,
        // akun langsung dicap terverifikasi — itu membuat `emailVerified:true`
        // tidak membuktikan apa pun. Ketiadaan mailbox sekarang dinyatakan
        // jujur lewat `emailVerificationAvailable:false`, dan middleware
        // `verified.if_enforced` tetap no-op supaya pengguna tidak terkunci.
        if ($this->emailVerificationEnabled()) {
            // Registrasi juga mengirim email, jadi WAJIB memakai anggaran yang
            // sama dengan reset & kirim-ulang verifikasi. Dulu jalur ini tidak
            // memeriksa apa pun: pendaftaran massal bisa menghabiskan kuota
            // harian provider tanpa satu pun jatah tercatat.
            $budget = app(\App\Support\MailBudget::class);

            if ($budget->reserve()) {
                // Kirim verifikasi lewat job antrian database (OPFOR100-03).
                // Dulu sendEmailVerificationNotification() sinkron di dalam
                // request: hanya cabang BARU yang membayar SMTP, sehingga
                // dengan mailer aktif + SMTP lambat (sink delay 600 ms)
                // respons baru ~+956 ms median vs duplikat (overlap=false)
                // — oracle enumerasi yang hidup juga di FPM karena notify
                // jalan mid-request sebelum fastcgi_finish_request.
                //
                // defer()/afterResponse TIDAK cukup di SAPI non-FPM: keduanya
                // jalan di fase terminate (Kernel::terminate), dan di
                // php -S socket belum ditutup sampai terminate selesai —
                // klien baru membaca body saat close, jadi delta ~+1000 ms
                // tetap terlihat (terukur HTTP scratch pasca-defer). Push job
                // ke tabel `jobs` (koneksi database, tanpa worker di STB —
                // DEPLOY.md) selesai di dalam request dalam hitungan ms dan
                // respons tidak menunggu SMTP sama sekali; pengiriman SMTP
                // terjadi saat worker mengambil job, atau — bila worker belum
                // aktif — job tetap INSERTED dan terlihat di antrean, bukan
                // hilang diam-diam. Kegagalan push (tabel jobs hilang)
                // di-refund dan dilaporkan, respons 201 tetap generik.
                // Job antrian database: push di dalam request (ms), SMTP
                // disentuh worker, bukan request (OPFOR100-03). Queue sync
                // (test lokal) menjalankan job inline.
                try {
                    dispatch(function () use ($user, $budget): void {
                        try {
                            $user->sendEmailVerificationNotification();
                        } catch (\Throwable $e) {
                            report($e);
                            $budget->refund();
                        }
                    })->onConnection('database');
                } catch (\Throwable $e) {
                    report($e);
                    $budget->refund();
                }
            }
        }

        Log::info('auth.register_created', ['email_hash' => sha1($email), 'ip' => $request->ip()]);

        ResponseFloor::pad($registerStartedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

        return response()->json([
            'message' => self::REGISTER_GENERIC_MESSAGE,
            'emailVerificationAvailable' => $verificationAvailable,
        ], 201);
    }

    /**
     * POST /api/auth/login
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string'],
        ]);

        // Pembatasan laju login ada dua lapis:
        // 1. limiter `login` pada route (5/menit per IP + 5/menit per akun).
        // 2. lockout progresif per akun di bawah, yang TIDAK bisa dikalahkan
        //    rotasi IP — inilah yang sebenarnya menahan brute force terdistribusi.
        $email = Str::lower(trim((string) $data['email']));

        // Kunci per akun dipakai BERSAMA web dan API (App\Support\LoginLockout).
        // Dulu kedua transport punya kunci cache sendiri, sehingga jatah tebakan
        // efektif menjadi gabungan keduanya (15 per jendela).
        $isLocked = LoginLockout::isLocked($email);

        $user = User::query()->where('email', $email)->first();

        // Kunci diperiksa SEBELUM kata sandi diverifikasi.
        //
        // Dulu verifikasi jalan lebih dulu dan lockout baru diumumkan di cabang
        // gagal. Akibatnya, selama jendela kunci setiap tebakan tetap
        // dievaluasi: salah -> 429, benar -> 200. Itu memberi oracle 200-vs-429
        // per tebakan sekaligus membuat kunci tidak menahan brute force
        // (terbukti dengan probe 12 IP bergilir: tebakan benar tetap 200).
        if ($isLocked) {
            // Biaya hash tetap dijalankan agar lama respons tidak membocorkan
            // keberadaan akun, tetapi kredensial TIDAK diperiksa.
            Hash::check($data['password'], $user?->password ?? self::DUMMY_HASH);

            $minutes = LoginLockout::remainingMinutes($email);
            Log::warning('auth.login_locked', ['email_hash' => sha1($email), 'ip' => $request->ip()]);

            throw ValidationException::withMessages([
                'email' => "Akun ini terkunci sementara karena terlalu banyak percobaan gagal. Coba lagi dalam {$minutes} menit.",
            ])->status(429);
        }

        // Samakan biaya komputasi untuk email yang ada maupun tidak ada.
        // Tanpa ini, respons untuk email terdaftar butuh ~1,3 detik (argon2id)
        // sementara email asing ~5 ms, sehingga penyerang bisa memetakan akun
        // hanya dari waktu respons walau pesan galatnya identik.
        if ($user === null) {
            Hash::check($data['password'], self::DUMMY_HASH);
        }

        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            $this->registerFailedLogin($email, $request);

            throw ValidationException::withMessages([
                'email' => 'Email atau kata sandi tidak sesuai.',
            ]);
        }

        LoginLockout::clear($email);

        // Naikkan hash lama ke parameter argon2id yang berlaku sekarang.
        //
        // Login API memakai Hash::check manual (bukan Auth::attempt), sehingga
        // `rehash_on_login` milik Laravel TIDAK berjalan di jalur ini. Tanpa
        // blok berikut, akun yang hash-nya dibuat dengan biaya lama akan tetap
        // memakai biaya lama selamanya — dan selisih waktu verifikasinya
        // (1.4 s vs 0.2 s) kembali menjadi oracle "email ini ada".
        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $data['password']])->save();
        }

        // Sinkronkan peran dari allowlist admin agar pencabutan akses langsung
        // berlaku. Kecocokan WAJIB lewat uid, bukan email: email allowlist yang
        // belum diklaim bisa didaftarkan siapa pun, lalu login akan
        // mempromosikannya menjadi admin tanpa verifikasi apa pun.
        $isListedAdmin = Admin::query()->where('uid', $user->uid)->exists();
        $expectedRole = $isListedAdmin ? User::ROLE_ADMIN : User::ROLE_MEMBER;

        if ($user->role !== $expectedRole) {
            $user->forceFill(['role' => $expectedRole])->save();
        }

        // Tautkan pendaftaran tamu beremail sama ke akun ini, supaya pemilik
        // bisa melihat/membatalkannya di portal.
        app(\App\Services\RegistrationLinkageService::class)->claimForUser($user, 'api-login');

        $token = $user->createToken($this->tokenName($request))->plainTextToken;
        $this->pruneApiTokens($user);

        return response()->json([
            'user' => new AuthUserResource($user->fresh()),
            'token' => $token,
        ]);
    }

    /**
     * GET /api/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => new AuthUserResource($request->user()),
        ]);
    }

    /**
     * POST /api/auth/logout -> 204
     */
    public function logout(Request $request): JsonResponse
    {
        // Logout = keluar dari semua perangkat. Membiarkan token lain hidup
        // membuat "logout" hanya menyembunyikan sesi yang tampak di klien.
        $request->user()->tokens()->delete();

        return response()->json(null, 204);
    }

    /**
     * POST /api/auth/forgot-password -> { message, passwordResetAvailable }
     */
    public function forgotPassword(Request $request, PasswordResetAvailability $resetAvailability): JsonResponse
    {
        $startedAt = microtime(true);
        $this->forgotStartedAt = $startedAt;
        // Pad terminate berjalan SETELAH deferred SMTP (OPFOR80-05): di SAPI
        // tanpa fastcgi_finish_request terminate masih terlihat klien, jadi
        // lantai in-controller saja runtuh vs SMTP lambat. Urutan defer():
        // callback ini didaftarkan sebelum broker mengirim, sehingga ia jalan
        // setelah pengiriman deferred selesai.
        defer(function () use ($startedAt): void {
            ResponseFloor::padTerminate(
                $startedAt,
                (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS)
            );
        });

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
        ]);

        $email = Str::lower(trim((string) $data['email']));

        // Cek ketersediaan SEBELUM broker. Bila email tidak mungkin berangkat
        // (mailer log/array) atau tautan reset menunjuk host internal, jangan
        // buat baris `password_reset_tokens`: token itu tidak akan pernah
        // sampai ke pengguna dan hanya menumpuk sebagai sampah.
        //
        // Nilai flag konstan per instalasi (bukan per email), jadi tidak
        // menjadi oracle keberadaan akun.
        $resetAvailable = $resetAvailability->isAvailable();

        // Anggaran email harian, diperiksa TANPA memakannya. Memakai jatah di
        // sini membuat email yang tidak terdaftar pun membakar kuota, sehingga
        // penyerang anonim bisa menghabiskannya dan pengguna sah kehilangan
        // reset. Status anggaran global, bukan per email -> tetap seragam.
        $budget = app(\App\Support\MailBudget::class);

        if ($resetAvailable && ! $budget->reserve()) {
            $resetAvailable = false;
        }

        if ($resetAvailable) {
            // Push job broker ke antrean `database` (LANE AUTH 100-item #1,
            // pola sama dengan register 100-03): request hanya INSERT job
            // (ms), SMTP disentuh worker. sendResetLink sinkron di request
            // membuat jalur terdaftar membayar pembuatan token + pengiriman
            // SMTP sementara jalur asing langsung 200 — delta terlihat klien
            // walau pad terminate 2.3 dtk (80-05 sisa). Job gagal/terdaftar:
            // refund SATU kali di titik yang sama seperti cabang sinkron.
            $status = null;
            try {
                dispatch(function () use ($email, $budget, &$status): void {
                    try {
                        $status = Password::sendResetLink(['email' => $email]);
                    } catch (\Throwable $e) {
                        report($e);
                        $status = null;
                    }
                    if ($status !== Password::RESET_LINK_SENT) {
                        $budget->refund();
                    }
                })->onConnection('database');
            } catch (\Throwable $e) {
                report($e);
                $budget->refund();
            }

            // Jangan bocorkan keberadaan akun DAN jangan bocorkan throttle per-email:
            // dulu email terdaftar yang diminta dua kali membalas 429 sementara email
            // asing selalu 200 — itu oracle. Throttle broker tetap berjalan diam-diam
            // (tidak mengirim ulang), sementara klien selalu melihat 200 yang sama.
            unset($status);
        }

        // Samakan waktu respons kedua cabang (TEMUAN: TIMING-ENUM-FORGOT).
        ResponseFloor::pad($startedAt, (int) config('dmi.forgot_response_floor_ms', ResponseFloor::DEFAULT_FLOOR_MS));

        return response()->json([
            'message' => $resetAvailable
                ? 'Jika alamat email terdaftar, tautan reset kata sandi telah dikirim.'
                : 'Reset kata sandi mandiri belum tersedia di server ini. Hubungi admin untuk mengatur ulang kata sandi.',
            'passwordResetAvailable' => $resetAvailable,
        ]);
    }

    /**
     * POST /api/auth/reset-password -> { message }
     *
     * Body: { token, email, password, password_confirmation }
     * Melengkapi tautan yang dikirim ResetPasswordNotification
     * (`/reset-password?token=...&email=...`) sehingga alur reset tuntas di SPA.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        /** @var string|null $resettingUserId uid pemilik kata sandi yang direset */
        $resettingUserId = null;

        $status = Password::reset(
            [
                'token' => (string) $data['token'],
                'email' => Str::lower(trim((string) $data['email'])),
                'password' => (string) $data['password'],
                'password_confirmation' => (string) $request->input('password_confirmation'),
            ],
            function (User $user, string $password) use (&$resettingUserId): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                // Semua sesi lama dicabut: token yang bocor tidak lagi berlaku.
                $user->tokens()->delete();

                $resettingUserId = (string) $user->getKey();
            }
        );

        // Semua kegagalan (token salah, email tidak ada, throttle) memakai
        // respons IDENTIK. Membedakan errors.token vs errors.email membuat
        // endpoint ini menjadi oracle keberadaan akun.
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => 'Tautan reset kata sandi tidak valid atau sudah kedaluwarsa. Mohon minta tautan baru.',
            ]);
        }

        // Buka kunci login SETELAH broker melaporkan sukses. Di dalam callback,
        // rollback apa pun akan membuka kunci tanpa kata sandi berganti.
        LoginLockout::clear((string) $data['email']);

        // Kata sandi berubah di tengah request: buang memo hash middleware
        // bila request ini juga berbagi sesi web. API stateless tidak punya
        // cap sesi (middleware hanya di grup `web`), ini no-op aman untuk
        // request tanpa sesi — memanggilnya membuat semua jalur reset
        // konsisten dan tahan bila endpoint dipindah ke grup stateful.
        \App\Http\Middleware\BindSessionToPassword::forgetCurrentHash($request, $resettingUserId);

        return response()->json([
            'message' => 'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru.',
        ]);
    }

    /**
     * POST /api/auth/resend-verification -> { message }
     */
    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'Email akun ini sudah terverifikasi.']);
        }

        if (! $this->emailVerificationEnabled()) {
            // Jangan mengarang status terverifikasi. Sampaikan apa adanya.
            return response()->json([
                'message' => 'Verifikasi email belum diaktifkan pada server ini, jadi tautan verifikasi tidak dapat dikirim.',
                'emailVerificationAvailable' => false,
            ]);
        }

        $key = 'resend-verification:'.$user->getKey();
        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw ValidationException::withMessages([
                'email' => 'Permintaan pengiriman ulang terlalu sering. Coba lagi beberapa menit lagi.',
            ])->status(429);
        }

        RateLimiter::hit($key, 300);

        $budget = app(\App\Support\MailBudget::class);

        if (! $budget->reserve()) {
            // Anggaran harian habis: jangan kirim dan jangan pura-pura terkirim.
            return response()->json([
                'message' => 'Pengiriman email sedang penuh hari ini. Coba lagi besok atau hubungi admin admisi.',
            ], 429);
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);
            // SMTP mati tidak boleh membakar jatah harian.
            $budget->refund();

            return response()->json([
                'message' => 'Email verifikasi gagal dikirim. Coba lagi beberapa saat atau hubungi admin admisi.',
            ], 502);
        }

        return response()->json(['message' => 'Tautan verifikasi email baru telah dikirim.']);
    }

    /**
     * Catat kegagalan kredensial ke kunci bersama (web + API).
     *
     * Sejak AUTH380-06 kunci diperiksa SEBELUM verifikasi, sehingga method ini
     * hanya terpanggil untuk kredensial yang benar-benar salah — percobaan saat
     * terkunci keluar lebih awal dan tidak memperpanjang kunci.
     */
    private function registerFailedLogin(string $email, Request $request): void
    {
        $failures = LoginLockout::registerFailure($email);

        if ($failures < LoginLockout::MAX_FAILURES) {
            Log::info('auth.login_failed', [
                'email_hash' => sha1($email),
                'ip' => $request->ip(),
                'failures' => $failures,
            ]);

            return;
        }

        Log::warning('auth.account_locked', [
            'email_hash' => sha1($email),
            'ip' => $request->ip(),
            'failures' => $failures,
        ]);
    }

    /**
     * Verifikasi email hanya masuk akal bila email benar-benar bisa berangkat.
     *
     * Dulu cek ini hanya membandingkan `mail.default` dengan log/array, sehingga
     * mailer `failover` (smtp lalu log) atau `smtp` berkredensial kosong
     * dianggap aktif — pengguna dijanjikan tautan yang tidak pernah datang.
     * Sekarang satu sumber: `mail.delivery_configured` (config/mail.php).
     */
    private function emailVerificationEnabled(): bool
    {
        return (bool) config('mail.delivery_configured', false);
    }

    private function tokenName(Request $request): string
    {
        return Str::limit('web:'.($request->userAgent() ?: 'unknown'), 200, '');
    }

    /**
     * Cabut token API terlama bila melewati batas per akun.
     *
     * Tanpa ini, tiga login berurutan meninggalkan tiga token yang semuanya
     * tetap valid sampai kedaluwarsa/lokal logout — permukaan pencurian token
     * tumbuh seiring pemakaian normal.
     */
    private function pruneApiTokens(User $user): void
    {
        $keep = max(1, (int) config('dmi.max_api_tokens_per_user', 5));

        $keepIds = $user->tokens()
            ->orderByDesc('id')
            ->limit($keep)
            ->pluck('id');

        $user->tokens()->whereNotIn('id', $keepIds)->delete();
    }
}

<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\DbRetry;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Panel admin web — domain access (TODO100 #21: pecahan dari Web\AdminController, nol perubahan perilaku).
 */
class AdminAccessController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function storeAdmin(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'label' => ['required', 'string', 'max:120'],
            'uid' => ['nullable', 'string', 'max:128'],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $user = User::query()->where('email', $email)->first();

        // wave-13: akun WAJIB ada (paritas API). Dulu uid bebas dari body
        // bisa membuat baris allowlist untuk uid yang email-nya milik orang
        // lain; promosi hanya lewat uid akun yang sudah terdaftar.
        if ($user === null) {
            throw ValidationException::withMessages([
                'email' => 'Email belum terdaftar sebagai akun pengguna. Minta pengguna mendaftar di /masuk terlebih dahulu.',
            ]);
        }

        $uid = $user->uid;

        if (Admin::query()->where('uid', $uid)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Akun ini sudah terdaftar dalam allowlist administrator.',
            ]);
        }

        try {
            DbRetry::run(fn () => DB::transaction(function () use ($uid, $email, $data, $request, $user): void {
                Admin::create([
                    'uid' => $uid,
                    'email' => $email,
                    'label' => trim(strip_tags((string) $data['label'])),
                    'added_by' => (string) ($request->user()?->email ?: $request->user()?->uid),
                ]);

                if ($user !== null) {
                    $user->forceFill(['role' => User::ROLE_ADMIN])->save();
                }
            }));
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                throw ValidationException::withMessages([
                    'email' => 'Akun ini sudah terdaftar dalam allowlist administrator.',
                ]);
            }
            throw $e;
        }

        $this->audit->record('admin.granted', 'admin', $email, [], [
            'uid' => $uid,
            'email' => $email,
            'label' => trim(strip_tags((string) $data['label'])),
        ]);

        return back()->with('status', 'Administrator '.$email.' ditambahkan ke daftar akses.');
    }

    public function destroyAdmin(Request $request, string $uid): RedirectResponse
    {
        $current = $request->user();

        // wave-18: cek param ternormalisasi dulu (SQLite '=' case-
        // sensitive -> varian kapital 404 sebelum lookup; MariaDB _ci
        // tetap butuh guard uid DB di bawah untuk varian yang cocok).
        $paramUid = mb_strtolower(trim($uid), 'UTF-8');
        if ($paramUid === 'super-admin-bootstrap'
            || ($current !== null && mb_strtolower(trim((string) $current->uid), 'UTF-8') === $paramUid)) {
            return back()->withErrors([
                'admin' => 'Anda tidak dapat mencabut akses administrator utama atau akun Anda sendiri.',
            ]);
        }

        $admin = Admin::query()->where('uid', $uid)->firstOrFail();

        // wave-18 L3-TERBUKTI-1: guard harus membaca uid DB, bukan route
        // param. Kolasi utf8mb4_unicode_ci membuat SUPER-ADMIN-BOOTSTRAP
        // lolos === lalu where() tetap menemukan baris — guard tembus.
        if ((string) $admin->uid === 'super-admin-bootstrap' || ($current !== null && (string) $current->uid === (string) $admin->uid)) {
            return back()->withErrors([
                'admin' => 'Anda tidak dapat mencabut akses administrator utama atau akun Anda sendiri.',
            ]);
        }

        DbRetry::run(fn () => DB::transaction(function () use ($admin, $current): void {
            $admin->delete();

            // Hanya uid. Mencocokkan email di sini men-demote akun yang
            // emailnya kebetulan sama dengan baris allowlist uid lain —
            // sumber kebenaran kedua yang sudah ditutup di login dan register.
            $user = User::query()->where('uid', $admin->uid)->first();
            if ($user !== null && ($current === null || $user->getKey() !== $current->getKey())) {
                $user->forceFill(['role' => User::ROLE_MEMBER])->save();
                $user->tokens()->delete();
            }
        }));

        $this->audit->record('admin.revoked', 'admin', (string) $admin->uid, [
            'email' => $admin->email,
            'label' => $admin->label,
        ], [], ['by' => $current?->email]);

        return back()->with('status', 'Akses admin '.$admin->email.' dicabut.');
    }

    /**
     * POST /admin/akses/sandi — admin menyetel kata sandi sementara untuk akun.
     *
     * Jalur pemulihan resmi selama reset mandiri lewat email belum bisa dipakai
     * (MAIL_MAILER=log dan/atau APP_URL masih IP internal). Admin mengetik kata
     * sandi sementara, menyampaikannya lewat kanal aman (WhatsApp/telepon), lalu
     * pengguna menggantinya sendiri.
     *
     * Yang SENGAJA tidak dilakukan: membuat token reset dan menampilkannya di
     * respons. Token di respons berarti token masuk riwayat peramban, cache
     * proxy, dan log akses. Kata sandi tidak pernah masuk audit_logs (kunci
     * sensitif dibuang AuditLogger) maupun Log::.
     */
    public function setTemporaryPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            'password' => ['required', 'string', 'max:200', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            throw ValidationException::withMessages([
                'email' => 'Belum ada akun dengan email '.$email.'. Minta pengguna mendaftar di /daftar-akun lebih dulu.',
            ]);
        }

        // wave-13: akun administrator utama (bootstrap yatim) tidak dapat
        // disetel dari panel — jalur pemulihan darurat (seeder/DB) saja.
        // Admin lain menyetel kata sandi sendiri tetap sah (dirusak oleh
        // OrchSessionForgetHashTest yang disengaja).
        if ((string) $user->uid === 'super-admin-bootstrap') {
            throw ValidationException::withMessages([
                'email' => 'Kata sandi akun administrator tidak dapat disetel dari panel ini. Gunakan jalur pemulihan darurat (seeder/DB).',
            ]);
        }

        DbRetry::run(fn () => DB::transaction(function () use ($user, $data): void {
            $user->forceFill([
                'password' => $data['password'],
                'remember_token' => Str::random(60),
            ])->save();

            // Semua token API lama mati: bila kata sandi disetel karena akun
            // disalahgunakan, token yang sudah beredar harus ikut dicabut.
            $user->tokens()->delete();
        }));

        // Buka kunci login SETELAH transaksi commit. Di dalam transaksi,
        // rollback akan membuka kunci tanpa kata sandi benar-benar berganti.
        // Admin biasanya dipanggil justru karena pengguna tidak bisa masuk.
        \App\Support\LoginLockout::clear((string) $user->email);

        // Kata sandi BERUBAH di tengah request admin: buang memo hash
        // middleware supaya cap sesi admin ditulis dari hash BARU bila
        // admin menyetel kata sandinya sendiri, dan untuk akun target
        // bila sesi itu kebetulan miliknya. Tanpa ini, `storeIfAuthenticated()`
        // sesudah respons menulis memo lama sebagai cap — sesi yang
        // seharusnya mati justru dicap sebagai sah dengan hash basi.
        \App\Http\Middleware\BindSessionToPassword::forgetCurrentHash($request, $user->getKey());

        $this->audit->record('admin.password_reset', 'user', (string) $user->uid, [
            'email' => $email,
        ], [], ['by' => $request->user()?->email, 'mode' => 'temporary-password']);

        return back()->with('status', 'Kata sandi sementara untuk '.$email.' sudah disetel. Sampaikan lewat kanal aman dan minta pengguna segera menggantinya.');
    }

}

<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Admin default dari environment:
 *   ADMIN_EMAIL, ADMIN_PASSWORD, ADMIN_NAME
 *
 * Seeder ini idempoten dan TIDAK menimpa kata sandi akun yang sudah ada
 * (kecuali ADMIN_FORCE_UPDATE=true), sehingga aman dijalankan ulang saat deploy.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        // $_ENV dipakai (bukan getenv) agar identik dengan sumber yang dibaca env()/config.
        $email = Str::lower(trim((string) ($_ENV['ADMIN_EMAIL'] ?? '')));

        if ($email === '') {
            $this->command?->warn('ADMIN_EMAIL kosong — admin default dilewati. Isi di .env lalu jalankan ulang seeder ini.');

            return;
        }

        $name = trim((string) ($_ENV['ADMIN_NAME'] ?? 'Administrator PT Dharma Masagi Indonesia')) ?: 'Administrator PT Dharma Masagi Indonesia';
        $password = (string) ($_ENV['ADMIN_PASSWORD'] ?? '');
        $forceUpdate = filter_var($_ENV['ADMIN_FORCE_UPDATE'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Guard klaim email: bila sudah ada baris allowlist dengan email ini
        // tetapi uid-nya berbeda, jangan promosikan pemilik email sekarang.
        // Email bisa berpindah tangan (akun lama dihapus, alamat dipakai akun
        // baru); mempromosikan otomatis akan menyerahkan akses admin ke akun
        // yang tidak pernah ditunjuk baris allowlist.
        $existingByEmail = Admin::query()->where('email', $email)->first();
        $user = User::query()->where('email', $email)->first();

        if ($existingByEmail !== null && $user !== null && (string) $existingByEmail->uid !== (string) $user->uid) {
            $this->command?->warn(
                'ADMIN_EMAIL '.$email.' sudah terdaftar di tabel admins dengan uid '
                .$existingByEmail->uid.' (akun sekarang: '.$user->uid.').'
                .' Promosi dilewati; perbaiki barisnya manual bila memang akun baru.'
            );

            return;
        }

        $isNewUser = $user === null;
        $previousRole = $user?->role;
        $previousVerifiedAt = $user?->email_verified_at;

        if ($user === null) {
            if (strlen($password) < 8) {
                $this->command?->error('ADMIN_PASSWORD minimal 8 karakter. Admin default tidak dibuat.');

                return;
            }

            $user = User::create([
                'display_name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'role' => User::ROLE_ADMIN,
                'email_verified_at' => now(),
                'photo_url' => '',
            ]);
        } else {
            $user->forceFill([
                'role' => User::ROLE_ADMIN,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ]);

            if ($forceUpdate && strlen($password) >= 8) {
                $user->password = Hash::make($password);
            }

            $user->save();
        }

        // `created_at` insert-only: di versi lama ia ikut ditulis pada update,
        // sehingga setiap seeder run menghapus riwayat kapan akses diberikan.
        $exists = Admin::query()->where('uid', $user->uid)->exists();

        $payload = [
            'email' => $email,
            'label' => trim((string) ($_ENV['ADMIN_LABEL'] ?? 'Super Admin Utama')),
            'added_by' => 'Sistem Dharma Masagi',
            'updated_at' => now(),
        ];

        if (! $exists) {
            $payload['created_at'] = now();
        }

        Admin::query()->updateOrInsert(['uid' => $user->uid], $payload);

        // OPFOR101-05: promosi/buat admin default wajib tercatat audit_logs
        // (actor system — seeder jalan tanpa sesi login). Hanya bila
        // user baru dibuat ATAU role berubah ATAU verifikasi berubah;
        // re-run idempoten tidak menulis baris audit ganda.
        $promoted = $isNewUser
            || $previousRole !== User::ROLE_ADMIN
            || ($previousVerifiedAt === null && $user->email_verified_at !== null);
        if ($promoted) {
            AuditLog::create([
                'actor_uid' => 'system',
                'actor_email' => 'system',
                'ip' => null,
                'user_agent' => 'AdminSeeder',
                'action' => 'admin.seeder_promoted',
                'target_type' => 'admin',
                'target_id' => (string) $user->uid,
                'before' => $isNewUser ? null : ['role' => $previousRole, 'email_verified_at' => $previousVerifiedAt?->toDateTimeString(), 'email' => $email],
                'after' => ['role' => User::ROLE_ADMIN, 'email' => $email, 'allowlist' => true],
                'meta' => ['source' => 'AdminSeeder', 'created_user' => $isNewUser],
            ]);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\Admin;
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

        $user = User::query()->where('email', $email)->first();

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

        Admin::query()->updateOrInsert(
            ['uid' => $user->uid],
            [
                'email' => $email,
                'label' => trim((string) ($_ENV['ADMIN_LABEL'] ?? 'Super Admin Utama')),
                'added_by' => 'Sistem Dharma Masagi',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }
}

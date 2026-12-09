<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Pendaftaran AKUN hanya menerima email @gmail.com.
 *
 * Aturan ini berlaku pada pembuatan akun baru saja — API
 * `POST /api/auth/register` dan web `POST /daftar-akun`. Yang TIDAK dibatasi:
 *
 *   - login, lupa/reset kata sandi akun lama (termasuk non-gmail);
 *   - pesan kontak (/kontak, /api/inquiries) — itu bukan akun;
 *   - pendaftaran peserta oleh tamu (/daftar, /api/registrations);
 *   - akun admin yang dibuat seeder/allowlist — operasional lembaga.
 *
 * Keputusan Hans: HANYA `gmail.com`. `googlemail.com` (alias resmi Google di
 * masa lalu) ikut ditolak supaya aturan ini punya satu bentuk pasti, dan
 * pesannya sama supaya tidak memberi petunjuk tambahan. Sub-domain dan domain
 * yang sekadar berakhiran "gmail.com" (mis. `gmail.com.evil.tld`,
 * `mail.gmail.com`) juga ditolak: pencocokan dilakukan pada label domain
 * terakhir, bukan `str_ends_with`.
 *
 * Catatan anti-enumerasi: pemeriksaan domain berjalan SEBELUM cek duplikat dan
 * tidak bergantung pada ada/tidaknya akun. Domain email bukan rahasia akun,
 * jadi 422 di sini tidak membocorkan apa pun; respons untuk gmail yang sah
 * tetap seragam (201 dan pesan generik) baik akunnya sudah ada atau belum.
 */
class GmailAccountEmail implements ValidationRule
{
    /** Domain yang diterima, persis. */
    public const ALLOWED_DOMAIN = 'gmail.com';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        if (! self::isAllowed((string) $value)) {
            $fail('Pendaftaran akun hanya menerima email @gmail.com.');
        }
    }

    public static function isAllowed(string $email): bool
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');

        if ($at === false) {
            return false;
        }

        return substr($email, $at + 1) === self::ALLOWED_DOMAIN;
    }
}

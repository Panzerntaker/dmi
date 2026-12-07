<?php

namespace App\Rules;

use App\Support\DisposableEmail;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Menolak alamat dari penyedia email sekali-pakai (temp mail).
 *
 * Dipakai pada SEMUA jalur yang menerima email publik: pendaftaran akun,
 * pendaftaran peserta, dan formulir kontak. Pesan galat sengaja menyebut
 * aturannya secara terbuka — ini bukan informasi rahasia, dan pengguna sah
 * yang salah ketik perlu tahu cara memperbaikinya.
 */
class NotDisposableEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (! DisposableEmail::hasPublicDomain($value)) {
            $fail('Alamat email harus memakai domain publik yang valid (contoh: nama@domain.com).');

            return;
        }

        if (DisposableEmail::isDisposable($value)) {
            $fail('Email sementara (temp mail) tidak diterima. Gunakan email aktif yang bisa Anda akses.');
        }
    }
}

<?php

namespace App\Rules;

use App\Support\ReservedEmails;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Tolak pendaftaran mandiri memakai alamat yang dicadangkan lembaga.
 *
 * Akun admin dibuat lewat seeder/allowlist, bukan pendaftaran publik, sehingga
 * aturan ini tidak menghalangi operasional.
 */
class NotReservedEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (ReservedEmails::isReserved($value)) {
            $fail('Alamat email ini dicadangkan untuk keperluan resmi lembaga. Gunakan email pribadi Anda.');
        }
    }
}

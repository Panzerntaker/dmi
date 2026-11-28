<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * Pembentuk kode registrasi, id inquiry, dan label tanggal Indonesia.
 * Cermin dari src/utils/crypto.ts agar kode yang dibuat server konsisten dengan frontend.
 */
class IdentifierService
{
    /** @var list<string> */
    private const MONTHS_ID_INDEXED = [
        'Januari',
        'Februari',
        'Maret',
        'April',
        'Mei',
        'Juni',
        'Juli',
        'Agustus',
        'September',
        'Oktober',
        'November',
        'Desember',
    ];

    /**
     * Format: DMI-REG-{YYYYMM}-{REGCODE}-{4 digit}
     */
    public function makeRegistrationCode(string $regCode, ?CarbonInterface $now = null): string
    {
        $now ??= now();
        $ym = $now->format('Ym');
        $cleanCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $regCode) ?? '');
        $cleanCode = substr($cleanCode, 0, 6) ?: 'DM';
        $num = random_int(1000, 9999);

        return sprintf('DMI-REG-%s-%s-%d', $ym, $cleanCode, $num);
    }

    public function makeInquiryId(): string
    {
        return 'inq_'.strtolower(bin2hex(random_bytes(8)));
    }

    /**
     * @param  list<array<string, mixed>>  $units
     */
    public function makeCertificateId(string $regCode, ?int $year = null, int $sequence = 1): string
    {
        $code = strtoupper(preg_replace('/[^A-Z]/i', '', $regCode) ?? '');
        $code = str_pad(substr($code, 0, 2), 2, 'X');
        $seq = str_pad((string) max(1, $sequence), 4, '0', STR_PAD_LEFT);

        return sprintf('DMI-BNSP-%d-%s-%s', $year ?? (int) now()->year, $code, $seq);
    }

    /**
     * "2026-10-12" -> "12 Oktober 2026" (identik dengan formatIndonesianDate pada frontend).
     */
    public function formatIndonesianDate(?string $isoDate): string
    {
        if (! $isoDate || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($isoDate), $m)) {
            return (string) $isoDate;
        }

        $monthIdx = (int) $m[2] - 1;
        $day = (int) $m[3];

        if ($monthIdx < 0 || $monthIdx > 11 || $day < 1 || $day > 31) {
            return $isoDate;
        }

        return sprintf('%d %s %d', $day, self::MONTHS_ID_INDEXED[$monthIdx], (int) $m[1]);
    }

    /**
     * Masa berlaku sertifikat: +3 tahun seperti addYearsIso pada frontend.
     */
    public function addYearsIso(string $isoDate, int $years): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($isoDate), $m)) {
            return $isoDate;
        }

        return sprintf('%d-%s-%s', (int) $m[1] + $years, $m[2], $m[3]);
    }
}

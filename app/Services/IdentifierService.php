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

        // Sufiks acak 8 karakter (32^8 ~ 1,1 triliun) menggantikan 4 digit
        // berurutan yang hanya 9.000 kemungkinan per program/bulan. Kode lama
        // tetap sah dibaca, tetapi kode baru tidak bisa dienumerasi.
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $suffix = '';

        for ($i = 0; $i < 8; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return sprintf('DMI-REG-%s-%s-%s', $ym, $cleanCode, $suffix);
    }

    public function makeInquiryId(): string
    {
        return 'inq_'.strtolower(bin2hex(random_bytes(8)));
    }

    /**
     * Alfabet Crockford Base32: tanpa I, L, O, U agar tidak tertukar dengan
     * 1, 0 saat dibaca ulang dari lembar cetak.
     */
    private const CERT_SUFFIX_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const CERT_SUFFIX_LENGTH = 8;

    /**
     * Blok acak 8 karakter (32^8 = 1,1 triliun kemungkinan) supaya ID sertifikat
     * tidak bisa ditebak/di-enumerasi. Nomor urut 4 digit tetap dipertahankan
     * untuk keterbacaan admin, tetapi TIDAK lagi menjadi satu-satunya penghalang.
     */
    public function makeCertificateSuffix(int $length = self::CERT_SUFFIX_LENGTH): string
    {
        $max = strlen(self::CERT_SUFFIX_ALPHABET) - 1;
        $out = '';
        for ($i = 0; $i < max(1, $length); $i++) {
            $out .= self::CERT_SUFFIX_ALPHABET[random_int(0, $max)];
        }

        return $out;
    }

    /**
     * Pola ID yang diterima: format baru ber-sufiks acak, atau format lama
     * (tanpa sufiks) untuk sertifikat yang sudah telanjur dicetak.
     */
    public static function certificateIdPattern(): string
    {
        return '/^DMI-BNSP-\d{4}-[A-Z]{2}-\d{4}(?:-[0-9A-HJKMNP-TV-Z]{8})?$/';
    }

    /**
     * True bila ID memakai format lama tanpa blok acak — yaitu format yang
     * berurutan sehingga bisa dienumerasi.
     */
    public static function isLegacyCertificateId(string $certId): bool
    {
        // NFKC dulu (OPFOR103-01): bentuk unicode fullwidth / small hyphen
        // ter-fold MySQL saat lookup sehingga lolos sebagai ID lama, tapi
        // regex ASCII polos tak mengenalinya — gerbang legacy terlewati.
        $normalized = class_exists(\Normalizer::class)
            ? \Normalizer::normalize($certId, \Normalizer::FORM_KC)
            : $certId;

        return preg_match('/^DMI-BNSP-[0-9]{4}-[A-Z]{2}-[0-9]{4}$/', strtoupper(trim((string) $normalized))) === 1;
    }

    public function makeCertificateId(
        string $regCode,
        ?int $year = null,
        int $sequence = 1,
        ?string $suffix = null,
    ): string {
        $code = strtoupper(preg_replace('/[^A-Z]/i', '', $regCode) ?? '');
        $code = str_pad(substr($code, 0, 2), 2, 'X');
        $seq = str_pad((string) max(1, $sequence), 4, '0', STR_PAD_LEFT);

        return sprintf(
            'DMI-BNSP-%d-%s-%s-%s',
            $year ?? (int) now()->year,
            $code,
            $seq,
            $suffix ?? $this->makeCertificateSuffix(),
        );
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

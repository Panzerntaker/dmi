<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\ProgramBatch;
use App\Models\Registration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Resolusi metadata batch/template sertifikat serta pembuatan bundle arsip batch
 * (manifest JSON + CSV tersanitasi + README) di storage/app/private/exports/.
 */
class CertificateBundleService
{
    public function __construct(
        private readonly VerificationSecurityService $security,
    ) {}

    /**
     * Cegah spreadsheet formula injection saat CSV dibuka di Excel/Calc.
     */
    public function csvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        // wave-17 H3-03: BOM/VT/FF/NBSP/NUL sebelum formula juga bypass
        // — spreadsheet membuang prefix kontrol itu lalu mengeksekusi
        // sel = formula. Uji terhadap teks yang sudah dibersihkan.
        // wave-18 L3-DUGAAN-1: tambahkan zero-width/Unicode whitespace
        // (U+200B ZWSP, U+FEFF, U+0085 NEL, U+202E bidi) ke kelas prefix —
        // hardening murah untuk sel yang diawali karakter tak-tampak.
        if ($text !== '' && preg_match('/^(?:\x{FEFF}|\x{85}|\x{200B}|[\x00-\x20\x0B\x0C\xA0])*?[=+\-@|%]/u', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    /**
     * Lengkapi relasi batch_id, snapshot batch_label, registration_code, dan template_version.
     *
     * @return array{batch_id: ?int, batch_label: ?string, registration_code: ?string, template_version: string}
     */
    public function resolveIssueMetadata(
        ?int $batchId,
        ?string $batchLabel,
        ?string $registrationCode,
    ): array {
        $regCode = $registrationCode !== null ? strtoupper(trim($registrationCode)) : '';
        $reg = $regCode !== '' ? Registration::query()->whereKey($regCode)->first() : null;

        $batch = $batchId !== null && $batchId > 0
            ? ProgramBatch::query()->find($batchId)
            : null;

        if ($batch === null && $reg !== null) {
            $batch = ProgramBatch::query()
                ->where('program_id', $reg->program_id)
                ->where('label', $reg->batch_label)
                ->first();
        }

        $cleanLabel = trim((string) $batchLabel);
        if ($cleanLabel === '' && $batch !== null) {
            $cleanLabel = trim((string) $batch->label);
        }
        if ($cleanLabel === '' && $reg !== null) {
            $cleanLabel = trim((string) $reg->batch_label);
        }

        return [
            'batch_id' => $batch?->id,
            'batch_label' => $cleanLabel !== '' ? $cleanLabel : null,
            'registration_code' => $regCode !== '' ? $regCode : null,
            'template_version' => Certificate::CURRENT_TEMPLATE_VERSION,
        ];
    }

    /**
     * Bangun arsip ZIP privat di storage/app/private/exports/ berisi manifest.json, data.csv, dan README.txt.
     *
     * @param  Collection<int, Certificate>  $certificates
     * @return array{path: string, filename: string, relativePath: string}
     */
    public function buildZipBundle(
        Collection $certificates,
        string $batchFilter,
        string $searchQuery,
        string $exportedByUid,
    ): array {
        $disk = Storage::disk('local');
        $disk->makeDirectory('exports');

        $slug = $batchFilter !== '' && $batchFilter !== 'all'
            ? Str::slug(str_replace(['batch:', 'label:'], '', $batchFilter))
            : 'semua-batch';
        $slug = $slug !== '' ? substr($slug, 0, 40) : 'batch';

        $filename = sprintf(
            'bundle-sertifikat-%s-%s.zip',
            $slug,
            now()->format('Ymd-His')
        );
        $relativePath = 'exports/'.Str::uuid()->toString().'-'.$filename;
        $fullPath = $disk->path($relativePath);
        File::ensureDirectoryExists(dirname($fullPath));

        $records = $certificates->map(function (Certificate $c): array {
            $digest = $this->security->certificateDigestHex($c);

            return [
                'certId' => $c->cert_id,
                'holder' => $c->holder,
                'scheme' => $c->scheme,
                'unitGroup' => $c->unit_group,
                'issued' => $c->issued?->format('Y-m-d'),
                'issuedLabel' => $c->issued_label,
                'validLabel' => $c->valid_label,
                'assessor' => $c->assessor,
                'regBnsp' => $c->reg_bnsp,
                'tuk' => $c->tuk,
                'lsp' => $c->lsp,
                'batchId' => $c->batch_id,
                'batchLabel' => $c->batch_label,
                'registrationCode' => $c->registration_code,
                'templateVersion' => $c->template_version,
                'status' => $c->status,
                'digest' => $digest,
                'verifyUrl' => route('verifikasi', ['cert' => $c->cert_id]),
            ];
        })->values()->all();

        $manifest = [
            'institution' => (string) config('dmi.name', 'PT. Dharma Masagi Indonesia'),
            'exportedAt' => now()->toIso8601String(),
            'exportedByUid' => $exportedByUid,
            'filter' => [
                'batch' => $batchFilter !== '' ? $batchFilter : 'all',
                'q' => $searchQuery,
            ],
            'count' => count($records),
            'canonicalDigestFormula' => 'HMAC-SHA256(key=SHA256("dmi-cert-digest|APP_KEY"), data=v2|CERT_ID_UPPER|HOLDER|SCHEME|UNIT_GROUP|ISSUED_YYYY_MM_DD|VALID_LABEL|REG_BNSP|STATUS)',
            'digestVerification' => 'Digest bersifat keyed dan hanya boleh dibandingkan dengan nilai yang diberikan server; jangan hitung ulang dari payload SHA-256 terbuka.',
            'certificates' => $records,
        ];

        $zip = new ZipArchive;
        if ($zip->open($fullPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Gagal membuat arsip ZIP bundle sertifikat.');
        }

        $zip->addFromString(
            'manifest.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"
        );
        $zip->addFromString('data.csv', $this->buildCsv($records));
        $zip->addFromString('README.txt', $this->buildReadme($manifest));
        $zip->close();

        return [
            'path' => $fullPath,
            'filename' => $filename,
            'relativePath' => $relativePath,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function buildCsv(array $records): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'ID Sertifikat',
            'Nama Pemegang',
            'Skema Kompetensi',
            'Grup Unit',
            'Tanggal Terbit',
            'Berlaku Hingga',
            'Asesor',
            'No. Reg. BNSP',
            'Batch',
            'Batch ID',
            'Kode Pendaftaran',
            'Versi Template',
            'Status',
            'HMAC-SHA256 Digest',
            'Tautan Verifikasi',
        ]);

        foreach ($records as $row) {
            fputcsv($handle, array_map($this->csvCell(...), [
                $row['certId'],
                $row['holder'],
                $row['scheme'],
                $row['unitGroup'],
                $row['issuedLabel'] ?: $row['issued'],
                $row['validLabel'],
                $row['assessor'],
                $row['regBnsp'],
                $row['batchLabel'] ?? '—',
                $row['batchId'] ?? '—',
                $row['registrationCode'] ?? '—',
                $row['templateVersion'] ?? '—',
                $row['status'],
                $row['digest'],
                $row['verifyUrl'],
            ]));
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function buildReadme(array $manifest): string
    {
        $lines = [
            'ARSIP BUNDLE SERTIFIKAT — PT DHARMA MASAGI INDONESIA',
            '====================================================',
            'Waktu Ekspor     : '.$manifest['exportedAt'],
            'Total Sertifikat : '.$manifest['count'],
            'Filter Batch     : '.$manifest['filter']['batch'],
            '',
            'ISI ARSIP:',
            '1. manifest.json : Metadata lengkap seluruh sertifikat + templateVersion + digest HMAC-SHA256 v2.',
            '2. data.csv      : Tabel ringkasan sertifikat (UTF-8 BOM, aman untuk Excel/LibreOffice).',
            '3. README.txt    : Panduan verifikasi integritas dokumen.',
            '',
            'CARA VERIFIKASI INTEGRITAS (HMAC-SHA256 v2):',
            '- Digest adalah HMAC-SHA256 atas payload v2 yang memakai kunci turunan APP_KEY server.',
            '  Payload: v2|CERT_ID(HURUF BESAR)|HOLDER|SCHEME|UNIT_GROUP|ISSUED_YYYY_MM_DD|VALID_LABEL|REG_BNSP|STATUS',
            '- Bandingkan digest pada manifest/data.csv dengan nilai dari server atau tautan `verifyUrl`; jangan menghitung ulang SHA-256 terbuka karena hasilnya tidak akan sama dan payload terbuka tidak dipakai.',
            '- Pemeriksaan publik tanpa login juga tersedia melalui tautan `verifyUrl` per sertifikat.',
            '- Perubahan versi template tampilan (templateVersion) tidak mengubah hash kanonik isi sertifikat.',
            '',
            'PERINGATAN PRIVASI (UU PDP):',
            'Arsip ini berisi nama lengkap pemegang sertifikat dan nomor registrasi asesor. Simpan secara internal.',
        ];

        return implode("\r\n", $lines)."\r\n";
    }
}

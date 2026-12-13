<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\ProgramBatch;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Resolusi metadata batch/template sertifikat serta pembuatan bundle arsip batch
 * (manifest JSON + CSV tersanitasi + README) di storage/app/private/exports/.
 */
class CertificateBundleService
{
    public const MAX_EXPORT_ROWS = 5000;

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
        // W33-SEC-01: LRM/RLM/U+2060/soft-hyphen + seluruh rentang bidi
        // U+202A..U+202E ikut prefix (sebelumnya klaim komentar > regex).
        // W34-SEC-02: sel diawali pemisah ';'/',' lalu formula juga wajib
        // prefix — locale pemisah ';' membelah sel menjadi sel kedua.
        // W35-SEC-02: pemisah ';'/',' di tengah sel lalu formula (x;=cmd) juga
        // wajib prefix untuk parser tanpa quoting; fputcsv meng-quote field
        // berdelimiter sehingga ini murni defense-depth tanpa mengubah CSV sah.
        // W36-SEC-02: kontrol C1 U+0080..U+009F di depan + TAB/CR/LF mid-sel
        // sebelum formula ikut pola W35 (parser TSV/mentah tanpa quoting).
        if ($text !== '' && preg_match('/^(?:["][^;,]*|\x{FEFF}|\x{85}|[\x{80}-\x{9F}]|\x{200B}|\x{00AD}|\x{200C}|\x{200D}|\x{200E}|\x{200F}|\x{2060}|\x{205F}|\x{1680}|\x{180E}|[;,][\x00-\x20\x0B\x0C\xA0\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{3000}\x{202A}-\x{202E}\x{00AD}\x{200B}\x{200E}\x{200F}\x{2060}\x{FEFF}\x{85}\x{205F}\x{1680}\x{180E}]*|[^;,]*[;,][^;,]*|[^;,]*[\t\r\n][^;,]*|[\x00-\x20\x0B\x0C\xA0\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{3000}\x{202A}-\x{202E}\x{00AD}\x{200C}\x{200D}\x{200E}\x{200F}\x{180E}])*?[=+\-@|%;,]/u', $text) === 1) {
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
     * wave-19 L3-3b: terima query dan STREAMING lewat lazy() — tidak ada
     * get() penuh ke memori. Urutan dipertahankan dari builder pemanggil;
     * lazy() menuntut kunci unik stabil sehingga ditambah
     * orderByDesc('cert_id') bila pemanggil belum mengurut cert_id.
     * Format output tidak berubah (manifest/data.csv/README identik).
     *
     * @param  Builder<Certificate>|Collection<int, Certificate>|iterable<Certificate>  $certificates  query siap-urut atau koleksi (kompat)
     * @return array{path: string, filename: string, relativePath: string, count: int}
     */
    public function buildZipBundle(
        Builder|Collection|iterable $certificates,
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

        // Batas aman agar ekspor sinkron tidak terpotong timeout PHP-FPM 30 dtk.
        if ($certificates instanceof Builder) {
            if ((clone $certificates)->limit(self::MAX_EXPORT_ROWS + 1)->count() > self::MAX_EXPORT_ROWS) {
                throw ValidationException::withMessages([
                    'batch' => 'Jumlah sertifikat melebihi batas ekspor langsung (' . self::MAX_EXPORT_ROWS . ' baris). Persempit filter batch atau pencarian.',
                ]);
            }
        }

        // Normalisasi ke iterable lazy: Builder -> lazy() (chunked id,
        // urutan pemanggil dipertahankan + cert_id penstabil); Collection/
        // iterable -> apa adanya (kompat pemanggil lama/test).
        $source = $certificates instanceof Builder
            ? $certificates->lazy()
            : $certificates;

        $toRecord = fn (Certificate $c): array => [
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
            'digest' => $this->security->certificateDigestHex($c),
            'verifyUrl' => route('verifikasi', ['cert' => $c->cert_id]),
        ];

        // Satu lintasan lazy: hitung + tulis file perantara (manifest
        // butuh count sebelum body; body ditulis streaming ke disk
        // lewat php://temp handle dalam buildCsv — di sini certs
        // ditampung sebagai record kecil (tanpa model) hanya bila
        // sumbernya Collection kecil; untuk Builder sumbernya lazy
        // sehingga record tetap dibangun satu-per-satu dan dibuang
        // setelah ditulis sebagai fragmen JSON/CSV di bawah.
        $count = 0;
        // File temp sungguhan + ZipArchive::addFile: isi bundle tidak pernah
        // dimuat utuh ke memori (addFromString lama membatalkan lazy()).
        $csvPath = (string) tempnam(sys_get_temp_dir(), 'dmi-bundle-csv-');
        $fragPath = (string) tempnam(sys_get_temp_dir(), 'dmi-bundle-frag-');
        $manifestPath = (string) tempnam(sys_get_temp_dir(), 'dmi-bundle-manifest-');
        $csvHandle = fopen($csvPath, 'r+');
        $manifestHandle = fopen($fragPath, 'r+');
        try {
            fwrite($csvHandle, "\xEF\xBB\xBF");
            $this->writeCsvHeader($csvHandle);
            foreach ($source as $cert) {
                if ($count >= self::MAX_EXPORT_ROWS) {
                    throw ValidationException::withMessages([
                        'batch' => 'Jumlah sertifikat melebihi batas ekspor langsung (' . self::MAX_EXPORT_ROWS . ' baris). Persempit filter batch atau pencarian.',
                    ]);
                }
                $row = $toRecord($cert);
                $count++;
                if ($count === 1) {
                    fwrite($manifestHandle, "[\n");
                } else {
                    fwrite($manifestHandle, ",\n");
                }
                fwrite($manifestHandle, json_encode($row, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->writeCsvRow($csvHandle, $row);
            }
            if ($count === 0) {
                fwrite($manifestHandle, "[\n]\n");
            } else {
                fwrite($manifestHandle, "\n]\n");
            }
            rewind($manifestHandle);
            rewind($csvHandle);

        $manifestHead = [
            'institution' => (string) config('dmi.name', 'PT. Dharma Masagi Indonesia'),
            'exportedAt' => now()->toIso8601String(),
            'exportedByUid' => $exportedByUid,
            'filter' => [
                'batch' => $batchFilter !== '' ? $batchFilter : 'all',
                'q' => $searchQuery,
            ],
            'count' => $count,
            'canonicalDigestFormula' => 'HMAC-SHA256(key=SHA256("dmi-cert-digest|APP_KEY"), data=v2|CERT_ID_UPPER|HOLDER|SCHEME|UNIT_GROUP|ISSUED_YYYY_MM_DD|VALID_LABEL|REG_BNSP|STATUS)',
            'digestVerification' => 'Digest bersifat keyed dan hanya boleh dibandingkan dengan nilai yang diberikan server; jangan hitung ulang dari payload SHA-256 terbuka.',
        ];

        $zip = new ZipArchive;
        if ($zip->open($fullPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Gagal membuat arsip ZIP bundle sertifikat.');
        }

        // manifest.json utuh ditulis ke file temp lalu addFile — head +
        // fragmen certificates stream copy, tanpa memuat isi ke memori.
        $manifestJson = json_encode($manifestHead, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $manifestJson = substr($manifestJson, 0, -2).",\n  \"certificates\": ";
        $mh = fopen($manifestPath, 'w');
        fwrite($mh, $manifestJson);
        stream_copy_to_stream($manifestHandle, $mh);
        fwrite($mh, "\n}\n");
        fclose($mh);
        $mh = null;
        fclose($manifestHandle);
        $manifestHandle = null;
        fflush($csvHandle);
        fclose($csvHandle);
        $csvHandle = null;

        $zip->addFile($manifestPath, 'manifest.json');
        $zip->addFile($csvPath, 'data.csv');
        $zip->addFromString('README.txt', $this->buildReadme($manifestHead + ['count' => $count]));
        $zip->close();

        return [
            'path' => $fullPath,
            'filename' => $filename,
            'relativePath' => $relativePath,
            'count' => $count,
        ];
        } catch (\Throwable $e) {
            if (is_file($fullPath)) {
                @unlink($fullPath);
            }
            throw $e;
        } finally {
            if (isset($mh) && is_resource($mh)) {
                fclose($mh);
            }
            if (isset($csvHandle) && is_resource($csvHandle)) {
                fclose($csvHandle);
            }
            if (isset($manifestHandle) && is_resource($manifestHandle)) {
                fclose($manifestHandle);
            }
            foreach ([$csvPath, $fragPath, $manifestPath] as $tmp) {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
    }

    /** @param  resource  $handle */
    private function writeCsvHeader($handle): void
    {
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
    }

    /** @param  resource  $handle @param  array<string, mixed>  $row */
    private function writeCsvRow($handle, array $row): void
    {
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

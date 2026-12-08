<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Validasi dan penyimpanan logo mitra dari berkas upload maupun Data URL hasil
 * kompresi kanvas klien. File fisik disimpan di `storage/app/public/partners/`
 * dan dilayani lewat symlink `public/storage` (jalankan `php artisan storage:link`
 * sekali per server).
 *
 * Kenapa tidak di `public/images/...` seperti sebelumnya: direktori itu milik
 * root saat deploy, sehingga FPM (www-data) gagal menulis dan setiap upload
 * berakhir dengan `file_put_contents(): Failed to open stream`. Selain itu
 * `public/` ikut di-rsync tanpa pengecualian, jadi logo yang diunggah peserta
 * akan terhapus pada deploy berikutnya.
 */
class PartnerLogoStorageService
{
    public const MAX_BYTES = 2 * 1024 * 1024; // 2 MB

    public const PUBLIC_PREFIX = '/storage/partners/';

    /**
     * @param  array{logoUrl?: ?string, name?: ?string}  $input
     */
    public function resolveLogoUrl(?UploadedFile $file, array $input): ?string
    {
        $slug = Str::slug((string) ($input['name'] ?? 'mitra')) ?: 'mitra';

        if ($file !== null && $file->isValid()) {
            return $this->storeUploadedFile($file, $slug);
        }

        $raw = trim((string) ($input['logoUrl'] ?? ''));
        if ($raw === '') {
            return null;
        }

        if (str_starts_with($raw, 'data:image/')) {
            return $this->storeDataUrl($raw, $slug);
        }

        if (preg_match('/^(https?:\/\/|\/images\/)/i', $raw) === 1 && strlen($raw) <= 500) {
            return $raw;
        }

        throw ValidationException::withMessages([
            'logoUrl' => 'Logo harus berupa berkas PNG/JPG/WebP/SVG maksimal 2 MB atau URL gambar yang valid.',
        ]);
    }

    public function deleteManagedLogo(?string $logoUrl): void
    {
        if ($logoUrl === null || ! str_starts_with($logoUrl, self::PUBLIC_PREFIX)) {
            return;
        }

        $filename = basename($logoUrl);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return;
        }

        $fullPath = $this->storageDir().DIRECTORY_SEPARATOR.$filename;
        if (File::exists($fullPath)) {
            File::delete($fullPath);
        }
    }

    private function storeUploadedFile(UploadedFile $file, string $slug): string
    {
        $mime = strtolower((string) $file->getMimeType());
        $ext = strtolower($file->getClientOriginalExtension());

        if ((int) $file->getSize() <= 0) {
            throw ValidationException::withMessages(['logoFile' => 'Berkas logo kosong. Pilih gambar lain.']);
        }

        if ((int) $file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['logoFile' => 'Ukuran logo maksimal 2 MB.']);
        }

        $extMap = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            'image/svg' => 'svg',
        ];

        $resolvedExt = $extMap[$mime] ?? (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg'], true) ? ($ext === 'jpeg' ? 'jpg' : $ext) : null);
        if ($resolvedExt === null) {
            throw ValidationException::withMessages(['logoFile' => 'Format logo harus PNG, JPG, WebP, atau SVG.']);
        }

        $binary = (string) File::get($file->getRealPath());

        return $this->writeSafeBinary($binary, $resolvedExt, $slug, 'logoFile');
    }

    private function storeDataUrl(string $dataUrl, string $slug): string
    {
        if (preg_match('/^data:image\/(png|jpeg|jpg|webp|svg\+xml);base64,([A-Za-z0-9+\/=\r\n]+)$/i', $dataUrl, $m) !== 1) {
            throw ValidationException::withMessages([
                'logoUrl' => 'Format logo data URL tidak valid (gunakan PNG, JPG, WebP, atau SVG).',
            ]);
        }

        $subType = strtolower($m[1]);
        $ext = match ($subType) {
            'jpeg', 'jpg' => 'jpg',
            'svg+xml' => 'svg',
            default => $subType,
        };

        $binary = base64_decode(preg_replace('/\s+/', '', $m[2]) ?? '', true);
        if ($binary === false || $binary === '') {
            throw ValidationException::withMessages(['logoUrl' => 'Berkas logo tidak dapat didekode.']);
        }

        if (strlen($binary) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['logoUrl' => 'Ukuran logo maksimal 2 MB.']);
        }

        return $this->writeSafeBinary($binary, $ext, $slug, 'logoUrl');
    }

    private function writeSafeBinary(string $binary, string $ext, string $slug, string $errorKey): string
    {
        if ($ext === 'svg') {
            if (! $this->isSafeSvg($binary)) {
                throw ValidationException::withMessages([
                    $errorKey => 'Berkas SVG ditolak karena mengandung elemen aktif yang tidak aman.',
                ]);
            }
        } elseif (! $this->matchesRasterSignature($binary, $ext)) {
            throw ValidationException::withMessages([
                $errorKey => 'Isi berkas gambar tidak cocok dengan format '.$ext.'.',
            ]);
        }

        $dir = $this->storageDir();
        File::ensureDirectoryExists($dir);

        $filename = Str::limit($slug, 36, '').'-'.strtolower(Str::random(8)).'.'.$ext;
        File::put($dir.DIRECTORY_SEPARATOR.$filename, $binary);

        return self::PUBLIC_PREFIX.$filename;
    }

    /**
     * Direktori fisik logo yang diunggah. Berada di bawah storage/ supaya
     * www-data selalu pemiliknya dan isinya tidak tersentuh rsync deploy.
     */
    private function storageDir(): string
    {
        return storage_path('app/public/partners');
    }

    private function matchesRasterSignature(string $binary, string $ext): bool
    {
        return match ($ext) {
            'png' => str_starts_with($binary, "\x89PNG\r\n\x1a\n"),
            'jpg' => str_starts_with($binary, "\xFF\xD8\xFF"),
            'webp' => strlen($binary) >= 12 && substr($binary, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP',
            default => false,
        };
    }

    private function isSafeSvg(string $svg): bool
    {
        if (stripos($svg, '<svg') === false) {
            return false;
        }

        // Normalisasi sebelum diperiksa: buang komentar dan decode entitas
        // (termasuk double-encode seperti &amp;#115;). Tanpa langkah ini,
        // "java&#115;cript:" lolos pemeriksaan literal tapi tetap dieksekusi
        // peramban setelah entitas didekode.
        $normalized = (string) preg_replace('/<!--.*?-->/s', '', $svg);
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($normalized, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $normalized) {
                break;
            }
            $normalized = $decoded;
        }

        // Elemen aktif dan elemen yang bisa menyetel atribut/event handler.
        if (preg_match('/<\s*(script|foreignObject|iframe|object|embed|a|animate|animateTransform|animateMotion|set|handler|discard)\b/i', $normalized) === 1) {
            return false;
        }

        // Atribut event (on*) apa pun.
        if (preg_match('/\son[a-z]+\s*=/i', $normalized) === 1) {
            return false;
        }

        // Referensi URL hanya boleh fragmen internal (#id) — mis. <use xlink:href="#ikon">
        // untuk gradien/simbol. Nilai diekstrak eksplisit supaya tidak bisa
        // dilewati dengan trik tanda kutip/backtracking regex.
        if (preg_match_all('/\b(?:xlink:href|href|src)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $normalized, $refs, PREG_SET_ORDER) > 0) {
            foreach ($refs as $ref) {
                $value = $this->firstGroup($ref);
                if ($value === '' || $value[0] !== '#') {
                    return false;
                }
            }
        }

        if (preg_match('/(javascript|vbscript|data)\s*:/i', $normalized) === 1) {
            return false;
        }

        // url(...) hanya boleh url(#id) (gradien/clipPath).
        if (preg_match_all('/url\s*\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)]*))\s*\)/i', $normalized, $urls, PREG_SET_ORDER) > 0) {
            foreach ($urls as $url) {
                $value = $this->firstGroup($url);
                if ($value === '' || $value[0] !== '#') {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Ambil grup tangkapan pertama yang terisi dari hasil preg_match_all.
     * Grup yang tidak ikut serta bisa tidak ada (bukan string kosong).
     *
     * @param  array<int, string>  $match
     */
    private function firstGroup(array $match): string
    {
        foreach ([1, 2, 3] as $index) {
            if (isset($match[$index]) && $match[$index] !== '') {
                return trim($match[$index]);
            }
        }

        return '';
    }
}

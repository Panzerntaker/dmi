<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Validasi dan penyimpanan logo mitra dari berkas upload maupun Data URL hasil
 * kompresi kanvas klien. File fisik disimpan di `public/images/partners/uploaded/`
 * agar URL tetap ringkas (<= 500 char) dan langsung dilayani Nginx.
 */
class PartnerLogoStorageService
{
    public const MAX_BYTES = 2 * 1024 * 1024; // 2 MB

    public const PUBLIC_PREFIX = '/images/partners/uploaded/';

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

        $fullPath = public_path('images/partners/uploaded/'.$filename);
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

        $dir = public_path('images/partners/uploaded');
        File::ensureDirectoryExists($dir);

        $filename = Str::limit($slug, 36, '').'-'.strtolower(Str::random(8)).'.'.$ext;
        File::put($dir.DIRECTORY_SEPARATOR.$filename, $binary);

        return self::PUBLIC_PREFIX.$filename;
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

        if (preg_match('/<(script|foreignObject|iframe|object|embed)\b/i', $svg) === 1) {
            return false;
        }

        if (preg_match('/\son[a-z]+\s*=/i', $svg) === 1) {
            return false;
        }

        if (preg_match('/javascript\s*:/i', $svg) === 1) {
            return false;
        }

        return true;
    }
}

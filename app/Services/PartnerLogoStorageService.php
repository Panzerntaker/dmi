<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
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

        // Passthrough hanya path lokal terkelola; URL eksternal wajib upload/data-URL agar selalu lewat writeSafeBinary.
        if (preg_match('/^\/(?:images|storage)\//i', $raw) === 1 && strlen($raw) <= 500) {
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

        Storage::disk('public')->delete('partners/'.$filename);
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
        // Gerbang dimensi raster (OPFOR104-07): tolak gambar raksasa yang
        // lolos batas-byte tetapi meledak saat didekode klien/server.
        if (in_array($ext, ['png', 'jpg', 'webp'], true)) {
            $imgSize = @getimagesizefromstring($binary);
            if ($imgSize !== false) {
                [$imgW, $imgH] = $imgSize;
                if ($imgW > 4096 || $imgH > 4096 || ($imgW * $imgH) > 16_000_000) {
                    throw ValidationException::withMessages([$errorKey => 'Dimensi logo terlalu besar (maksimal 4096px per sisi).']);
                }
            }
        }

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
        } else {
            $binary = $this->stripRasterTrailer($this->reencodeRaster($binary, $ext), $ext);
        }

        File::ensureDirectoryExists(Storage::disk('public')->path('partners'));

        $filename = Str::limit($slug, 36, '').'-'.strtolower(Str::random(8)).'.'.$ext;
        // TODO100 #86 (wave-11): lewat disk `public` agar lolos Storage::fake di test;
        // root disk yang sama dengan path fisik lama (storage/app/public) di produksi.
        Storage::disk('public')->put('partners/'.$filename, $binary);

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

    // Re-encode via GD bila ada: buang trailing payload polyglot. Tanpa GD, binary asli (gate signature+getimagesize di atas tetap berlaku).
    private function reencodeRaster(string $binary, string $ext): string
    {
        if (! function_exists('imagecreatefromstring')) {
            return $binary;
        }
        $img = @imagecreatefromstring($binary);
        if ($img === false) {
            return $binary;
        }
        ob_start();
        $ok = match ($ext) {
            'png' => imagepng($img),
            'jpg' => imagejpeg($img, null, 90),
            'webp' => function_exists('imagewebp') && imagewebp($img),
            default => false,
        };
        $out = ob_get_clean();
        imagedestroy($img);

        return $ok !== false && is_string($out) && $out !== '' ? $out : $binary;
    }

    // Tanpa GD, binary asli tetap bisa membawa trailer polyglot setelah
    // akhir format (W38 proof). Potong di akhir struktur formatnya.
    private function stripRasterTrailer(string $binary, string $ext): string
    {
        if ($ext === 'png' && str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            $off = 8;
            $len = strlen($binary);
            while ($off + 8 <= $len) {
                $chunkLen = unpack('N', substr($binary, $off, 4))[1];
                $type = substr($binary, $off + 4, 4);
                $off += 12 + $chunkLen;
                if ($type === 'IEND') {
                    return substr($binary, 0, min($off, $len));
                }
            }
        } elseif ($ext === 'jpg') {
            $pos = strrpos($binary, "\xFF\xD9");
            if ($pos !== false) {
                return substr($binary, 0, $pos + 2);
            }
        } elseif ($ext === 'webp' && strlen($binary) >= 12 && substr($binary, 0, 4) === 'RIFF') {
            $size = unpack('V', substr($binary, 4, 4))[1] + 8;
            if ($size > 0 && $size < strlen($binary)) {
                return substr($binary, 0, $size);
            }
        }

        return $binary;
    }

    private function matchesRasterSignature(string $binary, string $ext): bool
    {
        // wave-18 L4: prefix saja tidak cukup. Validasi HARUS membuktikan
        // dekode penuh berhasil (getimagesizefromstring parse header
        // menyeluruh untuk JPEG/PNG) — payload script yang ditempel
        // setelah signature-only PNG / di dalam JPEG tetap bisa lolos
        // prefix check. getimagesize gagal = tolak. Catatan: ini bukan
        // sanitizer polyglot sempurna untuk JPEG valid+trailing junk,
        // tetapi menutup kelas signature-only dan truncated payloads;
        // eksekusi tetap ditahan nosniff+CSP sandbox di nginx.
        if (@getimagesizefromstring($binary) === false) {
            return false;
        }

        return match ($ext) {
            'png' => str_starts_with($binary, "\x89PNG\r\n\x1a\n"),
            'jpg' => str_starts_with($binary, "\xFF\xD8\xFF"),
            'webp' => strlen($binary) >= 12 && substr($binary, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP',
            default => false,
        };
    }

    /**
     * Elemen SVG yang diizinkan untuk logo (allowlist). Di luar daftar ini
     * DITOLAK, termasuk bentuk berprefix (`svg:script`, `x:foreignObject`)
     * dan elemen namespace lain (MathML `math`/`mtext`, HTML) — akar bypass
     * blokir-regex lama di OPFOR84-01/02. `style` diizinkan hanya bila CSS-nya
     * lolos pemeriksaan {@see svgStyleIsSafe()}; `image`/`use` hanya boleh
     * mereferensikan fragmen internal (`#id`).
     */
    private const SVG_ALLOWED_ELEMENTS = [
        'svg', 'defs', 'g', 'switch', 'symbol', 'use', 'image',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath', 'title', 'desc',
        'lineargradient', 'radialgradient', 'stop', 'pattern',
        'clippath', 'mask', 'marker',
        'filter', 'fegaussianblur', 'fecolormatrix', 'feoffset', 'feblend',
        'fecomposite', 'feflood', 'feimage', 'femerge', 'femergenode',
        'fetile', 'feturbulence', 'fedisplacementmap',
        'style',
    ];

    /**
     * Allowlist SVG yang diizinkan (nama lokal huruf-kecil; `viewBox` cocok
     * sebagai `viewbox`). Atribut event `on*`, `src`, `formaction`, dan
     * atribut berprefix selain `xlink:href/title` & `xml:space/lang`
     * otomatis tertolak karena tidak ada di daftar ini. `data-*` dan
     * `aria-*` diizinkan sebagai atribut inert.
     */
    private const SVG_ALLOWED_ATTRIBUTES = [
        'id', 'class', 'style', 'transform', 'transform-origin', 'opacity',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width',
        'stroke-opacity', 'stroke-linecap', 'stroke-linejoin',
        'stroke-dasharray', 'stroke-dashoffset', 'stroke-miterlimit',
        'color', 'visibility', 'display', 'clip-path', 'clip-rule', 'mask',
        'filter', 'marker', 'marker-start', 'marker-mid', 'marker-end',
        'overflow', 'shape-rendering', 'text-rendering', 'image-rendering',
        'color-interpolation', 'color-interpolation-filters',
        'color-rendering', 'vector-effect', 'paint-order',
        'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry',
        'width', 'height', 'viewbox', 'preserveaspectratio', 'points', 'd',
        'pathlength',
        'dx', 'dy', 'rotate', 'textlength', 'lengthadjust', 'font-family',
        'font-size', 'font-weight', 'font-style', 'font-stretch',
        'letter-spacing', 'word-spacing', 'text-anchor',
        'dominant-baseline', 'alignment-baseline', 'baseline-shift',
        'text-decoration', 'text-transform', 'writing-mode', 'direction',
        'unicode-bidi',
        'gradientunits', 'gradienttransform', 'spreadmethod', 'fx', 'fy', 'fr',
        'patternunits', 'patterntransform', 'patterncontentunits',
        'offset', 'stop-color', 'stop-opacity', 'flood-color', 'flood-opacity',
        'stddeviation', 'basefrequency', 'numoctaves', 'seed', 'stitchtiles',
        'xchannelselector', 'ychannelselector', 'in', 'in2', 'operator',
        'result', 'mode', 'values', 'type', 'tablevalues', 'slope',
        'intercept', 'amplitude', 'exponent', 'kernelmatrix', 'divisor',
        'bias', 'order', 'k1', 'k2', 'k3', 'k4', 'radius', 'edgemode',
        'surfacescale', 'diffuseconstant', 'limitingcoefficient',
        'lighting-color', 'kernelunitlength', 'preservealpha',
        'href', 'refx', 'refy', 'orient', 'markerunits', 'markerwidth',
        'markerheight', 'side', 'method', 'spacing', 'startoffset',
        'clippathunits', 'maskunits', 'maskcontentunits', 'filterunits',
        'primitiveunits',
        'version', 'name', 'lang', 'tabindex', 'focusable',
    ];

    /** Namespace yang boleh memuat elemen logo: tak-dinamespacekan atau SVG. */
    private const SVG_ALLOWED_NAMESPACES = ['', 'http://www.w3.org/2000/svg'];

    private function isSafeSvg(string $svg): bool
    {
        // Gagal tertutup untuk BOM/encoding bukan UTF-8: gerbang lama hanya
        // "kebetulan menolak" UTF-16/32 lewat pencarian byte `<svg`.
        if ($svg === '' || preg_match('//u', $svg) !== 1 || str_contains($svg, "\0")
            || str_starts_with($svg, "\xEF\xBB\xBF")
            || str_starts_with($svg, "\xFF\xFE")
            || str_starts_with($svg, "\xFE\xFF")) {
            return false;
        }

        // DOCTYPE membawa ENTITY kustom (rute @import OPFOR84-03) dan DTD
        // eksternal; logo tidak membutuhkannya. Processing instruction
        // selain deklarasi `<?xml` di awal juga ditolak.
        if (preg_match('/<!DOCTYPE/i', $svg) === 1 || preg_match('/<!ENTITY/i', $svg) === 1) {
            return false;
        }
        $probe = preg_replace('/^\s*<\?xml[^?]*\?>/', '', $svg, 1) ?? $svg;
        if (str_contains($probe, '<?')) {
            return false;
        }

        if (! class_exists(\DOMDocument::class)) {
            return false;
        }

        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return false;
        }

        $root = $document->documentElement;
        if (! $root instanceof \DOMElement
            || strtolower($root->localName ?: $root->nodeName) !== 'svg'
            || ! in_array($root->namespaceURI ?? '', self::SVG_ALLOWED_NAMESPACES, true)) {
            return false;
        }

        $nodeCount = 0;

        return $this->svgNodeIsSafe($root, $nodeCount, 0);
    }

    private function svgNodeIsSafe(\DOMNode $node, int &$nodeCount, int $depth): bool
    {
        if (++$nodeCount > 10000 || $depth > 64) {
            return false;
        }

        if ($node instanceof \DOMElement) {
            $local = strtolower($node->localName ?: $node->nodeName);

            // Elemen berprefix hanya sah bila prefix terikat ke namespace SVG
            // (mis. `svg:rect`); elemen MathML/HTML/linked asing tertolak di
            // sini walau nama lokalnya kebetulan sama dengan yang diizinkan.
            if (! in_array($node->namespaceURI ?? '', self::SVG_ALLOWED_NAMESPACES, true)
                || ! in_array($local, self::SVG_ALLOWED_ELEMENTS, true)) {
                return false;
            }

            foreach ($node->attributes as $attribute) {
                if (! $this->svgAttributeIsSafe($attribute)) {
                    return false;
                }
            }

            // OPFOR124-02: isi <style> HARUS dicek sebagai satu teks utuh.
            // Pengecekan per-DOMText membiarkan split lewat komentar/CDATA/
            // sub-elemen bergabung kembali di textContent browser menjadi
            // @import/url(...) yang lolos. Gabung semua teks keturunan.
            if ($local === 'style') {
                $css = '';
                foreach ($node->childNodes as $child) {
                    if ($child instanceof \DOMText || $child instanceof \DOMCdataSection) {
                        $css .= $child->nodeValue ?? '';
                    } elseif (! $child instanceof \DOMComment) {
                        return false;
                    }
                }
                if (! $this->svgStyleIsSafe($css)) {
                    return false;
                }
            }

            foreach ($node->childNodes as $child) {
                if (! $this->svgNodeIsSafe($child, $nodeCount, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof \DOMText) {
            $parentLocal = $node->parentNode instanceof \DOMElement
                ? strtolower($node->parentNode->localName ?: $node->parentNode->nodeName)
                : '';

            if ($parentLocal === 'style') {
                // Sudah dicek utuh di tingkat elemen <style> (OPFOR124-02);
                // node teks individual di sini hanya perlu sah secara bentuk.
                return true;
            }

            // Teks hanya di wadah teks yang diizinkan; di tempat lain hanya
            // whitespace (indentasi markup) yang sah.
            if (in_array($parentLocal, ['title', 'desc', 'text', 'tspan', 'textpath'], true)) {
                return true;
            }

            return trim($node->nodeValue ?? '') === '';
        }

        // Komentar XML inert (struktur sudah diparse DOM, tak bisa menyembunyikan
        // elemen). Node lain (DOCTYPE di dalam dokumen, dsb.) ditolak.
        return $node instanceof \DOMComment;
    }

    private function svgAttributeIsSafe(\DOMAttr $attribute): bool
    {
        $qualified = $attribute->nodeName;
        $value = $attribute->nodeValue ?? '';

        // Deklarasi namespace (`xmlns`, `xmlns:xlink`, ...) inert.
        if ($qualified === 'xmlns' || str_starts_with($qualified, 'xmlns:')) {
            return true;
        }

        $prefix = $attribute->prefix ?? '';
        $local = strtolower($attribute->localName ?: $qualified);

        if ($prefix === 'xlink') {
            if (! in_array($local, ['href', 'title'], true)) {
                return false;
            }
        } elseif ($prefix === 'xml') {
            // TODO100 #50 (OPFOR104-02): xml:base sengaja TIDAK diizinkan.
            // Atribut ini mengubah basis resolusi semua URL relatif di
            // dokumen, termasuk fragmen yang lolos cek internal.
            if (! in_array($local, ['space', 'lang'], true)) {
                return false;
            }
        } elseif ($prefix !== '') {
            // Atribut berprefix lain (`x:onload`, `svg:onload`, namespace
            // asing) tidak pernah dibutuhkan logo dan tertolak.
            return false;
        } elseif (! in_array($local, self::SVG_ALLOWED_ATTRIBUTES, true)
            && ! str_starts_with($local, 'data-')
            && ! str_starts_with($local, 'aria-')) {
            return false;
        }

        if (preg_match('/^\s*(?:javascript|vbscript|data|blob|file)\s*:/i', $value) === 1
            || preg_match('/(?:javascript|vbscript)\s*:/i', $value) === 1) {
            return false;
        }

        // Referensi hanya boleh fragmen internal (`#id`): <use>, gradien,
        // clipPath. href eksternal/data: ditolak (perilaku lama dipertahankan).
        if ($local === 'href' && preg_match('/^#[\w.\-:]+$/', trim($value)) !== 1) {
            return false;
        }

        // OPFOR124-01: presentation-attribute (fill/stroke/clip-path/...) juga
        // nilai CSS — escape `u\72l(...)` harus didekode sebelum cek url(),
        // sama seperti atribut style=. Tanpa ini fill="u\72l(http://...) lolos
        // regex mentah tetapi browser menerimanya sebagai url() eksternal.
        $decodedValue = $this->decodeCssEscapes($value);

        if (! $this->svgUrlsAreInternal($decodedValue)) {
            return false;
        }

        return $local !== 'style' || $this->svgStyleIsSafe($value);
    }

    /**
     * Decode CSS escape sequences (OPFOR104-01): `\72` -> `r`, `\(` -> `(`.
     * Browser menerjemahkan escape ini; regex mentah tidak. Semua pemeriksaan
     * nilai CSS/URL wajib lewat decode ini dulu.
     */
    private function decodeCssEscapes(string $css): string
    {
        $bs = chr(92);
        $decoded = preg_replace_callback('/' . preg_quote($bs, '/') . '([0-9a-fA-F]{1,6})[ \t\r\n\f]?/', static function (array $m): string {
            $cp = hexdec($m[1]);

            return $cp > 0 && $cp <= 0x10FFFF ? (mb_chr($cp, 'UTF-8') ?: '') : $m[0];
        }, $css) ?? $css;

        return preg_replace('/' . preg_quote($bs, '/') . '(.)/s', '$1', $decoded) ?? $decoded;
    }

    /**
     * CSS (elemen `<style>` maupun atribut `style=`) hanya boleh gaya lokal:
     * tanpa `@import` (fetch eksternal OPFOR84-03), tanpa binding/expression,
     * dan `url(...)` hanya untuk fragmen internal.
     */
    private function svgStyleIsSafe(string $css): bool
    {
        // OPFOR104-01: escape CSS (@\69mport, u\72l) lolos dari regex polos
        // tetapi didekode browser sebagai @import/url. Dekode dulu.
        $decoded = $this->decodeCssEscapes($css);

        if (preg_match('/@import|expression\s*\(|(?:javascript|vbscript)\s*:|behavior\s*:|-moz-binding|binding\s*:/i', $decoded) === 1) {
            return false;
        }

        return $this->svgUrlsAreInternal($decoded);
    }

    private function svgUrlsAreInternal(string $value): bool
    {
        // wave-13 (OPFOR124 residual): image-set("http://...") / cross() string
        // form + url( tanpa tutup lolos regex url(...) lama. Tolak semua
        // pemanggil URL CSS selain url( fragmen internal yang tertutup.
        if (preg_match('/(?:image-set|cross)\s*\(/i', $value) === 1) {
            return false;
        }
        $urlOpens = preg_match_all('/url\s*\(/i', $value);
        if (preg_match_all('/url\s*\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)]*))\s*\)/i', $value, $urls) === false) {
            return false;
        }
        if ($urlOpens !== null && $urlOpens !== count($urls[0])) {
            return false;
        }

        foreach ($urls[0] as $index => $whole) {
            $inner = trim($urls[1][$index] !== '' ? $urls[1][$index]
                : ($urls[2][$index] !== '' ? $urls[2][$index] : $urls[3][$index]));
            if ($inner === '' || $inner[0] !== '#') {
                return false;
            }
        }

        return true;
    }
}

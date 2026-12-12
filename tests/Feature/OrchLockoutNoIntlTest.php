<?php

namespace Tests\Feature;

use App\Support\LoginLockout;
use Tests\TestCase;

/**
 * LOCKOUT-VARIANT-BYPASS tanpa ekstensi intl.
 *
 * normalizeEmail() memakai Transliterator untuk membuang aksen. Di server
 * yang tidak punya intl (atau hanya memilih "install intl" sebagai jalur
 * produksi), kode harus tetap menyamakan varian aksen lewat fallback murni
 * PHP. Kalau backend memilih install-intl saja, test ini WAJIB gagal dengan
 * pesan eksplisit saat intl absen — bukan diam-diam lolos karena kebetulan
 * host test punya intl.
 *
 * Anak proses dijalankan `php -n` (tanpa ini/extension intl) + mbstring saja,
 * lalu memanggil LoginLockout::normalizeEmail langsung (tanpa boot Laravel).
 */
class OrchLockoutNoIntlTest extends TestCase
{
    public function test_normalize_email_membuang_aksen_saat_intl_tidak_tersedia(): void
    {
        $ext = (string) ini_get('extension_dir');
        $mb = $ext.'/mbstring.so';
        if (! is_file($mb)) {
            $this->markTestSkipped('mbstring.so tidak ditemukan di extension_dir; tidak bisa mensimulasikan host tanpa intl.');
        }

        $code = <<<'PHP'
require 'vendor/autoload.php';
echo \App\Support\LoginLockout::normalizeEmail("Récon.Lockout@Example.com");
PHP;

        $cmd = escapeshellarg(PHP_BINARY)
            .' -n'
            .' -d '.escapeshellarg('extension='.$mb)
            .' -r '.escapeshellarg($code);

        $output = [];
        $exit = 0;
        exec($cmd.' 2>&1', $output, $exit);
        $result = trim(implode("\n", $output));

        $this->assertSame(0, $exit, 'Anak proses php -n gagal: '.$result);
        $this->assertFalse(
            class_exists(\Transliterator::class) && str_contains($result, 'Transliterator'),
            'Sanity: anak proses harus benar-benar tanpa intl.'
        );

        $this->assertSame(
            'recon.lockout@example.com',
            $result,
            'Tanpa intl, normalizeEmail() masih mengembalikan aksen ("'.$result.'"). '.
            'Fallback accent-fold murni PHP belum ada. Pilih salah satu: (a) tambah fallback NFD/buang combining mark tanpa intl, '.
            'atau (b) nyatakan eksplisit bahwa produksi wajib install intl — lalu test ini harus gagal informatif di host tanpa intl, bukan lolos.'
        );

        // Paritas dengan jalur ber-intl: kunci bucket harus sama.
        $this->assertSame(
            LoginLockout::normalizeEmail('recon.lockout@example.com'),
            LoginLockout::normalizeEmail("r\u{00e9}con.lockout@example.com"),
            'Jalur ber-intl tetap harus menyamakan varian aksen.'
        );
    }
}

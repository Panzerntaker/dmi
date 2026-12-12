<?php

namespace Tests;

use Database\Seeders\CertificatesSeeder;
use Database\Seeders\PartnersSeeder;
use Database\Seeders\ProgramsSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Test base.
 *
 * ValidateCsrfToken TIDAK dikecualikan di sini: API berjalan stateless (Bearer
 * token) tanpa middleware statefulApi, sehingga request API memang tidak
 * menyentuh CSRF. Bila ada test API yang gagal 419, itu bug nyata yang harus
 * diperbaiki di aplikasi — bukan diredam di test harness.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * W20-P1-TESTGUARD-RUNS-AFTER-MIGRATE: guard HARUS jalan sebelum
     * RefreshDatabase menyentuh DB. `setUp()` milik framework memanggil
     * setUpTheTestEnvironment() -> setUpTraits() -> refreshDatabase() ->
     * migrate:fresh (InteractsWithTestCaseLifecycle.php:241), jadi memeriksa
     * di setUp() setelah parent::setUp() berarti database tujuan sudah
     * dihapus lebih dulu. Hook inilah titik paling awal yang masih punya
     * app ter-boot (config() sudah terisi) tetapi belum migrasi.
     */
    protected function setUpTraits()
    {
        self::guardTestDatabaseSafety();

        parent::setUpTraits();
    }

    /**
     * MARIA-P2-4: phpunit.xml <env> tanpa force, jadi env shell menang.
     * Tanpa guard ini, `DB_CONNECTION=mariadb DB_DATABASE=dharmasagi
     * php artisan test` PALING BERBAHAYA: RefreshDatabase menjalankan
     * migrate:fresh ke database produksi.
     *
     * Izinkan hanya: environment testing/non-production DAN koneksi
     * sqlite, mysql, mariadb dengan nama database yang jelas-jelas uji
     * (mengandung 'test' atau ':memory:') atau kosong. verify-mysql.sh
     * memakai dharmasagi_verify + DB_CONNECTION=mysql/mariadb -> lolos.
     */
    protected static function guardTestDatabaseSafety(): void
    {
        if (strtolower(trim((string) app()->environment())) === 'production') {
            throw new \RuntimeException(
                'TestCase menolak jalan di APP_ENV=production — RefreshDatabase akan migrate:fresh database produksi.'
            );
        }

        $conn = (string) config('database.default');
        $resolvedName = self::resolvedDatabaseName($conn, config("database.connections.{$conn}"));

        $allowedConn = in_array($conn, ['sqlite', 'mysql', 'mariadb', 'sqlite_source'], true);
        $isMemory = $conn === 'sqlite' && $resolvedName === ':memory:';
        $looksLikeTest = (bool) preg_match('/(?:^|_)(?:test|verify)$|_(?:test|verify)_\d+$/', strtolower($resolvedName));

        if (! $allowedConn || (! $isMemory && ! $looksLikeTest)) {
            throw new \RuntimeException(
                "TestCase menolak koneksi {$conn} database '{$resolvedName}': suite hanya boleh jalan di sqlite :memory: atau database *_test/*_verify terisolasi."
            );
        }
    }

    private static function resolvedDatabaseName(string $conn, mixed $connection): string
    {
        $rawName = is_array($connection) ? (string) ($connection['database'] ?? '') : '';

        if (! is_array($connection) || empty($connection['url'] ?? null)) {
            return $rawName;
        }

        $url = (string) $connection['url'];
        $query = [];
        parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $query);
        $path = parse_url($url, PHP_URL_PATH);

        if (isset($query['database']) && is_string($query['database']) && $query['database'] !== '') {
            return $query['database'];
        }

        if (! is_string($path) || $path === '' || $path === '/') {
            return '';
        }

        $parsed = (new \Illuminate\Database\ConfigurationUrlParser)->parseConfiguration([
            'url' => $url,
            'database' => $rawName,
        ]);

        if (! isset($parsed['database']) || $parsed['database'] === '') {
            return '';
        }

        return (string) $parsed['database'];
    }

    /**
     * Seed katalog program, daftar mitra + registry sertifikat (tanpa akun admin).
     */
    protected function seedCatalog(): void
    {
        $this->seed(ProgramsSeeder::class);
        $this->seed(CertificatesSeeder::class);
        $this->seed(PartnersSeeder::class);

        // Seed memakai label tanggal historis. Sejak pendaftaran ke batch yang
        // sudah selesai ditolak, semua batch uji digeser ke masa depan supaya
        // tes lain tidak ikut gagal karena alasan yang tidak diuji.
        $start = now()->addDays(14)->toDateString();
        $end = now()->addDays(16)->toDateString();

        \App\Models\ProgramBatch::query()->update([
            'start_date' => $start,
            'end_date' => $end,
        ]);
    }
}

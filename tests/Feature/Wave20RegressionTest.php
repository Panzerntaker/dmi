<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\LoginLockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regresi Wave 20 — temuan MARIA-* (audit MariaDB 2026-12-12).
 *
 * P1-1/P1-4: audit_logs.created_at lahir dari CURRENT_TIMESTAMP DB.
 * Di MariaDB sesi WIB, string yang tersimpan dibaca Carbon (UTC) lalu
 * view menambah +7 lagi. created_at wajib berasal dari PHP (UTC) di
 * model/logger, bukan default DB.
 */
class Wave20RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_audit_logger_sets_created_at_in_php_utc(): void
    {
        $before = now()->subSeconds(2);
        app(AuditLogger::class)->record('wave20.test', 'registration', 'W20-TEST');
        $after = now()->addSeconds(2);

        $log = AuditLog::query()->where('action', 'wave20.test')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertNotNull($log->created_at);
        $this->assertTrue(
            $log->created_at->between($before, $after),
            'created_at audit harus lahir dari jam PHP (UTC aplikasi), bukan jam DB.'
        );
    }

    public function test_lockout_bucket_folds_accents_like_the_db_lookup(): void
    {
        // LOCKOUT-VARIANT-BYPASS: varian aksen mengenai akun kanonik di DB
        // (utf8mb4_unicode_ci mengabaikan weight sekunder) tetapi dulu masuk
        // bucket lockout BERBEDA, sehingga tiap varian memberi 5 tebakan baru.
        $user = User::factory()->create([
            'email' => 'recon.lockout@example.com',
            'password' => 'SandiLamaYang123',
        ]);

        $accented = "r\u{00e9}con.lockout@example.com";

        $this->assertSame(
            LoginLockout::normalizeEmail($user->email),
            LoginLockout::normalizeEmail($accented),
            'Kunci lockout wajib menyamakan varian aksen seperti kolasi lookup User.'
        );

        for ($i = 0; $i < LoginLockout::MAX_FAILURES; $i++) {
            $this->post('/masuk', ['email' => $user->email, 'password' => 'salah-'.$i]);
        }

        $this->assertTrue(
            LoginLockout::isLocked($accented),
            'Setelah 5 gagal, varian aksen harus ikut terkunci (bucket yang sama).'
        );

        // Web menjawab 302 + pesan kunci (API yang memakai 429); yang
        // penting: login TIDAK berhasil walau kata sandinya benar.
        $response = $this->post('/masuk', ['email' => $accented, 'password' => 'SandiLamaYang123']);
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringContainsString('terkunci', (string) session('errors')->first('email'));
    }

    public function test_connections_pin_timezone_with_backfill(): void
    {
        // PERUBAHAN SEMANTIK SADAR (Hans rule — jangan diam-diam):
        // Test ini sebelumnya bernama
        // test_connections_do_not_pin_timezone_without_backfill dan
        // MENOLAK pin (assertNull) dengan alasan W20-P1-TZ-PIN-NO-BACKFILL:
        // pin '+00:00' tanpa backfill menggeser mundur 7 jam semua TIMESTAMP
        // kelas-P lama (commit 670fe02 mencabut pin karena alasan itu).
        // MARIA-P1-4 Opsi B (AUDIT-MARIADB.md §4) kini memutuskan arah
        // sebaliknya — pin UTC end-to-end — DENGAN syarat backfill-nya ikut
        // satu paket. Jadi assertion dibalik maknanya, bukan dihapus:
        // pin WAJIB '+00:00' DAN migrasi backfill 000021 WAJIB ada; pin tanpa
        // backfill tetap gagal di test ini.
        foreach (['mariadb', 'mysql'] as $conn) {
            $this->assertSame(
                '+00:00',
                Config::get("database.connections.{$conn}.timezone"),
                "Koneksi {$conn} wajib mem-pin time_zone '+00:00' (MARIA-P1-4 Opsi B)."
            );
        }

        $this->assertFileExists(
            database_path('migrations/2026_12_12_000021_backfill_timestamp_utc_basis.php'),
            'Pin timezone hanya sah bersama migrasi backfill 000021 (W20 pin-tanpa-backfill dilarang).'
        );
    }

    public function test_testcase_guard_rejects_a_production_database(): void
    {
        // W20-P1-TESTGUARD: guard harus benar-benar menolak, bukan sekadar ada.
        $origDefault = Config::get('database.default');
        $origName = Config::get('database.connections.mariadb.database');

        Config::set('database.default', 'mariadb');
        Config::set('database.connections.mariadb.database', 'dharmasagi');

        try {
            $this->expectException(\RuntimeException::class);
            self::guardTestDatabaseSafety();
        } finally {
            Config::set('database.default', $origDefault);
            Config::set('database.connections.mariadb.database', $origName);
        }
    }

    public function test_guard_runs_before_refresh_database(): void
    {
        // Framework memanggil parent::setUp() -> setUpTheTestEnvironment() ->
        // setUpTraits() -> refreshDatabase() -> migrate:fresh. Guard yang
        // dipanggil dari setUp() karena itu berjalan SETELAH database dihapus.
        $src = (string) file_get_contents((string) (new \ReflectionClass(TestCase::class))->getFileName());

        $this->assertMatchesRegularExpression(
            '/function setUpTraits\(\)\s*\{[^}]*guardTestDatabaseSafety\(\)/s',
            $src,
            'Guard wajib dipanggil dari setUpTraits() supaya berjalan sebelum RefreshDatabase migrate:fresh.'
        );
        $this->assertStringNotContainsString(
            'protected function setUp(',
            $src,
            'TestCase tidak boleh memakai setUp() untuk guard: parent::setUp() sudah menjalankan migrate:fresh.'
        );
    }

    public function test_down_migration_guards_exist_for_widen_columns(): void
    {
        // P2-2: down() 000018/000020 wajib preflight CHAR_LENGTH sebelum
        // mempersempit — dicek lewat sumber migrasi agar tidak bergantung
        // pada driver dan tidak menjalankan rollback destruktif di test.
        $base = database_path('migrations');
        $m18 = file_get_contents($base.'/2026_12_12_000018_widen_batch_place_and_audit_columns.php');
        $m20 = file_get_contents($base.'/2026_12_12_000020_widen_program_scheme_and_reg_code.php');

        foreach (['CHAR_LENGTH', 'throw'] as $needle) {
            $this->assertStringContainsString($needle, (string) $m18, "000018 belum punya preflight {$needle}.");
            $this->assertStringContainsString($needle, (string) $m20, "000020 belum punya preflight {$needle}.");
        }
    }

    public function test_mysql_schema_dump_is_gone_single_source_migrations(): void
    {
        // P2-1: satu sumber kebenaran = database/migrations/.
        $this->assertFileDoesNotExist(database_path('mysql-schema.sql'));
        $this->assertTrue(Schema::hasTable('audit_logs'));
    }
}

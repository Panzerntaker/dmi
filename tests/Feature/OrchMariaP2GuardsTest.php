<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * MARIA-P2-2/P2-4 — guard yang harus tetap tinggal dan diperluas:
 *
 * - TestCase::guardTestDatabaseSafety() menolak DB non-uji SEBELUM
 *   RefreshDatabase menjalankan migrate:fresh (dipanggil dari
 *   setUpTraits(), bukan setUp()).
 * - down() migrasi widen 000018/000020 melakukan preflight CHAR_LENGTH
 *   dan melempar SEBELUM ->change() mempersempit. Di strict mode satu
 *   baris kebesaran = 1406 di tengah rollback; DDL autocommit membuat
 *   skema setengah jalan.
 *
 * Test ini menambah cakupan yang belum dipegang Wave20RegressionTest:
 * matriks koneksi/nama DB dan urutan preflight-sebelum-change.
 */
class OrchMariaP2GuardsTest extends TestCase
{
    public function test_guard_menerima_sqlite_memori_dan_database_uji(): void
    {
        $this->withDatabaseConfig('sqlite', ':memory:', function (): void {
            self::guardTestDatabaseSafety();
            $this->addToAssertionCount(1);
        });

        $this->withDatabaseConfig('mariadb', 'dharmasagi_test', function (): void {
            self::guardTestDatabaseSafety();
            $this->addToAssertionCount(1);
        });

        $this->withDatabaseConfig('mysql', 'dharmasagi_verify', function (): void {
            self::guardTestDatabaseSafety();
            $this->addToAssertionCount(1);
        });
    }

    public function test_guard_menolak_database_produksi_dan_nama_bukan_uji(): void
    {
        foreach ([
            ['mariadb', 'dharmasagi'],
            ['mysql', 'dharmasagi'],
            ['mariadb', 'dmi_prod'],
            ['mariadb', 'dharmasagi_latest'],
            ['mariadb', 'dharmasagi_contest'],
            ['mariadb', ''],
            ['sqlite', '/var/www/html/dharmasagi/database/database.sqlite'],
            ['sqlite_source', 'database.sqlite'],
        ] as [$conn, $name]) {
            $this->withDatabaseConfig($conn, $name, function () use ($conn, $name): void {
                try {
                    self::guardTestDatabaseSafety();
                    $this->fail("Guard harus menolak {$conn}/{$name}.");
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('menolak', $e->getMessage());
                    $this->assertStringContainsString($conn, $e->getMessage());
                }
            });
        }
    }

    /**
     * HUNT-SEC-GUARD-DBURL-BYPASS + ENV-CASE: guard membaca nama EFEKTIF
     * (setelah DB_URL diurai parser Laravel), bukan nama mentah — nama
     * mentah *_test + URL ke prod harus ditolak; APP_ENV 'Production'
     * (case beda) juga harus ditolak.
     */
    public function test_guard_menolak_db_url_ke_prod_dan_env_production_case(): void
    {
        $origUrl = Config::get('database.connections.mysql.url');
        $origDb = Config::get('database.connections.mysql.database');
        $origDefault = Config::get('database.default');
        $origEnv = app()->environment();

        try {
            Config::set('database.default', 'mysql');
            Config::set('database.connections.mysql.database', 'dharmasagi_test');
            Config::set('database.connections.mysql.url', 'mysql://app:x@prod.internal:3306/dharmasagi');
            try {
                self::guardTestDatabaseSafety();
                $this->fail('Guard harus menolak DB_URL yang menunjuk database prod.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('dharmasagi', $e->getMessage());
            }

            // URL kosong path = database default server, bukan lolos.
            Config::set('database.connections.mysql.url', 'mysql://app:x@prod.internal:3306');
            Config::set('database.connections.mysql.database', 'dharmasagi_test');
            try {
                self::guardTestDatabaseSafety();
                $this->fail('Guard harus menolak DB_URL tanpa segmen database.');
            } catch (\RuntimeException $e) {
                $this->addToAssertionCount(1);
            }

            Config::set('database.connections.mysql.url', null);
            Config::set('database.connections.mysql.database', 'dharmasagi_test');
            app()->instance('env', 'Production');
            try {
                self::guardTestDatabaseSafety();
                $this->fail("Guard harus menolak APP_ENV 'Production' (case-insensitive).");
            } catch (\RuntimeException $e) {
                $this->addToAssertionCount(1);
            }
        } finally {
            Config::set('database.default', $origDefault);
            Config::set('database.connections.mysql.database', $origDb);
            Config::set('database.connections.mysql.url', $origUrl);
            app()->instance('env', $origEnv);
        }
    }

    public function test_guard_dipanggil_di_setuptraits_sebelum_refresh_database(): void
    {
        $src = (string) file_get_contents((string) (new \ReflectionClass(TestCase::class))->getFileName());

        $this->assertMatchesRegularExpression(
            '/function setUpTraits\(\)\s*\{[^}]*guardTestDatabaseSafety\(\)[^}]*parent::setUpTraits\(\)/s',
            $src,
            'Guard wajib dipanggil di setUpTraits() SEBELUM parent::setUpTraits() (yang menjalankan RefreshDatabase migrate:fresh).'
        );
        $this->assertStringNotContainsString('protected function setUp(', $src, 'Guard tidak boleh lewat setUp(): parent::setUp() sudah migrate:fresh.');
    }

    public function test_preflight_down_000018_dan_000020_sebelum_change(): void
    {
        $base = database_path('migrations');
        $cases = [
            [
                'file' => '2026_12_12_000018_widen_batch_place_and_audit_columns.php',
                'columns' => ['batch_place', 'actor_uid', 'target_id'],
                'message' => 'Rollback 000018',
            ],
            [
                'file' => '2026_12_12_000020_widen_program_scheme_and_reg_code.php',
                'columns' => ['scheme', 'reg_code'],
                'message' => 'Rollback 000020',
            ],
        ];

        foreach ($cases as $case) {
            $src = (string) file_get_contents($base.'/'.$case['file']);
            $downAt = strpos($src, 'public function down');
            $this->assertNotFalse($downAt, "{$case['file']} tidak punya down().");

            $down = substr($src, $downAt);
            $firstChange = strpos($down, '->change(');
            $firstPreflight = strpos($down, 'overLength(');

            $this->assertNotFalse($firstPreflight, "{$case['file']} down() tidak punya preflight overLength().");
            $this->assertNotFalse($firstChange, "{$case['file']} down() tidak mempersempit kolom.");
            $this->assertLessThan(
                $firstChange,
                $firstPreflight,
                "{$case['file']}: preflight overLength() harus SEBELUM ->change() pertama; kalau tidak, 1406 terjadi di tengah rollback."
            );
            $this->assertStringContainsString('CHAR_LENGTH', $src, "{$case['file']} helper overLength() harus memakai CHAR_LENGTH di jalur mariadb.");
            $this->assertStringContainsString('LENGTH(', $src, "{$case['file']} helper overLength() harus memakai LENGTH() di jalur sqlite.");

            $this->assertStringContainsString('throw', $down, "{$case['file']} preflight harus melempar, bukan hanya menghitung.");
            $this->assertStringContainsString('RuntimeException', $down, "{$case['file']} preflight harus RuntimeException.");
            $this->assertStringContainsString($case['message'], $down, "{$case['file']} pesan preflight harus menyebut migrasinya.");

            foreach ($case['columns'] as $column) {
                $this->assertMatchesRegularExpression(
                    "/overLength\\('[^']+',\\s*'".preg_quote($column, '/')."'/",
                    $down,
                    "{$case['file']}: preflight belum memeriksa {$column}."
                );
            }
        }
    }

    /**
     * Jalankan callback dengan config default/nama DB sementara, lalu pulihkan.
     */
    private function withDatabaseConfig(string $conn, string $name, callable $fn): void
    {
        $origDefault = Config::get('database.default');
        $origName = Config::get("database.connections.{$conn}.database");

        Config::set('database.default', $conn);
        Config::set("database.connections.{$conn}.database", $name);

        try {
            $fn();
        } finally {
            Config::set('database.default', $origDefault);
            Config::set("database.connections.{$conn}.database", $origName);
        }
    }
}

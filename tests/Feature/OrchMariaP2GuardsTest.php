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
            $firstPreflight = strpos($down, 'CHAR_LENGTH');

            $this->assertNotFalse($firstPreflight, "{$case['file']} down() tidak punya preflight CHAR_LENGTH.");
            $this->assertNotFalse($firstChange, "{$case['file']} down() tidak mempersempit kolom.");
            $this->assertLessThan(
                $firstChange,
                $firstPreflight,
                "{$case['file']}: preflight CHAR_LENGTH harus SEBELUM ->change() pertama; kalau tidak, 1406 terjadi di tengah rollback."
            );

            $this->assertStringContainsString('throw', $down, "{$case['file']} preflight harus melempar, bukan hanya menghitung.");
            $this->assertStringContainsString('RuntimeException', $down, "{$case['file']} preflight harus RuntimeException.");
            $this->assertStringContainsString($case['message'], $down, "{$case['file']} pesan preflight harus menyebut migrasinya.");

            foreach ($case['columns'] as $column) {
                $this->assertMatchesRegularExpression(
                    '/CHAR_LENGTH\(\s*'.preg_quote($column, '/').'\s*\)/',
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

<?php

namespace Tests\Feature;

use App\Support\LoginLockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Serangan wave-21 (HEAD 65c864c) — tests-only.
 *
 * 1. Lockout: pasangan yang kolasi utf8mb4_unicode_ci SAMAKAN tapi jalur
 *    NO-INTL normalizeEmail BEDAKAN (59 pasang terverifikasi sweep MariaDB
 *    10.11 vs 3 mode proses; di sini subset representatif via anak proses
 *    `php -n mbstring` — lubang Latin ĕ/ģ/ĥ/ĭ/į/ŵ di accentFoldMap,
 *    Yunani beraksen, Vietnam precomposed).
 * 2. Guard TestCase: DB_URL tanpa path (parser pertahankan nama mentah
 *    *_test) dan APP_ENV dengan spasi — harus ditolak.
 * 3. down() 000018/000020 eksekusi nyata SQLite: data > lebar lama wajib
 *    melempar (overLength portabel), bukan hanya cek sumber.
 */
class OrchW21AttackTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_intl_menyamakan_pasangan_yang_kolasi_samakan(): void
    {
        $ext = (string) ini_get('extension_dir');
        $mb = $ext.'/mbstring.so';
        if (! is_file($mb)) {
            $this->markTestSkipped('mbstring.so tidak ditemukan; tidak bisa simulasi tanpa intl.');
        }

        $pairs = [
            // Lubang accentFoldMap (huruf Latin yang tidak ada di peta).
            ['xe@example.com', "x\u{0113}@example.com"],   // ē
            ['xg@example.com', "x\u{0123}@example.com"],   // ģ
            ['xh@example.com', "x\u{0125}@example.com"],   // ĥ
            ['xi@example.com', "x\u{012D}@example.com"],   // ĭ
            ['xi@example.com', "x\u{012F}@example.com"],   // į
            ['xw@example.com', "x\u{0175}@example.com"],   // ŵ
            // Yunani beraksen (kolasi: ά=α dst).
            ["x\u{03B1}@example.com", "x\u{03AC}@example.com"],
            ["x\u{03B5}@example.com", "x\u{03AD}@example.com"],
            // Vietnam precomposed (kolasi: ạ=a dst).
            ['xa@example.com', "x\u{1EA1}@example.com"],
            ['xe@example.com', "x\u{1EB9}@example.com"],
            ['xo@example.com', "x\u{1ECD}@example.com"],
            ['xu@example.com', "x\u{1EE5}@example.com"],
        ];

        $code = <<<'PHP'
require 'vendor/autoload.php';
$pairs = json_decode(base64_decode($argv[1]), true);
foreach ($pairs as [$a, $b]) {
    $na = \App\Support\LoginLockout::normalizeEmail($a);
    $nb = \App\Support\LoginLockout::normalizeEmail($b);
    echo ($na === $nb ? 'SAME' : 'DIFF'), "\t", $a, "\t", $b, "\t", $na, "\t", $nb, "\n";
}
PHP;
        $enc = base64_encode(json_encode($pairs, JSON_UNESCAPED_UNICODE));
        $cmd = escapeshellarg(PHP_BINARY).' -n -d '.escapeshellarg('extension='.$mb)
            .' -r '.escapeshellarg($code).' '.escapeshellarg($enc);
        $out = []; $exit = 0;
        exec($cmd.' 2>&1', $out, $exit);
        $this->assertSame(0, $exit, 'Anak proses gagal: '.implode("\n", $out));

        foreach ($out as $line) {
            $p = explode("\t", $line);
            if (count($p) !== 5) continue;
            $this->assertSame('SAME', $p[0], "Tanpa intl bucket terpisah utk {$p[1]} vs {$p[2]} ({$p[3]} vs {$p[4]}) — kolasi menyamakan, ini bypass.");
        }
        $this->assertNotEmpty($out);
    }

    public function test_guard_menolak_db_url_tanpa_path_dan_env_berspasi(): void
    {
        $origDefault = Config::get('database.default');
        $origDb = Config::get('database.connections.mysql.database');
        $origUrl = Config::get('database.connections.mysql.url');
        $origEnv = app()->environment();

        $reject = function (string $label): void {
            $threw = false;
            try {
                self::guardTestDatabaseSafety();
            } catch (\RuntimeException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Guard harus menolak: {$label}.");
        };

        try {
            // URL tanpa path: ConfigurationUrlParser::getDatabase() null ->
            // nama mentah *_test dipertahankan guard, padahal koneksi nyata
            // membuka database default server (prod) di host URL.
            Config::set('database.default', 'mysql');
            Config::set('database.connections.mysql.database', 'dharmasagi_test');
            Config::set('database.connections.mysql.url', 'mysql://u:p@prod.internal:3306');
            $reject('DB_URL tanpa segmen path ke host prod');

            Config::set('database.connections.mysql.url', 'mysql://u:p@prod.internal:3306/');
            $reject('DB_URL path slash-only ke host prod');

            // APP_ENV dengan spasi: strtolower tanpa trim di guard.
            Config::set('database.connections.mysql.url', null);
            app()->instance('env', ' production');
            $reject("APP_ENV ' production' (spasi depan)");

            app()->instance('env', 'production ');
            $reject("APP_ENV 'production ' (spasi belakang)");

            // Kontrol positif: bentuk sah tetap lolos.
            app()->instance('env', 'testing');
            Config::set('database.connections.mysql.database', 'dharmasagi_test_1');
            self::guardTestDatabaseSafety();
            $this->addToAssertionCount(1);
        } finally {
            Config::set('database.default', $origDefault);
            Config::set('database.connections.mysql.database', $origDb);
            Config::set('database.connections.mysql.url', $origUrl);
            app()->instance('env', $origEnv);
        }
    }

    public function test_down_000018_000020_melempar_pada_data_kepanjangan_sqlite(): void
    {
        $this->seedOverlong();

        $m18 = require database_path('migrations/2026_12_12_000018_widen_batch_place_and_audit_columns.php');
        $m20 = require database_path('migrations/2026_12_12_000020_widen_program_scheme_and_reg_code.php');

        foreach ([['000018', $m18], ['000020', $m20]] as [$label, $m]) {
            $threw = null;
            try {
                $m->down();
            } catch (\RuntimeException $e) {
                $threw = $e;
            }
            $this->assertNotNull($threw, "down() {$label} harus melempar pada data > lebar lama (SQLite).");
            $this->assertStringContainsString("Rollback {$label}", $threw->getMessage());
        }
    }

    private function seedOverlong(): void
    {
        $fill = function (string $table, array $over): void {
            $row = [];
            foreach (Schema::getColumns($table) as $col) {
                $name = $col['name'] ?? $col->name ?? null;
                if ($name === null) continue;
                if (array_key_exists($name, $over)) { $row[$name] = $over[$name]; continue; }
                if ($name === 'id') {
                    // autoincrement int: skip (MariaDB tolak 0 eksplisit).
                    // PK varchar (programs.id): isi 'x' atau INSERT 1364.
                    if (str_contains(strtolower((string) ($col['type'] ?? '')), 'int')) continue;
                    $row[$name] = 'x';
                    continue;
                }
                if (!(($col['nullable'] ?? true))) {
                    $type = strtolower((string) ($col['type'] ?? ''));
                    $row[$name] = str_contains($type, 'datetime') || str_contains($type, 'timestamp') || str_contains($type, 'date') || str_contains($type, 'time')
                        ? '2026-01-01 00:00:00'
                        : (str_contains($type, 'int') ? 0 : 'x');
                }
            }
            DB::table($table)->insert($row);
        };

        // Programs dulu (id='x'): registrations.program_id FK ke programs.id
        // ditegakkan MariaDB/InnoDB, diabaikan SQLite test-helper.
        $fill('programs', [
            'scheme' => str_repeat('s', 20),
            'reg_code' => str_repeat('R', 12),
        ]);
        $fill('registrations', [
            'batch_place' => str_repeat('a', 110),
            'scheme' => str_repeat('s', 20),
            'reg_code' => 'REG-W21-'.uniqid(),
        ]);
        $fill('audit_logs', [
            'actor_uid' => str_repeat('u', 100),
            'target_id' => str_repeat('t', 125),
            'action' => 'w21.attack',
        ]);
    }
}

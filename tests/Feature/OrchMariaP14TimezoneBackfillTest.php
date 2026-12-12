<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MARIA-P1-4 Opsi B — UTC end-to-end di level DB:
 *
 * 1. Sesi koneksi mysql & mariadb mem-pin '+00:00' DAN
 *    deploy/mariadb-stb.cnf mem-pin default-time-zone.
 * 2. audit_logs.created_at SELALU lahir dari jam PHP (UTC aplikasi),
 *    bukan dari DEFAULT current_timestamp() DB.
 * 3. Migrasi backfill per kelas: baris kelas-P (literal UTC dari PHP/
 *    SQLite, tersimpan dengan epoch T-7j selama sesi WIB) digeser tepat
 *    +7 jam ke basis UTC yang benar; baris kelas-D (audit_logs dari
 *    DEFAULT DB pada jendela cutover->P1-1) TIDAK boleh ikut bergeser —
 *    untuk audit_logs daftar id-nya eksplisit (auditClassDIds, kosong
 *    untuk produksi `dharmasagi`). HUNT-BACKEND-01: failed_jobs.failed_at
 *    adalah KELAS P (provider Laravel menulis Date::now() dari jam PHP),
 *    wajib bergeser.
 *
 * Spesifikasi: audit-ulang-20261212/AUDIT-WAVE20.md bagian A2.
 * RED ditulis sebelum migrasi backend mendarat; test perilaku backfill
 * sengaja menuntut migrasi bisa dijalankan di SQLite test supaya suite
 * tidak butuh server MariaDB untuk mengunci kontrak per kelas.
 */
class OrchMariaP14TimezoneBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysql_dan_mariadb_mem_pin_sesi_utc(): void
    {
        foreach (['mysql', 'mariadb'] as $conn) {
            $this->assertSame(
                '+00:00',
                Config::get("database.connections.{$conn}.timezone"),
                "Opsi B: database.connections.{$conn}.timezone wajib '+00:00' — tanpa pin, DEFAULT current_timestamp() lahir di WIB dan dibaca sebagai UTC (+7 jam)."
            );
        }
    }

    public function test_cnf_mem_pin_default_time_zone_utc(): void
    {
        $cnf = (string) file_get_contents(base_path('deploy/mariadb-stb.cnf'));

        $this->assertMatchesRegularExpression(
            '/^\s*default-time-zone\s*=\s*[\'"]?\+00:00[\'"]?\s*$/m',
            $cnf,
            "deploy/mariadb-stb.cnf wajib mem-pin default-time-zone = '+00:00' agar sesi yang tidak lewat PHP (mis. CLI/mysqldump) konsisten."
        );
    }

    public function test_audit_log_created_at_lahir_dari_jam_php_bukan_default_db(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 03:04:05', 'UTC'));

        try {
            // Tanpa created_at eksplisit: model WAJIB mengisinya dari now()
            // (AuditLog::booted()), bukan menyerahkan ke DEFAULT DB.
            $log = AuditLog::create(['action' => 'maria.p14.audit-clock']);
            $raw = DB::table('audit_logs')->where('id', $log->getKey())->value('created_at');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(
            '2026-12-12 03:04:05',
            substr((string) $raw, 0, 19),
            'audit_logs.created_at harus jam PHP UTC; DEFAULT current_timestamp() DB membuat baris sesi WIB terbaca +7 jam.'
        );
    }

    public function test_migrasi_backfill_ada_dan_per_kelas_p_digeser_d_konsisten(): void
    {
        $path = $this->backfillMigrationPath();
        if ($path === null) {
            $this->fail(
                'MIGRASI BACKFILL P1-4 BELUM ADA: tidak ditemukan migrasi setelah 000020 yang berisi INTERVAL 7 HOUR / backfill UTC. '.
                'Opsi B mensyaratkan backfill per kelas bersama pin +00:00 (AUDIT-WAVE20.md A2).'
            );
        }

        $old = '2026-11-01 10:00:00';
        $shifted = '2026-11-01 17:00:00';

        // INTEGRASI HERMES (wave-20): fixture lama membaca `programs.id ?? 1`
        // tanpa men-seed katalog, sehingga di suite SQLite bersih insert batch
        // melanggar FK (tidak ada program id 1). Seed katalog dulu; assertion
        // kontrak per kelas di bawah tidak berubah.
        $this->seedCatalog();

        // INTEGRASI HERMES (wave-20): seedCatalog mengisi email_verified_at
        // dengan now() asli; guard future-rows migrasi 000021 yang benar akan
        // menolak shift bila fixture memakai tanggal historis 2026-11-01
        // sementara jam test adalah jam sekarang (seed > fixture+7j).
        // Null-kan kolom verifikasi pada baris seed agar guard menguji kontrak
        // yang dimaksud (baris kelas-P historis), bukan baris seed modern.
        DB::table('users')->whereNotNull('email_verified_at')->update([
            'email_verified_at' => null,
        ]);

        // Kelas P: literal UTC dari PHP, ditulis saat sesi masih WIB.
        // unverified(): email_verified_at harus null — baris fixture ini
        // historis (2026-11-01); now() factory default akan membuat guard
        // future-rows migrasi menolak shift yang sah.
        $user = User::factory()->unverified()->create();
        DB::table('users')->where('id', $user->id)->update([
            'created_at' => $old,
            'updated_at' => $old,
        ]);

        $batchId = DB::table('program_batches')->insertGetId([
            'program_id' => DB::table('programs')->value('id') ?? 1,
            'label' => 'P14-BACKFILL-'.uniqid(),
            'mode' => 'Tatap Muka',
            'place' => 'Lab TUK',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-02',
            'created_at' => $old,
            'updated_at' => $old,
        ]);

        // audit_logs.created_at kelas-P: baris era SQLite disalin apa adanya
        // (literal UTC) dan baris pasca-P1-1 lahir dari now() PHP. Literal di
        // bawah mensimulasikan keduanya: tersimpan sebagai UTC, bukan jam DB.
        // Kelas-D di tabel ini hanya baris yang lahir dari DEFAULT DB pada
        // jendela cutover->P1-1; daftarnya eksplisit di AUDIT_CLASS_D_IDS.
        DB::table('audit_logs')->insert([
            'action' => 'maria.p14.audit-copy',
            'created_at' => $old,
        ]);
        $auditId = (int) DB::table('audit_logs')->max('id');

        // HUNT-BACKEND-01: tulis lewat provider resmi (Date::now() dari jam
        // PHP) lalu bekukan ke $old — bukan insert manual. Ini membuktikan
        // kelas-P failed_jobs mengikuti penulis nyatanya.
        app('queue.failer')->log('database', 'default', json_encode(['uuid' => (string) \Illuminate\Support\Str::uuid()]), 'fixture');
        DB::table('failed_jobs')->where('id', DB::table('failed_jobs')->max('id'))->update(['failed_at' => $old]);
        $failedId = (int) DB::table('failed_jobs')->max('id');

        $before = [
            'failed' => (string) DB::table('failed_jobs')->where('id', $failedId)->value('failed_at'),
        ];

        // INTEGRASI HERMES (wave-20): semua tanggal fixture harus historis dan
        // konsisten. Tanggal seedCatalog (now asli) dikembalikan ke $old agar
        // guard future-rows migrasi 000021 tidak menolak shift kelas-P yang
        // sah hanya karena baris seed modern ikut ter-shift melewati now+1j.
        foreach (['programs', 'program_batches', 'certificates', 'partners'] as $seedTable) {
            DB::table($seedTable)->whereNotNull('created_at')->update([
                'created_at' => $old,
                'updated_at' => $old,
            ]);
        }

        $migration = require $path;
        $this->assertInstanceOf(\Illuminate\Database\Migrations\Migration::class, $migration, 'File backfill harus mengembalikan instance Migration.');

        if (\Illuminate\Support\Facades\Schema::hasTable('data_migrations')) {
            DB::table('data_migrations')->where('id', '2026_12_12_000021_backfill_timestamp_utc_basis')->delete();
        }
        try {
            $migration->up();
        } catch (\Throwable $e) {
            $this->fail(
                'Migrasi backfill tidak dapat dijalankan di SQLite test: '.$e->getMessage().
                ' — buat backfill portabel (UPDATE ... datetime(col, \'+7 hours\') untuk SQLite) agar kontrak per kelas terkunci di suite.'
            );
        }

        $this->assertSame(
            $shifted,
            substr((string) DB::table('users')->where('id', $user->id)->value('created_at'), 0, 19),
            'Kelas P users.created_at harus bergeser +7 jam ke basis UTC.'
        );
        $this->assertSame(
            $shifted,
            substr((string) DB::table('users')->where('id', $user->id)->value('updated_at'), 0, 19),
            'Kelas P users.updated_at harus bergeser +7 jam ke basis UTC.'
        );
        $this->assertSame(
            $shifted,
            substr((string) DB::table('program_batches')->where('id', $batchId)->value('created_at'), 0, 19),
            'Kelas P program_batches.created_at harus bergeser +7 jam ke basis UTC.'
        );

        $this->assertSame(
            $shifted,
            substr((string) DB::table('audit_logs')->where('id', $auditId)->value('created_at'), 0, 19),
            'Kelas P audit_logs.created_at (literal PHP/SQLite, bukan DEFAULT DB) harus bergeser +7 jam.'
        );
        $this->assertSame(
            $shifted,
            substr((string) DB::table('failed_jobs')->where('id', $failedId)->value('failed_at'), 0, 19),
            'HUNT-BACKEND-01: failed_jobs.failed_at lahir dari Date::now() PHP (kelas P) — wajib bergeser +7 jam.'
        );
    }


    /**
     * HUNT-BACKEND-03: up() kedua TANPA marker yang dihapus harus no-op.
     * Double-shift senyap pada baris lama adalah bugnya.
     */
    public function test_backfill_idempoten_via_marker(): void
    {
        $path = $this->backfillMigrationPath();
        $this->assertNotNull($path);
        $this->seedCatalog();

        $old = '2026-11-01 10:00:00';
        $u = User::factory()->unverified()->create();
        DB::table('users')->where('id', $u->id)->update(['created_at' => $old, 'updated_at' => $old]);
        foreach (['programs', 'program_batches', 'certificates', 'partners'] as $t) {
            DB::table($t)->whereNotNull('created_at')->update(['created_at' => $old, 'updated_at' => $old]);
        }

        $migration = require $path;
        // migrate:fresh di setUp sudah menanam marker pada tabel kosong;
        // hapus dulu supaya up() di sini benar-benar menjalankan shift.
        DB::table('data_migrations')->where('id', '2026_12_12_000021_backfill_timestamp_utc_basis')->delete();
        $migration->up();
        $first = (string) DB::table('users')->where('id', $u->id)->value('created_at');
        $migration->up();
        $second = (string) DB::table('users')->where('id', $u->id)->value('created_at');

        $this->assertNotNull($first);
        $this->assertSame($first, $second, 'up() kedua tidak boleh menggeser lagi (double-shift HUNT-BACKEND-03).');
        $this->assertDatabaseHas('data_migrations', ['id' => '2026_12_12_000021_backfill_timestamp_utc_basis']);
    }

    /**
     * HUNT-BACKEND-02: baris audit yang didaftarkan kelas-D tidak digeser,
     * baris kelas-P di tabel yang sama digeser.
     */
    public function test_audit_class_d_dikecualikan_dari_backfill(): void
    {
        $path = $this->backfillMigrationPath();
        $this->assertNotNull($path);
        $this->seedCatalog();

        $old = '2026-11-01 10:00:00';
        foreach (['users', 'programs', 'program_batches', 'certificates', 'partners'] as $t) {
            DB::table($t)->whereNotNull('created_at')->update(['created_at' => $old, 'updated_at' => $old]);
        }

        DB::table('audit_logs')->insert(['action' => 'hunt.classP', 'created_at' => $old]);
        $pId = (int) DB::table('audit_logs')->max('id');
        DB::table('audit_logs')->insert(['action' => 'hunt.classD', 'created_at' => $old]);
        $dId = (int) DB::table('audit_logs')->max('id');

        $migration = require $path;
        $ref = new \ReflectionObject($migration);
        $prop = $ref->getProperty('auditClassDIds');
        $prop->setAccessible(true);
        $prop->setValue($migration, [$dId]);
        DB::table('data_migrations')->where('id', '2026_12_12_000021_backfill_timestamp_utc_basis')->delete();

        $migration->up();

        $this->assertSame('2026-11-01 17:00:00', substr((string) DB::table('audit_logs')->where('id', $pId)->value('created_at'), 0, 19));
        $this->assertSame($old, substr((string) DB::table('audit_logs')->where('id', $dId)->value('created_at'), 0, 19),
            'Baris audit kelas-D tidak boleh bergeser (HUNT-BACKEND-02).');
    }

    /**
     * HUNT-BACKEND-01/03: 000022 corrective.
     * - Tanpa marker 000021 DAN tanpa baris migrasi 000021 -> tolak.
     * - DB lama (baris migrasi ada, marker tidak) -> geser failed_jobs sekali.
     * - Fresh (marker ada) -> no-op shift (000021 baru sudah menggeser).
     */
    public function test_corrective_000022_tiga_jalur(): void
    {
        $corr = require database_path('migrations/2026_12_12_000022_backfill_failed_jobs_corrective.php');
        $old = '2026-11-01 10:00:00';

        app('queue.failer')->log('database', 'default', json_encode(['uuid' => (string) \Illuminate\Support\Str::uuid()]), 'fixture');
        $jid = (int) DB::table('failed_jobs')->max('id');
        DB::table('failed_jobs')->where('id', $jid)->update(['failed_at' => $old]);

        // Jalur 1: tidak ada marker, tidak ada baris migrasi 000021 -> tolak.
        DB::table('data_migrations')->delete();
        DB::table('migrations')->where('migration', '2026_12_12_000021_backfill_timestamp_utc_basis')->delete();
        $threw = false;
        try {
            $corr->up();
        } catch (\RuntimeException $e) {
            $threw = str_contains($e->getMessage(), '000021 belum pernah jalan');
        }
        $this->assertTrue($threw);
        $this->assertSame($old, substr((string) DB::table('failed_jobs')->where('id', $jid)->value('failed_at'), 0, 19));

        // Jalur 2 (legacy prod): baris migrasi ada, marker tidak -> shift sekali.
        DB::table('migrations')->insert(['migration' => '2026_12_12_000021_backfill_timestamp_utc_basis', 'batch' => 99]);
        $corr->up();
        $this->assertSame('2026-11-01 17:00:00', substr((string) DB::table('failed_jobs')->where('id', $jid)->value('failed_at'), 0, 19),
            'Jalur legacy: failed_jobs wajib bergeser tepat sekali.');

        // Jalur 3 (fresh): marker 000021 ada -> up() kedua no-op (marker sendiri sudah ada -> return awal).
        $corr->up();
        $this->assertSame('2026-11-01 17:00:00', substr((string) DB::table('failed_jobs')->where('id', $jid)->value('failed_at'), 0, 19));
    }

    /**
     * Cari migrasi backfill setelah 000020. Nama bebas, isinya yang dikenali.
     */
    private function backfillMigrationPath(): ?string
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        foreach ($files as $file) {
            if (basename($file) <= '2026_12_12_000020_widen_program_scheme_and_reg_code.php') {
                continue;
            }
            $src = (string) file_get_contents($file);
            if (preg_match('/INTERVAL\s+7\s+HOUR/i', $src) || preg_match('/\+\s*7\s*hours?/i', $src)) {
                return $file;
            }
            if (preg_match('/backfill.*(utc|timezone|tz)|(utc|timezone|tz).*backfill/i', basename($file))) {
                return $file;
            }
        }

        return null;
    }
}

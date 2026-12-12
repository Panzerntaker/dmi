<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HUNT-BACKEND-01/03 corrective — hanya untuk DB yang SUDAH menjalankan
 * 000021 versi lama (tanpa kolom failed_jobs, tanpa marker durable):
 *
 * 1. failed_jobs.failed_at +7 jam (kelas-P: provider Laravel menulis
 *    Date::now() dari jam PHP).
 * 2. Tanam marker 000021 + marker 000022 supaya deploy berikutnya tidak
 *    pernah menggeser lagi (idempoten).
 *
 * Install bersih (000021 baru): marker 000021 ADA karena 000021 baru yang
 * menanamnya DAN sudah menggeser failed_jobs — 000022 harus NO-OP shift
 * (hanya menanam markernya sendiri). DB lama: baris `migrations` 000021 ada
 * tetapi marker 000021 tidak ada -> 000022 yang menggeser. Tanpa marker
 * 000021 dan tanpa baris migrasi 000021 -> tolak (000021 belum pernah jalan).
 *
 * Baris yang lahir SETELAH pin '+00:00' aktif tidak perlu digeser karena
 * epochnya sudah benar; guard no-future di bawah menangkap baris seperti
 * itu (< 7 jam ter-shift) dan membatalkan seluruh transaksi.
 */
return new class extends Migration
{
    protected const ID = '2026_12_12_000022_backfill_failed_jobs_corrective';

    public function up(): void
    {
        $driver = DB::getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            return;
        }

        $this->ensureDataMigrations();

        if (DB::table('data_migrations')->where('id', static::ID)->exists()) {
            return;
        }

        DB::transaction(function () use ($driver): void {
            // Fresh 000021 menanam marker sendiri -> ia sudah menggeser
            // failed_jobs; 000022 tidak boleh menggeser kedua kali.
            // DB lama: baris migrations 000021 ada, marker tidak -> shift di sini.
            // Keduanya tidak ada -> 000021 belum pernah jalan: tolak.
            $fresh = $this->applied20();
            $legacy = ! $fresh && $this->migrationRowExists();

            if (! $fresh && ! $legacy) {
                throw new RuntimeException(
                    'Backfill 000022 ditolak: 000021 belum pernah jalan di database ini '
                    .'(marker dan baris migrasi hilang) — jalan 000021 dulu. '
                    .'Tidak ada shift yang dilakukan.'
                );
            }

            if ($legacy) {
                $this->assertNoFutureRows($driver);

                if (Schema::hasTable('failed_jobs') && Schema::hasColumn('failed_jobs', 'failed_at')) {
                    if ($driver === 'sqlite') {
                        DB::statement("UPDATE \"failed_jobs\" SET \"failed_at\" = datetime(\"failed_at\", '+7 hours') WHERE \"failed_at\" IS NOT NULL");
                    } else {
                        DB::statement('UPDATE `failed_jobs` SET `failed_at` = `failed_at` + INTERVAL 7 HOUR WHERE `failed_at` IS NOT NULL');
                    }
                }

                $this->assertNoFutureRows($driver);
            }

            DB::table('data_migrations')->insertOrIgnore([
                'id' => static::ID,
                'applied_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        // HANYA sah bila pin '+00:00' ikut dicabut di rilis yang sama.
        $driver = DB::getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            return;
        }

        $this->ensureDataMigrations();

        DB::transaction(function () use ($driver): void {
            // Hanya jalur legacy yang menggeser di up(); jalur fresh tidak
            // pernah menyentuh failed_jobs di sini, jadi down() pun no-op shift.
            if (! $this->applied20()
                && Schema::hasTable('failed_jobs')
                && Schema::hasColumn('failed_jobs', 'failed_at')) {
                if ($driver === 'sqlite') {
                    DB::statement("UPDATE \"failed_jobs\" SET \"failed_at\" = datetime(\"failed_at\", '-7 hours') WHERE \"failed_at\" IS NOT NULL");
                } else {
                    DB::statement('UPDATE `failed_jobs` SET `failed_at` = `failed_at` + INTERVAL -7 HOUR WHERE `failed_at` IS NOT NULL');
                }
            }

            DB::table('data_migrations')->where('id', static::ID)->delete();
        });
    }

    private function migrationRowExists(): bool
    {
        return Schema::hasTable('migrations')
            && DB::table('migrations')
                ->where('migration', '2026_12_12_000021_backfill_timestamp_utc_basis')
                ->exists();
    }

    private function applied20(): bool
    {
        if (! Schema::hasTable('data_migrations')) {
            return false;
        }

        return DB::table('data_migrations')
            ->where('id', '2026_12_12_000021_backfill_timestamp_utc_basis')
            ->exists();
    }

    private function ensureDataMigrations(): void
    {
        if (! Schema::hasTable('data_migrations')) {
            Schema::create('data_migrations', function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->string('id', 191)->primary();
                $table->timestamp('applied_at')->nullable();
            });
        }
    }

    private function assertNoFutureRows(string $driver): void
    {
        $limit = now()->addHour()->format('Y-m-d H:i:s');

        $future = (int) DB::table('failed_jobs')
            ->whereNotNull('failed_at')
            ->where('failed_at', '>', $limit)
            ->count();

        if ($future > 0) {
            throw new RuntimeException(
                "Backfill 000022 failed_jobs.failed_at: {$future} baris jatuh di masa depan "
                .'setelah shift — kolom ini bukan kelas-P; shift dibatalkan.'
            );
        }
    }
};

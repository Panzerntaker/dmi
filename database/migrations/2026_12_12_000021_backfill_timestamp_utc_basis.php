<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MARIA-P1-4 Opsi B (AUDIT-MARIADB.md §1, §4 + AUDIT-WAVE20.md A2): backfill
 * basis UTC, SHIPPED BERSAMA pin sesi '+00:00'.
 *
 * Mekanisme kerusakan yang diperbaiki (bukti probe di STB, dharmasagi_test,
 * 12 Des 2026 22:24 WIB):
 *   php_now = 2026-12-12 15:24:40 UTC
 *   P   (Eloquent now())        epoch 1797063880  -> T - 7 jam
 *   raw (current_timestamp())   epoch 1797089080  -> T (benar)
 * Selisih 25200 detik. Literal UTC dari PHP ditafsirkan sesi SYSTEM=WIB,
 * sehingga TIMESTAMP tersimpan dengan epoch T-7j. Selama sesi masih WIB,
 * round-trip tetap verbatim (aplikasi tidak sadar); begitu sesi dipin
 * '+00:00', epoch lama terbaca 7 jam lebih awal. Migrasi ini menggeser
 * +7 jam SEBELUM pin dibaca, jadi epoch kembali benar di basis UTC.
 *
 * KLASIFIKASI PER KOLOM (bukti: probe di atas + live-schema.sql + inspeksi
 * baris produksi 12 Des 2026).
 *
 * Kelas P — digeser +7 jam: nilai lahir dari jam PHP/SQLite (literal UTC),
 * tersimpan epoch T-7j selama sesi WIB.
 *   users, admins, programs, program_batches, registrations, certificates,
 *   inquiries, partners, password_reset_tokens, personal_access_tokens
 *   (daftar kolom persis ada di $columns), dan audit_logs.created_at.
 *
 * Kelas D — TIDAK digeser: nilai lahir dari DEFAULT current_timestamp() DB.
 * Di sesi WIB, current_timestamp() mengembalikan jam-dinding WIB dan
 * TIMESTAMP menyimpannya sebagai epoch yang SUDAH benar. Menggesernya
 * +7 jam MERUSAK data.
 *   - failed_jobs.failed_at — ditulis Laravel provider dari jam PHP
 *     (DatabaseFailedJobProvider: Date::now()) = KELAS P, digeser.
 *     Hanya insert manual tanpa kolom ini yang kena DEFAULT DB (kelas D);
 *     tidak ada di instalasi ini. Koreksi: hunt HUNT-BACKEND-01.
 *   - Kolom int epoch (jobs.*, job_batches.*, cache.expiration,
 *     sessions.last_activity) bukan TIMESTAMP: PHP menulis epoch numerik
 *     langsung, tidak ada penafsiran zona. Tidak disentuh.
 *
 * AUDIT_LOGS.CREATED_AT — campuran, ditangani PER BARIS.
 * Tiga era penulis:
 *   1. Era SQLite (sebelum cutover 11 Des 13:24 WIB): baris disalin apa
 *      adanya oleh dmi:migrate-sqlite-to-mariadb ke TIMESTAMP MariaDB.
 *      SQLite menyimpan literal UTC (CURRENT_TIMESTAMP SQLite = UTC), jadi
 *      setelah salinan baris-baris ini KELAS P.
 *   2. Cutover -> Wave-20 (P1-1): AuditLogger::record() melakukan INSERT
 *      tanpa created_at, DEFAULT DB yang mengisi -> KELAS D.
 *   3. Setelah Wave-20: AuditLogger::record() mengirim created_at => now()
 *      dan AuditLog::create() mengisi created_at lewat model -> KELAS P.
 * Tidak ada kolom asal-usul, jadi kelas ditentukan oleh daftar id yang
 * dibuktikan lahir dari penulis kelas D. Untuk database produksi
 * `dharmasagi` per 12 Des 2026 daftar itu KOSONG:
 *   - id 1..98 = salinan era SQLite (kelas P),
 *   - id 99    = `registration.holds_expired` dari ExpireRegistrationHolds
 *               yang memakai AuditLog::create (kelas P; epoch-nya identik
 *               dengan registrations.updated_at yang ditulis Eloquent pada
 *               detik yang sama — dua-duanya T-7j),
 *   - tidak ada baris native AuditLogger setelah cutover (tabel dibuat
 *     11 Des 13:24; tidak ada aktivitas HTTP yang menulis audit sesudahnya
 *     sampai pin ini).
 * Bila kelak ada instalasi dengan baris kelas D (mis. audit native antara
 * cutover dan P1-1), isi AUDIT_CLASS_D_IDS agar baris itu tidak ikut
 * bergeser. Preflight di bawah menolak shift yang membuat baris jatuh di
 * masa depan, sehingga kesalahan kelas untuk baris berumur < 7 jam
 * tertangkap otomatis dan seluruh transaksi dibatalkan.
 *
 * DRIVER
 * - mysql/mariadb: UPDATE per kolom `col + INTERVAL 7 HOUR`.
 * - sqlite: UPDATE portabel `datetime(col, '+7 hours')`. SQLite dipakai
 *   suite untuk mengunci kontrak per kelas tanpa server MariaDB; pada
 *   `migrate:fresh` tabel kosong sehingga tidak mengubah data.
 * - driver lain: no-op eksplisit.
 *
 * IDEMPOTENSI & VERIFIKASI
 * - Seluruh shift + recount + marker berjalan dalam SATU transaksi. InnoDB
 *   DML transaksional: kegagalan di tengah tidak meninggalkan tabel yang
 *   sudah bergeser separuh (kelas bug P2-7). Marker durable di tabel
 *   `data_migrations` (HUNT-BACKEND-03): up() kedua = no-op. Crash antara
 *   commit shift dan insert baris `migrations` pun aman — marker sudah
 *   tercommit bersama shift.
 * - Koreksi prod: DB yang SUDAH menjalankan 000021 lama (tanpa failed_jobs,
 *   tanpa marker) cukup menjalankan 000022 — failed_jobs menyusul +7 jam,
 *   marker ditanam. 000022 bersama 000021 di rilis ini; install bersih hanya
 *   menjalankan 000021 (000022 no-op via marker).
 * - Sesudah shift: jumlah baris per kolom wajib tidak berubah, delta epoch
 *   sampel wajib tepat 25200 detik, dan tidak boleh ada nilai di masa depan
 *   (toleransi 1 jam). Salah satu gagal -> RuntimeException -> rollback.
 * - down() membalik -7 jam (dipakai hanya bila pin ikut dicabut). Urutan
 *   rollback: cabut pin dulu, baru rollback migrasi ini.
 */
return new class extends Migration
{
    /**
     * Baris audit_logs yang TERBUKTI lahir dari DEFAULT current_timestamp()
     * DB (kelas D) dan tidak boleh digeser. Kosong untuk `dharmasagi`
     * per 12 Des 2026 — lihat docblock (id 99 = kelas P, bukan kelas D).
     * Property (bukan const) supaya test bisa menyuntikkan id kelas-D dan
     * membuktikan eksklusi per baris (HUNT-BACKEND-02).
     *
     * @var list<int>
     */
    protected array $auditClassDIds = [];

    /** Kunci penanda durable; lihat ensureMarker()/markerExists(). */
    protected const MARKER_ID = '2026_12_12_000021_backfill_timestamp_utc_basis';

    /**
     * Kolom kelas-P per tabel: [table => [columns]].
     *
     * @var array<string, list<string>>
     */
    private array $columns = [
        'users' => ['created_at', 'updated_at', 'email_verified_at'],
        'admins' => ['created_at', 'updated_at'],
        'programs' => ['created_at', 'updated_at'],
        'program_batches' => ['created_at', 'updated_at'],
        'registrations' => ['created_at', 'updated_at', 'hold_expires_at', 'consent_at'],
        'certificates' => ['created_at', 'updated_at'],
        'inquiries' => ['created_at', 'updated_at'],
        'partners' => ['created_at', 'updated_at'],
        'password_reset_tokens' => ['created_at'],
        'personal_access_tokens' => ['created_at', 'updated_at', 'last_used_at', 'expires_at'],
        // HUNT-BACKEND-01: provider Laravel menulis failed_at = Date::now()
        // (literal PHP) -> kelas P, BUKAN kelas D seperti anggapan awal.
        'failed_jobs' => ['failed_at'],
        // audit_logs.created_at ditangani terpisah: per baris (AUDIT_CLASS_D_IDS).
    ];

    public function up(): void
    {
        $this->runVerified(25200, '+7 hours', 'INTERVAL 7 HOUR');
    }

    public function down(): void
    {
        // Hanya sah bila pin '+00:00' dicabut pada rilis yang sama.
        $this->runVerified(-25200, '-7 hours', 'INTERVAL -7 HOUR', reverse: true);
    }

    private function markerExists(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('data_migrations')
            && DB::table('data_migrations')->where('id', static::MARKER_ID)->exists();
    }

    private function ensureMarkerTable(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('data_migrations')) {
            \Illuminate\Support\Facades\Schema::create('data_migrations', function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->string('id', 191)->primary();
                $table->timestamp('applied_at')->nullable();
            });
        }
    }

    private function runVerified(int $expectedDeltaSeconds, string $sqliteModifier, string $mysqlInterval, bool $reverse = false): void
    {
        $driver = DB::getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            return; // driver lain: no-op eksplisit (lihat docblock).
        }

        // HUNT-BACKEND-03: marker durable; up() kedua tidak menggeser lagi.
        $this->ensureMarkerTable();
        if (! $reverse && $this->markerExists()) {
            return;
        }

        DB::transaction(function () use ($driver, $expectedDeltaSeconds, $sqliteModifier, $mysqlInterval, $reverse): void {
            $before = $this->snapshot($driver);
            $this->shift($driver, $sqliteModifier, $mysqlInterval);
            $this->shiftAuditLogs($driver, $sqliteModifier, $mysqlInterval);
            $this->assertCountsUnchanged($driver, $before);
            $this->assertDelta($driver, $before, $expectedDeltaSeconds);
            $this->assertNoFutureRows($driver);

            if ($reverse) {
                DB::table('data_migrations')->where('id', static::MARKER_ID)->delete();
            } else {
                DB::table('data_migrations')->insertOrIgnore([
                    'id' => static::MARKER_ID,
                    'applied_at' => now(),
                ]);
            }
        });
    }

    /**
     * @return array<string, array{count: int, edge: ?string}>
     */
    private function snapshot(string $driver): array
    {
        $snapshot = [];

        foreach ($this->targets() as [$table, $column, $isAudit]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $query = DB::table($table)->whereNotNull($column);
            if ($isAudit && $this->auditClassDIds !== []) {
                $query->whereNotIn('id', $this->auditClassDIds);
            }

            $key = $table.'.'.$column;
            $snapshot[$key] = [
                'count' => (int) $query->count(),
                'edge' => $this->edgeValue($driver, $table, $column, $isAudit),
            ];
        }

        return $snapshot;
    }

    private function shift(string $driver, string $sqliteModifier, string $mysqlInterval): void
    {
        foreach ($this->columns as $table => $cols) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($cols as $col) {
                if (! Schema::hasColumn($table, $col)) {
                    continue;
                }

                $this->shiftOne($table, $col, $driver, $sqliteModifier, $mysqlInterval, '');
            }
        }
    }

    private function shiftAuditLogs(string $driver, string $sqliteModifier, string $mysqlInterval): void
    {
        if (! Schema::hasTable('audit_logs') || ! Schema::hasColumn('audit_logs', 'created_at')) {
            return;
        }

        $exclude = '';
        if ($this->auditClassDIds !== []) {
            $ids = implode(',', array_map('intval', $this->auditClassDIds));
            $exclude = " AND `id` NOT IN ({$ids})";
        }

        $this->shiftOne('audit_logs', 'created_at', $driver, $sqliteModifier, $mysqlInterval, $exclude);
    }

    private function shiftOne(
        string $table,
        string $column,
        string $driver,
        string $sqliteModifier,
        string $mysqlInterval,
        string $extraWhere,
    ): void {
        if ($driver === 'sqlite') {
            DB::statement(
                "UPDATE \"{$table}\" SET \"{$column}\" = datetime(\"{$column}\", ?) WHERE \"{$column}\" IS NOT NULL{$extraWhere}",
                [$sqliteModifier]
            );

            return;
        }

        DB::statement(
            "UPDATE `{$table}` SET `{$column}` = `{$column}` + {$mysqlInterval} WHERE `{$column}` IS NOT NULL{$extraWhere}"
        );
    }

    /**
     * @param  array<string, array{count: int, edge: ?string}>  $before
     */
    private function assertCountsUnchanged(string $driver, array $before): void
    {
        foreach ($this->targets() as [$table, $column, $isAudit]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $query = DB::table($table)->whereNotNull($column);
            if ($isAudit && $this->auditClassDIds !== []) {
                $query->whereNotIn('id', $this->auditClassDIds);
            }

            $after = (int) $query->count();
            $key = $table.'.'.$column;

            if ($after !== $before[$key]['count']) {
                throw new RuntimeException(
                    "Backfill {$key}: jumlah baris berubah ({$before[$key]['count']} -> {$after}); shift dibatalkan."
                );
            }
        }
    }

    /**
     * @param  array<string, array{count: int, edge: ?string}>  $before
     */
    private function assertDelta(string $driver, array $before, int $expectedDeltaSeconds): void
    {
        foreach ($this->targets() as [$table, $column, $isAudit]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $key = $table.'.'.$column;
            $edge = $before[$key]['edge'] ?? null;

            if ($edge === null) {
                continue; // tabel kosong: tidak ada yang bisa diverifikasi.
            }

            $after = $this->edgeValue($driver, $table, $column, $isAudit);
            if ($after === null) {
                throw new RuntimeException("Backfill {$key}: nilai batas hilang setelah shift; rollback.");
            }

            $delta = \Illuminate\Support\Carbon::parse($after)->getTimestamp()
                - \Illuminate\Support\Carbon::parse($edge)->getTimestamp();

            if ($delta !== $expectedDeltaSeconds) {
                throw new RuntimeException(
                    "Backfill {$key}: delta {$delta} detik, harusnya {$expectedDeltaSeconds}; shift dibatalkan."
                );
            }
        }
    }

    private function assertNoFutureRows(string $driver): void
    {
        $limit = now()->addHour()->format('Y-m-d H:i:s');

        foreach ($this->targets() as [$table, $column, $isAudit]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $future = (int) DB::table($table)->whereNotNull($column)->where($column, '>', $limit)->count();

            if ($future > 0) {
                throw new RuntimeException(
                    "Backfill {$table}.{$column}: {$future} baris jatuh di masa depan setelah shift — "
                    .'kolom ini bukan kelas-P; shift dibatalkan.'
                );
            }
        }
    }

    private function edgeValue(string $driver, string $table, string $column, bool $isAudit): ?string
    {
        $query = DB::table($table)->whereNotNull($column);
        if ($isAudit && $this->auditClassDIds !== []) {
            $query->whereNotIn('id', $this->auditClassDIds);
        }

        $value = $query->min($column);

        return $value === null ? null : (string) $value;
    }

    /**
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private function targets(): array
    {
        $targets = [];

        foreach ($this->columns as $table => $cols) {
            foreach ($cols as $col) {
                $targets[] = [$table, $col, false];
            }
        }

        $targets[] = ['audit_logs', 'created_at', true];

        return $targets;
    }
};

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Salin SQLite -> MariaDB/MySQL per tabel (whitelist, urutan FK-aman).
 *
 * PRASYARAT (fail-closed bila dilanggar):
 *  - Aplikasi dalam maintenance mode; tidak ada penulis bersamaan.
 *  - Skema TARGET sudah dimigrasi penuh (`migrate` pada DB target) dan KOSONG.
 *    Reset target = `migrate:fresh` pada DB target (hanya DB tujuan).
 *  - --source/--target adalah NAMA koneksi di config/database.php.
 *    Contoh koneksi khusus yang disarankan:
 *      'sqlite_source'   => database = env('SQLITE_SOURCE_DATABASE', database_path('database.sqlite'))
 *      'mariadb_target'  => salinan blok 'mariadb' dengan env MARIA_DB_*
 *    Pakai: --source=sqlite_source --target=mariadb_target
 *
 * Catatan data:
 *  - Insert memakai query builder (bukan Eloquent): cast `password => hashed`
 *    pada User tidak boleh me-rehash hash bcrypt yang disalin.
 *  - registrations.active_email_key TIDAK PERNAH disalin: di MariaDB kolom itu
 *    GENERATED ALWAYS (migrasi 000014), nilai dihitung DB; memasukkannya
 *    akan error. Di SQLite tidak ada kolomnya sama sekali.
 *  - Verifikasi gagal = exit non-zero; data yang sudah terlanjur tersalin
 *    TIDAK dihapus otomatis (bukti untuk diperiksa). Reset manual lalu ulang.
 */
class MigrateSqliteToMariaDb extends Command
{
    protected $signature = 'dmi:migrate-sqlite-to-mariadb'
        .' {--source=sqlite : Nama koneksi sumber (harus sqlite)}'
        .' {--target=mariadb : Nama koneksi tujuan (mysql/mariadb; sqlite hanya untuk test)}'
        .' {--dry-run : Hitung + validasi sumber saja, tanpa menulis ke target}'
        .' {--verify-only : Banding COUNT + sampel sumber vs target, tanpa menulis}';

    protected $description = 'Salin data whitelist SQLite ke MariaDB dengan verifikasi fail-closed';

    private const CHUNK = 500;

    /** Urutan FK-aman: parent sebelum anak. */
    private const TABLES = [
        'users', 'password_reset_tokens', 'personal_access_tokens', 'admins',
        'programs', 'program_batches', 'registrations', 'certificates',
        'inquiries', 'partners', 'audit_logs', 'jobs', 'failed_jobs',
    ];

    private const PRIMARY_KEYS = [
        'users' => 'id',
        'password_reset_tokens' => 'email',
        'personal_access_tokens' => 'id',
        'admins' => 'id',
        'programs' => 'id',
        'program_batches' => 'id',
        'registrations' => 'reg_code',
        'certificates' => 'cert_id',
        'inquiries' => 'id',
        'partners' => 'id',
        'audit_logs' => 'id',
        'jobs' => 'id',
        'failed_jobs' => 'id',
    ];

    /** Kolom yang tidak pernah disalin walau ada di kedua sisi. */
    private const SKIP_COLUMNS = [
        'registrations' => ['active_email_key'],
    ];

    /** Kolom JSON (teks berisi JSON). failed_jobs.exception BUKAN JSON. */
    private const JSON_COLUMNS = [
        'personal_access_tokens' => ['abilities'],
        'programs' => ['requirements_json', 'units_json', 'curriculum_json'],
        'audit_logs' => ['before', 'after', 'meta'],
        'jobs' => ['payload'],
        'failed_jobs' => ['payload'],
    ];

    /** Kolom tanggal Y-m-d (termasuk varchar(10) di program_batches/registrations). */
    private const DATE_COLUMNS = [
        'program_batches' => ['start_date', 'end_date'],
        'registrations' => ['batch_start_date', 'batch_end_date'],
        'certificates' => ['issued'],
    ];

    /** Tabel dengan PK id() auto-increment: AUTO_INCREMENT direset ke MAX(id)+1. */
    private const AUTO_INCREMENT_TABLES = [
        'users', 'personal_access_tokens', 'admins', 'program_batches',
        'audit_logs', 'jobs', 'failed_jobs',
    ];

    /** Kolom numerik: bandingkan sebagai int (PDO MySQL bisa mengembalikan string). */
    private const INT_COLUMNS = [
        'id', 'price', 'fee_uji', 'fee_latih', 'jp', 'seats', 'capacity',
        'sort_order', 'total_price', 'batch_id', 'tokenable_id', 'attempts',
        'reserved_at', 'available_at', 'active',
    ];

    /** @var list<string> */
    private array $errors = [];

    public function handle(): int
    {
        $this->errors = [];

        $dryRun = (bool) $this->option('dry-run');
        $verifyOnly = (bool) $this->option('verify-only');

        if ($dryRun && $verifyOnly) {
            $this->error('--dry-run dan --verify-only tidak boleh bersamaan.');

            return self::FAILURE;
        }

        $sourceName = (string) $this->option('source');
        $targetName = (string) $this->option('target');

        if ($sourceName === $targetName) {
            $this->error('--source dan --target harus koneksi berbeda.');

            return self::FAILURE;
        }

        try {
            $src = DB::connection($sourceName);
            $tgt = DB::connection($targetName);
        } catch (Throwable $e) {
            $this->error('Koneksi tidak dikenal: '.$e->getMessage());

            return self::FAILURE;
        }

        $srcDriver = $src->getDriverName();
        $tgtDriver = $tgt->getDriverName();

        if ($srcDriver !== 'sqlite') {
            $this->error("Sumber harus sqlite, bukan '{$srcDriver}'.");
            return self::FAILURE;
        }

        if (! in_array($tgtDriver, ['mysql', 'mariadb', 'sqlite'], true)) {
            $this->error("Target harus mysql/mariadb, bukan '{$tgtDriver}'.");
            return self::FAILURE;
        }

        // Lindungi dari sumber==target fisik (kasus sqlite file yang sama).
        $srcDb = (string) $src->getConfig('database');
        $tgtDb = (string) $tgt->getConfig('database');
        if ($srcDriver === $tgtDriver && $srcDb !== '' && $srcDb === $tgtDb && $srcDb !== ':memory:') {
            $this->error('Sumber dan target menunjuk database fisik yang sama.');
            return self::FAILURE;
        }

        $this->info("Sumber : {$sourceName} ({$srcDriver}) {$srcDb}");
        $this->info("Target : {$targetName} ({$tgtDriver}) {$tgtDb}");

        $copyColumns = $this->preflight($src, $tgt);
        if ($copyColumns === null) {
            return $this->reportErrors();
        }

        if ($verifyOnly) {
            return $this->verify($src, $tgt, $copyColumns) ? self::SUCCESS : $this->reportErrors();
        }

        if ($dryRun) {
            return $this->dryRun($src, $copyColumns) ? self::SUCCESS : $this->reportErrors();
        }

        if (! $this->assertTargetEmpty($tgt)) {
            $this->error('Target tidak kosong. Kosongkan dulu (migrate:fresh pada DB target), lalu ulangi.');
            return $this->reportErrors();
        }

        $mysqlLike = in_array($tgtDriver, ['mysql', 'mariadb'], true);

        try {
            if ($mysqlLike) {
                $tgt->statement('SET FOREIGN_KEY_CHECKS=0');
            }
            $this->copyAll($src, $tgt, $copyColumns);
        } catch (Throwable $e) {
            $this->addError('Copy gagal: '.$e->getMessage());

            return $this->reportErrors();
        } finally {
            if ($mysqlLike) {
                try {
                    $tgt->statement('SET FOREIGN_KEY_CHECKS=1');
                } catch (Throwable) {
                    // Sesi berakhir bersama proses; tidak ada yang perlu dipulihkan.
                }
            }
        }

        $this->resetAutoIncrements($tgt, $tgtDriver);

        if (! $this->verify($src, $tgt, $copyColumns)) {
            $this->error('Verifikasi setelah copy GAGAL. Target dibiarkan apa adanya untuk diperiksa; reset target lalu ulangi.');
            return $this->reportErrors();
        }

        $this->info('Selesai. Copy + reset AUTO_INCREMENT + verifikasi lolos.');

        return self::SUCCESS;
    }

    /**
     * @return array<string, list<string>>|null kolom tujuan per tabel, null bila gagal
     */
    private function preflight(Connection $src, Connection $tgt): ?array
    {
        if ($src->getDriverName() === 'sqlite') {
            $row = $src->selectOne('PRAGMA encoding');
            $encoding = $row->encoding ?? null;
            if (! is_string($encoding) || strcasecmp($encoding, 'UTF-8') !== 0) {
                $this->addError('Encoding sumber bukan UTF-8: '.var_export($encoding, true));
            }
        }

        $copyColumns = [];

        foreach (self::TABLES as $table) {
            $srcOk = $src->getSchemaBuilder()->hasTable($table);
            $tgtOk = $tgt->getSchemaBuilder()->hasTable($table);
            if (! $srcOk) {
                $this->addError("Tabel sumber tidak ada: {$table}");
            }
            if (! $tgtOk) {
                $this->addError("Tabel target tidak ada: {$table} (migrasi skema target dulu)");
            }
            if (! $srcOk || ! $tgtOk) {
                continue;
            }

            $srcCols = $this->columnDefs($src, $table);
            $tgtCols = $this->columnDefs($tgt, $table);
            $skip = self::SKIP_COLUMNS[$table] ?? [];

            // Kolom GENERATED di target (mis. active_email_key 000014) tidak boleh di-insert.
            $generated = [];
            foreach ($tgtCols as $name => $def) {
                if (($def['generation'] ?? null) !== null) {
                    $generated[] = $name;
                }
            }

            $missing = array_values(array_diff(array_keys($srcCols), array_keys($tgtCols), $skip));
            if ($missing !== []) {
                $this->addError("{$table}: kolom sumber tidak ada di target: ".implode(', ', $missing));
            }

            // Kolom ekstra di target hanya boleh bila generated, nullable, atau punya default.
            foreach (array_diff(array_keys($tgtCols), array_keys($srcCols), $skip, $generated) as $extra) {
                $def = $tgtCols[$extra];
                if (! ($def['nullable'] ?? false) && ($def['default'] ?? null) === null && ! ($def['auto_increment'] ?? false)) {
                    $this->addError("{$table}: kolom target ekstra tanpa default/nullable: {$extra}");
                }
            }

            $cols = [];
            foreach (array_keys($srcCols) as $name) {
                if (! in_array($name, $skip, true) && ! in_array($name, $generated, true) && isset($tgtCols[$name])) {
                    $cols[] = $name;
                }
            }
            if ($cols === []) {
                $this->addError("{$table}: tidak ada kolom yang bisa disalin.");
            }

            $copyColumns[$table] = $cols;
        }

        return $this->errors === [] ? $copyColumns : null;
    }

    /** @return array<string, array<string, mixed>> nama kolom => definisi (Schema::getColumns) */
    private function columnDefs(Connection $conn, string $table): array
    {
        $defs = [];
        foreach ($conn->getSchemaBuilder()->getColumns($table) as $col) {
            $defs[(string) $col['name']] = $col;
        }

        return $defs;
    }

    private function assertTargetEmpty(Connection $tgt): bool
    {
        $ok = true;
        foreach (self::TABLES as $table) {
            $count = (int) $tgt->table($table)->count();
            if ($count > 0) {
                $this->addError("Target tidak kosong: {$table} berisi {$count} baris.");
                $ok = false;
            }
        }

        return $ok;
    }

    /** @param array<string, list<string>> $copyColumns */
    private function copyAll(Connection $src, Connection $tgt, array $copyColumns): void
    {
        foreach (self::TABLES as $table) {
            $copied = 0;
            $src->table($table)
                ->select($copyColumns[$table])
                ->orderBy(self::PRIMARY_KEYS[$table])
                ->chunk(self::CHUNK, function ($rows) use ($table, $tgt, &$copied): void {
                    $payload = [];
                    foreach ($rows as $row) {
                        $data = (array) $row;
                        foreach ($data as $key => $value) {
                            if (is_bool($value)) {
                                $data[$key] = (int) $value; // sqlite 0/1 -> tinyint(1)
                            }
                        }
                        $this->assertRowValid($table, $data); // lempar RuntimeException bila kotor
                        $payload[] = $data;
                    }
                    if ($payload !== []) {
                        $tgt->table($table)->insert($payload);
                    }
                    $copied += count($payload);
                    $this->line("  {$table} · {$copied} baris");
                });
        }
    }

    /** @param array<string, list<string>> $copyColumns */
    private function dryRun(Connection $src, array $copyColumns): bool
    {
        $ok = true;
        foreach (self::TABLES as $table) {
            $count = 0;
            $max = null;
            try {
                $src->table($table)
                    ->select($copyColumns[$table])
                    ->orderBy(self::PRIMARY_KEYS[$table])
                    ->chunk(self::CHUNK, function ($rows) use ($table, &$count, &$max): void {
                        foreach ($rows as $row) {
                            $data = (array) $row;
                            $this->assertRowValid($table, $data);
                            $count++;
                            if (in_array($table, self::AUTO_INCREMENT_TABLES, true)) {
                                $max = max((int) $max, (int) ($data['id'] ?? 0));
                            }
                        }
                    });
            } catch (Throwable $e) {
                $this->addError($e->getMessage());
                $ok = false;
            }

            $next = in_array($table, self::AUTO_INCREMENT_TABLES, true) ? (($max ?? 0) + 1) : '-';
            $this->line("  {$table} · sumber {$count} baris · AUTO_INCREMENT berikutnya: {$next}");
        }
        $this->line('  --dry-run: tidak ada penulisan ke target.');

        return $ok && $this->errors === [];
    }

    /** @param array<string, list<string>> $copyColumns */
    private function verify(Connection $src, Connection $tgt, array $copyColumns): bool
    {
        $ok = true;

        foreach (self::TABLES as $table) {
            $pk = self::PRIMARY_KEYS[$table];
            $srcCount = (int) $src->table($table)->count();
            $tgtCount = (int) $tgt->table($table)->count();

            if ($srcCount !== $tgtCount) {
                $this->addError("COUNT mismatch {$table}: sumber {$srcCount} vs target {$tgtCount}");
                $ok = false;
                continue;
            }

            if (in_array($table, self::AUTO_INCREMENT_TABLES, true)) {
                $srcMax = $src->table($table)->max('id');
                $tgtMax = $tgt->table($table)->max('id');
                if ((int) $srcMax !== (int) $tgtMax) {
                    $this->addError("MAX(id) mismatch {$table}: sumber ".(int) $srcMax.' vs target '.(int) $tgtMax);
                    $ok = false;
                }
            }

            foreach ($this->samplePks($src, $table, $pk, $srcCount) as $pkValue) {
                $s = $src->table($table)->select($copyColumns[$table])->where($pk, $pkValue)->first();
                $t = $tgt->table($table)->select($copyColumns[$table])->where($pk, $pkValue)->first();
                if ($s === null || $t === null) {
                    $this->addError("{$table} {$pk}=".self::pkLabel($pkValue).' hilang di salah satu sisi.');
                    $ok = false;
                    continue;
                }
                foreach ($copyColumns[$table] as $col) {
                    if (! $this->cellsEqual($table, $col, $s->{$col} ?? null, $t->{$col} ?? null)) {
                        // Tanpa nilai: password/token/PII tidak boleh bocor ke log terminal.
                        $this->addError("Sampel mismatch {$table} {$pk}=".self::pkLabel($pkValue)." kolom {$col}");
                        $ok = false;
                    }
                }
            }

            $this->line("  {$table} · COUNT {$srcCount} = {$tgtCount}");
        }

        return $ok && $this->errors === [];
    }

    /** @return list<mixed> PK sampel deterministik: pertama, tengah, terakhir */
    private function samplePks(Connection $src, string $table, string $pk, int $count): array
    {
        if ($count === 0) {
            return [];
        }
        $offsets = array_values(array_unique([0, intdiv($count, 2), $count - 1]));
        $values = [];
        foreach ($offsets as $offset) {
            $values[] = $src->table($table)->orderBy($pk)->skip($offset)->value($pk);
        }

        return $values;
    }

    private function cellsEqual(string $table, string $col, mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        if (in_array($col, self::JSON_COLUMNS[$table] ?? [], true)) {
            $da = json_decode((string) $a, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return false;
            }
            $db = json_decode((string) $b, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return false;
            }
            return $da == $db; // == : urutan kunci & spasi JSON antar mesin diabaikan
        }

        if (in_array($col, self::INT_COLUMNS, true) && is_numeric($a) && is_numeric($b)) {
            return (int) $a === (int) $b;
        }

        return (string) $a === (string) $b; // tanggal & hash: sama persis
    }

    private function resetAutoIncrements(Connection $tgt, string $driver): void
    {
        if ($driver === 'sqlite') {
            $this->line('  AUTO_INCREMENT: sqlite target dilewati (sequence mengikuti id eksplisit).');
            return;
        }
        foreach (self::AUTO_INCREMENT_TABLES as $table) {
            // $table dari whitelist const; $next int. Tidak ada input pengguna di SQL ini.
            $next = (int) ($tgt->table($table)->max('id') ?? 0) + 1;
            $tgt->statement('ALTER TABLE `'.$table.'` AUTO_INCREMENT = '.$next);
            $this->line("  {$table} · AUTO_INCREMENT = {$next}");
        }
    }

    /**
     * Validasi satu baris sumber. Melempar RuntimeException (fail-closed):
     * copy berhenti, operator memperbaiki sumber, bukan menekan error.
     *
     * @param  array<string, mixed>  $row
     */
    private function assertRowValid(string $table, array $row): void
    {
        $pk = self::PRIMARY_KEYS[$table];
        $label = "{$table} {$pk}=".self::pkLabel($row[$pk] ?? null);

        foreach ($row as $col => $value) {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                throw new RuntimeException("{$label} kolom {$col}: bukan UTF-8 valid.");
            }
            if ($value === null || $value === '') {
                continue;
            }

            if (in_array($col, self::JSON_COLUMNS[$table] ?? [], true)) {
                json_decode((string) $value);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new RuntimeException("{$label} kolom {$col}: JSON tidak valid.");
                }
            }

            if (in_array($col, self::DATE_COLUMNS[$table] ?? [], true)) {
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                if ($d === false || $d->format('Y-m-d') !== (string) $value) {
                    throw new RuntimeException("{$label} kolom {$col}: tanggal tidak valid: {$value}");
                }
            }

            // jobs.*_at adalah unix int (bukan datetime) — dikecualikan.
            if ($table !== 'jobs' && str_ends_with((string) $col, '_at') && is_string($value)) {
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
                if ($d === false || $d->format('Y-m-d H:i:s') !== $value) {
                    throw new RuntimeException("{$label} kolom {$col}: datetime tidak valid: {$value}");
                }
            }

            if ($table === 'users' && $col === 'password') {
                $v = (string) $value;
                if (strlen($v) < 20 || ! preg_match('/^\$(2[ayb]|argon2id?)\$/', $v)) {
                    throw new RuntimeException("{$label} kolom password: bukan hash bcrypt/argon yang dikenal.");
                }
            }
        }
    }

    private static function pkLabel(mixed $value): string
    {
        $s = is_scalar($value) ? (string) $value : '?';

        return mb_strlen($s) > 64 ? mb_substr($s, 0, 64).'…' : $s;
    }

    private function addError(string $message): void
    {
        if (count($this->errors) < 50) {
            $this->errors[] = $message;
        }
    }

    private function reportErrors(): int
    {
        foreach ($this->errors as $message) {
            $this->error($message);
        }
        if ($this->errors === []) {
            $this->error('Gagal tanpa pesan (internal).');
        }

        return self::FAILURE;
    }
}

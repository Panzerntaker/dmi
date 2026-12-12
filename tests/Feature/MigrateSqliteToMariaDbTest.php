<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** sqlite sumber/file -> sqlite target (selalu jalan) + MariaDB target (opt-in env). */
class MigrateSqliteToMariaDbTest extends TestCase
{
    private string $dir;
    private string $source = 'dmi_test_source';
    private string $target = 'dmi_test_target';
    private string $hash;

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite tidak terpasang (expected di STB MariaDB-only)');
        }
        $this->dir = sys_get_temp_dir().'/dmi-mig-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        foreach (['source', 'target'] as $n) {
            touch("{$this->dir}/{$n}.sqlite");
            Config::set("database.connections.dmi_test_{$n}", [
                'driver' => 'sqlite', 'database' => "{$this->dir}/{$n}.sqlite",
                'prefix' => '', 'foreign_key_constraints' => true,
            ]);
            DB::purge("dmi_test_{$n}");
        }
        $this->buildSchema($this->source);
        $this->buildSchema($this->target);
        $this->hash = \Illuminate\Support\Facades\Hash::make('secret');
        $this->seedSource();
    }

    protected function tearDown(): void
    {
        if (! isset($this->dir)) {
            parent::tearDown();
            return;
        }
        foreach ([$this->source, $this->target] as $n) {
            DB::disconnect($n); DB::purge($n);
            @unlink("{$this->dir}/".basename(DB::connection($n)->getConfig('database') ?: 'x'));
        }
        @unlink("{$this->dir}/source.sqlite"); @unlink("{$this->dir}/target.sqlite");
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** Migrasi selalu memakai koneksi default -> tukar default sementara. */
    private function buildSchema(string $connection): void
    {
        $default = config('database.default');
        DB::setDefaultConnection($connection);
        try { Artisan::call('migrate:fresh', ['--force' => true]); }
        finally { DB::setDefaultConnection($default); }
    }

    private function src(): \Illuminate\Database\Connection { return DB::connection($this->source); }
    private function tgt(): \Illuminate\Database\Connection { return DB::connection($this->target); }

    private function seedSource(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $s = $this->src();
        $s->table('users')->insert(['id' => 100, 'uid' => 'usr_test1', 'display_name' => 'Peserta Uji',
            'email' => 'peserta@example.com', 'email_verified_at' => $now, 'password' => $this->hash,
            'role' => 'member', 'photo_url' => '', 'remember_token' => null, 'created_at' => $now, 'updated_at' => $now]);
        $s->table('password_reset_tokens')->insert(['email' => 'peserta@example.com', 'token' => hash('sha256', 't'), 'created_at' => $now]);
        $s->table('personal_access_tokens')->insert(['id' => 5, 'tokenable_type' => \App\Models\User::class, 'tokenable_id' => 100,
            'name' => 'uji', 'token' => hash('sha256', 'x'), 'abilities' => '["*"]', 'last_used_at' => null, 'expires_at' => null, 'created_at' => $now, 'updated_at' => $now]);
        $s->table('admins')->insert(['id' => 3, 'uid' => 'usr_test1', 'email' => 'peserta@example.com', 'label' => '', 'added_by' => '', 'created_at' => $now, 'updated_at' => $now]);
        $s->table('programs')->insert(['id' => 'prog-test', 'reg_code' => 'TST001', 'title' => 'Analisis Data — Café', 'scheme' => 'bnsp',
            'scheme_label' => 'BNSP', 'scheme_code' => 'SKM', 'cat' => 'data', 'cat_label' => 'Data', 'price' => 500000, 'fee_uji' => 0, 'fee_latih' => 0,
            'jp' => 16, 'unit_group' => '', 'audience' => 'Umum', 'outcome' => 'Lulus', 'delivery' => 'Offline',
            'requirements_json' => '["KTP"]', 'units_json' => '{"unit":"A"}', 'curriculum_json' => '[]', 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $s->table('program_batches')->insert(['id' => 42, 'program_id' => 'prog-test', 'label' => 'Batch 1', 'start_date' => '2026-01-10',
            'end_date' => '2026-01-11', 'mode' => 'Offline', 'place' => 'Lab', 'seats' => 10, 'capacity' => 15, 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $reg = ['user_uid' => 'usr_test1', 'program_id' => 'prog-test', 'program_title' => 'Analisis Data', 'scheme' => 'bnsp',
            'batch_label' => 'Batch 1', 'batch_place' => 'Lab', 'batch_start_date' => '2026-01-10', 'batch_end_date' => '2026-01-11',
            'full_name' => 'Peserta Uji', 'phone' => '081234567890', 'phone_norm' => '081234567890', 'affiliation' => 'Umum',
            'total_price' => 500000, 'admin_note' => '', 'hold_expires_at' => null, 'consent_at' => $now,
            'consent_ip_hash' => hash('sha256', '1.2.3.4'), 'created_at' => $now, 'updated_at' => $now];
        $s->table('registrations')->insert(array_merge($reg, ['reg_code' => 'DMI-REG-TEST-0001', 'email' => 'Peserta@Example.com', 'status' => 'pending']));
        $s->table('registrations')->insert(array_merge($reg, ['reg_code' => 'DMI-REG-TEST-0002', 'email' => 'batal@example.com', 'status' => 'cancelled']));
        $s->table('certificates')->insert(['cert_id' => 'CERT-001', 'holder' => 'Peserta', 'scheme' => 'BNSP', 'unit_group' => '',
            'issued' => '2026-01-15', 'issued_label' => '15 Januari 2026', 'valid_label' => '3 tahun', 'assessor' => 'A',
            'reg_bnsp' => 'R', 'tuk' => 'PT Dharma Masagi Indonesia', 'lsp' => 'LSP', 'batch_label' => 'Batch 1', 'batch_id' => 42,
            'registration_code' => 'DMI-REG-TEST-0001', 'template_version' => null, 'status' => 'active', 'issued_by_uid' => 'usr_test1', 'created_at' => $now, 'updated_at' => $now]);
        $s->table('inquiries')->insert(['id' => 'inq-1', 'full_name' => 'Tanya', 'email' => 't@example.com', 'topic' => '', 'message' => 'Halo', 'status' => 'new', 'created_at' => $now, 'updated_at' => $now]);
        $s->table('partners')->insert(['id' => 'prt-1', 'no' => '1', 'name' => 'Mitra', 'short_code' => 'MTR', 'kind' => 'Kolaborasi Uji Kompetensi', 'logo_url' => null, 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $s->table('audit_logs')->insert(['id' => 9, 'actor_uid' => 'usr_test1', 'actor_email' => 'peserta@example.com', 'ip' => '127.0.0.1',
            'user_agent' => 'test', 'action' => 'x.y', 'target_type' => 'registration', 'target_id' => 'DMI-REG-TEST-0001',
            'before' => null, 'after' => '{"status":"pending"}', 'meta' => '{"sumber":"uji"}', 'created_at' => $now]);
        $s->table('jobs')->insert(['id' => 7, 'queue' => 'default', 'payload' => '{"displayName":"JobUji"}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        $s->table('failed_jobs')->insert(['id' => 4, 'uuid' => 'uuid-uji', 'connection' => 'database', 'queue' => 'default', 'payload' => '{"displayName":"JobUji"}', 'exception' => 'boom', 'failed_at' => $now]);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('dmi:migrate-sqlite-to-mariadb', ['--source' => $this->source, '--target' => $this->target, '--dry-run' => true])
            ->assertSuccessful();
        $this->assertSame(0, (int) $this->tgt()->table('users')->count());
    }

    public function test_copy_then_verify_only_passes_and_hash_is_verbatim(): void
    {
        $this->artisan('dmi:migrate-sqlite-to-mariadb', ['--source' => $this->source, '--target' => $this->target])->assertSuccessful();
        $this->assertSame($this->hash, $this->tgt()->table('users')->where('id', 100)->value('password'));
        $this->assertSame(2, (int) $this->tgt()->table('registrations')->count());
        $this->assertSame(['KTP'], json_decode($this->tgt()->table('programs')->value('requirements_json'), true));
        $this->artisan('dmi:migrate-sqlite-to-mariadb', ['--source' => $this->source, '--target' => $this->target, '--verify-only' => true])
            ->assertSuccessful();
    }

    public function test_verify_only_fails_closed_on_tampered_target(): void
    {
        $this->artisan('dmi:migrate-sqlite-to-mariadb', ['--source' => $this->source, '--target' => $this->target])->assertSuccessful();
        $this->tgt()->table('users')->where('id', 100)->update(['password' => '$2y$04$tamperedtamperedtamperedtamperedtamperedtam']);
        $this->artisan('dmi:migrate-sqlite-to-mariadb', ['--source' => $this->source, '--target' => $this->target, '--verify-only' => true])
            ->assertExitCode(1);
    }

    public function test_mariadb_target_skips_generated_column_and_resets_auto_increment(): void
    {
        $host = env('MIGRATION_TEST_MYSQL_HOST');
        $dbName = (string) env('MIGRATION_TEST_MYSQL_DATABASE', '');
        if (! $host || ! str_contains($dbName, 'test')) {
            $this->markTestSkipped('Isi MIGRATION_TEST_MYSQL_* (nama DB wajib mengandung "test").');
        }
        Config::set("database.connections.{$this->target}", [
            'driver' => 'mariadb', 'host' => $host, 'port' => env('MIGRATION_TEST_MYSQL_PORT', '3306'),
            'database' => $dbName, 'username' => env('MIGRATION_TEST_MYSQL_USERNAME'),
            'password' => env('MIGRATION_TEST_MYSQL_PASSWORD'), 'unix_socket' => '',
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
            'prefix_indexes' => true, 'strict' => true,
        ]);
        DB::purge($this->target);
        $this->buildSchema($this->target); // migrate:fresh: hanya pada DB *test* di atas
        $this->assertTrue(DB::connection($this->target)->getSchemaBuilder()->hasColumn('registrations', 'active_email_key'));

        $this->artisan('dmi:migrate-sqlite-to-mariadb', ['--source' => $this->source, '--target' => $this->target])->assertSuccessful();

        // Generated column dihitung DB target, bukan disalin: pending terisi LOWER(email), cancelled NULL.
        $this->assertSame('peserta@example.com',
            $this->tgt()->table('registrations')->where('reg_code', 'DMI-REG-TEST-0001')->value('active_email_key'));
        $this->assertNull($this->tgt()->table('registrations')->where('reg_code', 'DMI-REG-TEST-0002')->value('active_email_key'));

        // users sumber MAX(id)=100 -> insert berikutnya wajib 101.
        $now = now()->format('Y-m-d H:i:s');
        $nextId = $this->tgt()->table('users')->insertGetId(['uid' => 'usr_next', 'display_name' => 'Next', 'email' => 'next@example.com',
            'password' => $this->hash, 'role' => 'member', 'photo_url' => '', 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame(101, (int) $nextId);
    }
}

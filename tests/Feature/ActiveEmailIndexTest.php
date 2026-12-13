<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\Registration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Proteksi "satu email = satu kursi aktif" harus bekerja di mesin apa pun.
 *
 * Latar belakang: migrasi 2026_12_11_000014 sempat melewati MySQL (`return` bila
 * driver bukan sqlite), sehingga di VPS MySQL indeks uniknya tidak pernah dibuat
 * dan race dua pendaftaran bersamaan terbuka kembali. Test lama
 * (test_unique_index_blocks_second_active_row_for_same_email) tetap lulus karena
 * hanya mengharapkan "suatu QueryException", bukan memeriksa indeksnya.
 */
class ActiveEmailIndexTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'uniq_reg_active_email';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_unique_index_exists_on_the_configured_driver(): void
    {
        $this->assertTrue(
            $this->indexExists(),
            'Indeks unik '.self::INDEX.' tidak ada pada driver '.DB::getDriverName()
            .' — proteksi duplikat email aktif hilang.'
        );
    }

    public function test_mysql_uses_generated_column_for_partial_unique_semantics(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Kolom generated hanya dipakai di MySQL/MariaDB.');
        }

        $this->assertTrue(
            Schema::hasColumn('registrations', 'active_email_key'),
            'Kolom generated active_email_key tidak terbentuk di MySQL.'
        );
    }

    /**
     * Semantik parsial: baris yang tidak memegang kursi tidak boleh menghalangi.
     * Dibuktikan lewat generated column yang bernilai NULL untuk status non-holding.
     */
    public function test_index_is_partial_semantics_on_mysql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Semantik parsial MySQL diuji lewat generated column.');
        }

        $this->actingAs(\App\Models\User::factory()->create(['email' => 'kontak@example.com']))
            ->post('/daftar', $this->payload('kontak@example.com'))->assertRedirect();

        $key = DB::selectOne(
            'SELECT active_email_key FROM registrations WHERE email = ? LIMIT 1',
            ['kontak@example.com']
        );

        $this->assertNotNull($key);
        $this->assertSame('kontak@example.com', $key->active_email_key);

        // Setelah dibatalkan, generated column menjadi NULL sehingga email bebas lagi.
        Registration::query()->where('email', 'kontak@example.com')
            ->update(['status' => Registration::STATUS_CANCELLED]);

        $after = DB::selectOne(
            'SELECT active_email_key FROM registrations WHERE email = ? LIMIT 1',
            ['kontak@example.com']
        );

        $this->assertNull($after->active_email_key, 'Baris non-holding harus bernilai NULL (tidak memblokir).');
    }

    /**
     * Menulis langsung ke DB, melewati pengecekan `exists()` di controller —
     * meniru dua request yang benar-benar bersamaan.
     */
    public function test_database_rejects_second_active_row_and_message_is_recognised(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['email' => 'balapan@example.com']))
            ->post('/daftar', $this->payload('balapan@example.com'))->assertRedirect();

        $batch = Registration::query()->where('email', 'balapan@example.com')->value('batch_label');

        try {
            Registration::create([
                'reg_code' => 'DMI-REG-202612-BR-9999',
                'user_uid' => '',
                'program_id' => 'bi-analyst',
                'program_title' => 'Business Intelligence Analyst',
                'scheme' => 'bnsp',
                'batch_label' => $batch,
                // batch_place NOT NULL tanpa default: MySQL strict mode menolak
                // insert tanpa kolom ini, dan error 1364 itu akan menyamar
                // sebagai "duplikat" bila assertion hanya mengharapkan QueryException.
                'batch_place' => 'Lab TUK Bantargebang',
                'full_name' => 'Duplikat',
                'email' => 'balapan@example.com',
                'phone' => '081200000999',
                'affiliation' => 'Umum',
                'total_price' => 500000,
                'status' => Registration::STATUS_PENDING,
                'hold_expires_at' => now()->addHour(),
                'admin_note' => '',
            ]);
        } catch (QueryException $e) {
            // Inilah jalur yang dipakai controller: harus dikenali sebagai
            // duplikat email (bukan 500) di SQLite maupun MySQL/MariaDB.
            $this->assertTrue(
                Registration::isDuplicateActiveEmail($e),
                'Pesan exception tidak dikenali helper: '.$e->getMessage()
            );

            return;
        }

        $this->fail('Basis data menerima baris kedua untuk email yang sama (indeks unik tidak bekerja).');
    }

    public function test_same_email_may_register_again_after_cancellation(): void
    {
        $payload = $this->payload('ulang2@example.com');
        $user = \App\Models\User::factory()->create(['email' => 'ulang2@example.com']);
        $this->actingAs($user)->post('/daftar', $payload)->assertRedirect();

        Registration::query()->where('email', 'ulang2@example.com')
            ->update(['status' => Registration::STATUS_CANCELLED]);

        $this->actingAs($user)->post('/daftar', $payload)->assertRedirect();

        $this->assertSame(
            2,
            Registration::query()->where('email', 'ulang2@example.com')->count(),
            'Email yang dibatalkan harus boleh mendaftar lagi.'
        );
    }

    // ------------------------------------------------------------------ util

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(string $email, array $overrides = []): array
    {
        $program = Program::query()->whereKey('bi-analyst')->firstOrFail();

        return array_merge([
            'programId' => $program->id,
            'batchIndex' => 0,
            'name' => 'Peserta Indeks',
            'email' => $email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ], $overrides);
    }

    private function indexExists(): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $row = DB::selectOne(
                "SELECT 1 AS ada FROM sqlite_master WHERE type = 'index' AND name = ?",
                [self::INDEX]
            );

            return $row !== null;
        }

        // MARIA-P1-6: produksi memakai driver 'mariadb' — cabang yang sama.
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $row = DB::selectOne(
                'SELECT 1 AS ada FROM information_schema.statistics'
                .' WHERE table_schema = ? AND table_name = ? AND index_name = ? LIMIT 1',
                [DB::connection()->getDatabaseName(), 'registrations', self::INDEX]
            );

            return $row !== null;
        }

        return false;
    }
}

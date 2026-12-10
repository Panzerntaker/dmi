<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Partner;
use App\Models\Program;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CertificatesSeeder;
use Database\Seeders\PartnersSeeder;
use Database\Seeders\ProgramsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TODO100 #76 — seeder katalog destruktif di production.
 *
 * Idempotensi (tidak mengaktifkan sertifikat tercabut, tidak memutus FK
 * batch, tidak men-reset seats) sudah terbukti di SeederIdempotenceTest.
 * Yang belum dijaga: `db:seed` di production MENIMPA metadata katalog
 * operasional dari JSON seed / config bawaan (judul, harga, mode, place,
 * logo mitra, holder sertifikat) — perubahan admin di panel hilang saat
 * deploy berikutnya menjalankan seed ulang sesuai DEPLOY.md.
 *
 * Kontrak sesudah fix: seeder katalog (Programs, Certificates, Partners)
 * menolak jalan di `app.env=production` kecuali opt-in eksplisit
 * `ALLOW_PROD_SEED=true` (config `dmi.allow_prod_seed`). AdminSeeder
 * dikecualikan: deploy pertama di server kosong membutuhkannya, dan ia
 * sudah idempoten + teraudit (OrchAdminSeederAuditDeltaTest).
 *
 * RED di HEAD e453b5a: di production ketiga seeder tetap menulis.
 */
class OrchProdSeedGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        config(['app.env' => 'testing', 'dmi.allow_prod_seed' => false]);
        parent::tearDown();
    }

    private function asProduction(bool $allow = false): void
    {
        config(['app.env' => 'production', 'dmi.allow_prod_seed' => $allow]);
    }

    public function test_catalog_seeders_do_nothing_in_production_without_opt_in(): void
    {
        $this->asProduction(false);

        $this->seed(ProgramsSeeder::class);
        $this->seed(CertificatesSeeder::class);
        $this->seed(PartnersSeeder::class);

        $this->assertSame(0, Program::query()->count(), 'ProgramsSeeder menulis di production tanpa opt-in.');
        $this->assertSame(0, Certificate::query()->count(), 'CertificatesSeeder menulis di production tanpa opt-in.');
        $this->assertSame(0, Partner::query()->count(), 'PartnersSeeder menulis di production tanpa opt-in.');
    }

    public function test_catalog_seeders_run_in_production_with_opt_in(): void
    {
        $this->asProduction(true);

        $this->seed(ProgramsSeeder::class);

        $this->assertGreaterThan(0, Program::query()->count(), 'ALLOW_PROD_SEED=true harus mengizinkan seed katalog di production.');
    }

    public function test_admin_seeder_still_runs_in_production(): void
    {
        $this->asProduction(false);
        $_ENV['ADMIN_EMAIL'] = 'prod.admin@gmail.com';
        $_ENV['ADMIN_PASSWORD'] = 'SandiProdYangKuat123';
        $_ENV['ADMIN_FORCE_UPDATE'] = 'false';

        try {
            $this->seed(AdminSeeder::class);
        } finally {
            unset($_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_PASSWORD'], $_ENV['ADMIN_FORCE_UPDATE']);
        }

        $this->assertDatabaseHas('users', ['email' => 'prod.admin@gmail.com']);
        $this->assertDatabaseHas('admins', ['email' => 'prod.admin@gmail.com']);
    }

    public function test_catalog_seeders_still_run_outside_production(): void
    {
        config(['app.env' => 'local', 'dmi.allow_prod_seed' => false]);

        $this->seed(ProgramsSeeder::class);

        $this->assertGreaterThan(0, Program::query()->count());
    }
}

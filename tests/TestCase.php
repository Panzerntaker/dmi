<?php

namespace Tests;

use Database\Seeders\CertificatesSeeder;
use Database\Seeders\PartnersSeeder;
use Database\Seeders\ProgramsSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Test base.
 *
 * ValidateCsrfToken TIDAK dikecualikan di sini: API berjalan stateless (Bearer
 * token) tanpa middleware statefulApi, sehingga request API memang tidak
 * menyentuh CSRF. Bila ada test API yang gagal 419, itu bug nyata yang harus
 * diperbaiki di aplikasi — bukan diredam di test harness.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * Seed katalog program, daftar mitra + registry sertifikat (tanpa akun admin).
     */
    protected function seedCatalog(): void
    {
        $this->seed(ProgramsSeeder::class);
        $this->seed(CertificatesSeeder::class);
        $this->seed(PartnersSeeder::class);
    }
}

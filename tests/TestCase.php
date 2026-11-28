<?php

namespace Tests;

use Database\Seeders\CertificatesSeeder;
use Database\Seeders\ProgramsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    }

    /**
     * Seed katalog program + registry sertifikat (tanpa akun admin).
     */
    protected function seedCatalog(): void
    {
        $this->seed(ProgramsSeeder::class);
        $this->seed(CertificatesSeeder::class);
    }
}

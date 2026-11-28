<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Urutan penting: admin dulu (agar user admin tersedia untuk referensi),
     * lalu program, lalu sertifikat.
     */
    public function run(): void
    {
        $this->call([
            AdminSeeder::class,
            ProgramsSeeder::class,
            CertificatesSeeder::class,
            PartnersSeeder::class,
        ]);
    }
}

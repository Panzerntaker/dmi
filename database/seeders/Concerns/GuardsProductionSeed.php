<?php

namespace Database\Seeders\Concerns;

/**
 * Penjaga seeder katalog di production (TODO100 #76).
 *
 * Seeder katalog menimpa metadata operasional dari JSON seed / config
 * bawaan memakai updateOrInsert. Tidak ada delete (idempotensi FK/seats/
 * status sertifikat sudah terbukti di SeederIdempotenceTest), tetapi
 * perubahan admin di panel produksi — judul, harga, mode, tempat, logo
 * mitra, holder — hilang setiap `db:seed` deploy dijalankan ulang.
 *
 * Maka di production seeder katalog TIDAK jalan kecuali opt-in eksplisit
 * `ALLOW_PROD_SEED=true` (`dmi.allow_prod_seed`), yang memang dibutuhkan
 * untuk bootstrap server kosong. AdminSeeder sengaja TIDAK memakai trait
 * ini: deploy pertama membutuhkannya dan ia sudah idempoten + teraudit.
 */
trait GuardsProductionSeed
{
    /**
     * true bila seeder ini boleh menulis pada environment sekarang.
     */
    protected function seedAllowedHere(): bool
    {
        if ((string) config('app.env', 'production') !== 'production') {
            return true;
        }

        if ((bool) config('dmi.allow_prod_seed', false)) {
            return true;
        }

        $this->command?->warn(
            static::class.' dilewati di production: seed katalog akan menimpa perubahan panel.'
            .' Untuk bootstrap awal set ALLOW_PROD_SEED=true di .env, jalankan seed, lalu matikan lagi.'
        );

        return false;
    }
}

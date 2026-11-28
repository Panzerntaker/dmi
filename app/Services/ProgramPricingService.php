<?php

namespace App\Services;

use App\Models\Program;

/**
 * Sumber tunggal perhitungan biaya pendaftaran.
 *
 * Frontend mengirim `totalPrice` di body, tetapi nilai itu TIDAK PERNAH dipercaya:
 * server selalu menghitung ulang dari kolom `programs.price` di database.
 */
class ProgramPricingService
{
    public function computeTotalPrice(Program $program): int
    {
        $price = (int) $program->price;

        // Konsistensi komponen: feeUji + feeLatih harus sama dengan price bila diisi.
        $feeUji = (int) $program->fee_uji;
        $feeLatih = (int) $program->fee_latih;
        $componentSum = $feeUji + $feeLatih;

        if ($price <= 0 && $componentSum > 0) {
            return $componentSum;
        }

        return max(0, $price);
    }
}

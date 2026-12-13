<?php

namespace Tests\Feature;

use App\Services\CertificateBundleService;
use Tests\TestCase;

class OrchWave36CsvCellHardeningTest extends TestCase
{
    public function test_csv_cell_prefixes_c1_control_led_formula(): void
    {
        $bundles = app(CertificateBundleService::class);

        foreach (["\u{0080}=cmd", "\u{0081}=cmd", "\u{009F}=cmd", "\u{0085}=cmd"] as $cell) {
            $this->assertSame("'".$cell, $bundles->csvCell($cell), 'sel C1-led harus ter-prefix');
        }
    }

    public function test_csv_cell_prefixes_tab_newline_mid_cell_formula(): void
    {
        $bundles = app(CertificateBundleService::class);

        foreach (["a\t=cmd", "a\n=cmd", "a\r=cmd", "kata\t@SUM(A1)"] as $cell) {
            $this->assertSame("'".$cell, $bundles->csvCell($cell), 'sel mid-cell tab/newline harus ter-prefix');
        }
    }

    public function test_csv_cell_safe_cells_unchanged(): void
    {
        $bundles = app(CertificateBundleService::class);

        foreach (['Halo dunia', 'a;b saja teks', 'nama; kota', 'dua kata biasa', "baris\nteks biasa"] as $safe) {
            $this->assertSame($safe, $bundles->csvCell($safe), 'sel aman berubah: '.str_replace("\n", '\n', $safe));
        }
    }
}

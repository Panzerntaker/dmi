<?php

namespace Tests\Feature;

use App\Services\CertificateBundleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrchWave34BackendSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_cell_prefixes_delimiter_led_formula_cells(): void
    {
        $svc = app(CertificateBundleService::class);

        // W34-SEC-02: di locale pemisah ';' (atau ','), sel " ;=cmd" terbelah
        // menjadi sel kedua "=cmd" yang dieksekusi spreadsheet. Sel yang
        // diawali pemisah lalu trigger formula wajib ter-prefix kutip.
        foreach ([' ;=cmd', ';=cmd', ' ;+cmd', ',=cmd', ' ,-cmd'] as $value) {
            $this->assertSame("'".$value, $svc->csvCell($value), 'Sel pemisah+formula wajib ter-prefix: '.$value);
        }

        // Bukan formula: teks biasa dengan pemisah di tengah tidak berubah.
        $this->assertSame('halo; dunia', $svc->csvCell('halo; dunia'));
        $this->assertSame('nama, lengkap', $svc->csvCell('nama, lengkap'));
        // W37: diawali kutip lalu formula juga wajib ter-prefix —
        // menyelaraskan dengan kelas defense-depth W35/W36 (parser mentah
        // tanpa quoting tetap mengeksekusi). Kontrak W34 lama terbalik.
        $this->assertSame('\'"=cmd', $svc->csvCell('"=cmd'));
    }

    public function test_export_row_cap_counts_with_take_before_full_traversal(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Web/RegistrationAdminController.php'));
        $exportPos = strpos($src, 'function exportRegistrations');
        $segment = substr($src, $exportPos, 6000);

        // W34-BE-02: count pendahuluan harus dibatasi take(MAX+1), BUKAN
        // traversal penuh $rows->count() sebelum cap dievaluasi.
        $this->assertStringContainsString('take(self::MAX_EXPORT_ROWS + 1)', $segment);
        $this->assertStringContainsString('streamDownload', $segment);
        $takePos = strpos($segment, 'take(self::MAX_EXPORT_ROWS + 1)');
        $countPos = strpos($segment, '$count >');
        $streamPos = strpos($segment, 'streamDownload');
        $this->assertNotFalse($takePos);
        $this->assertNotFalse($countPos);
        $this->assertLessThan($countPos, $takePos, 'Count harus dibatasi take() sebelum evaluasi cap.');
        $this->assertLessThan($streamPos, $countPos, 'Cap dievaluasi sebelum stream.');
        // Stream tetap memakai $rows penuh (bukan hasil take).
        $this->assertStringContainsString('writeCsv($out, $rows)', $segment);
    }

    public function test_deploy_script_restores_cleanup_trap_after_recovery_trap_removed(): void
    {
        $src = file_get_contents(base_path('deploy/deploy.sh'));

        // W34-BE-03: sesudah trap recover_app dimatikan, trap cleanup pertama
        // WAJIB dipasang ulang — kegagalan smoke (die) tidak boleh
        // meninggalkan $WORK. `trap - EXIT` polos = residu bocor.
        $this->assertStringContainsString("trap 'rm -rf \"\$WORK\"' EXIT\n\n\nsay \"6. Smoke test\"", $src);
        $this->assertStringNotContainsString("trap - EXIT\n\n\nsay \"6. Smoke test\"", $src);
    }

    public function test_program_quick_paths_lock_batches_before_program(): void
    {
        $src = (string) preg_replace('/\s+/', ' ', file_get_contents(app_path('Http/Controllers/Web/ProgramAdminController.php')));

        // Jalur cepat harga: kunci batch SEBELUM program (W34-BE-01).
        $pricePos = strpos($src, "'fee_uji' => ['required'");
        $this->assertNotFalse($pricePos);
        $segment = substr($src, $pricePos, 1500);
        $batchPos = strpos($segment, "where('program_id', \$program->getKey()) ->orderBy('id') ->lockForUpdate()");
        $programPos = strpos($segment, '$locked = Program::query()');
        $this->assertNotFalse($batchPos, 'Jalur cepat harga harus mengunci batch dulu.');
        $this->assertNotFalse($programPos);
        $this->assertLessThan($programPos, $batchPos);

        // Toggle: pola sama.
        $togglePos = strpos($src, 'function toggleProgram');
        $this->assertNotFalse($togglePos);
        $segment = substr($src, $togglePos, 1200);
        $batchPos = strpos($segment, "where('program_id', \$id) ->orderBy('id') ->lockForUpdate()");
        $programPos = strpos($segment, '$locked = Program::query()');
        $this->assertNotFalse($batchPos, 'Toggle harus mengunci batch dulu.');
        $this->assertNotFalse($programPos);
        $this->assertLessThan($programPos, $batchPos);
    }

    public function test_partner_store_maps_duplicate_slug_race_to_validation(): void
    {
        foreach ([
            app_path('Http/Controllers/Web/PartnerAdminController.php'),
            app_path('Http/Controllers/Api/PartnerController.php'),
        ] as $path) {
            $this->assertFileExists($path);
            $src = file_get_contents($path);
            $this->assertStringContainsString('catch (QueryException $e)', $src, $path.' wajib menangkap race duplikat slug.');
            $this->assertStringContainsString('Duplicate entry', $src, $path);
            $this->assertStringContainsString('UNIQUE constraint', $src, $path);
            $this->assertStringContainsString('ValidationException', $src, $path);
        }
    }
}

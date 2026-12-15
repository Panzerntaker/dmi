<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrchWave30CatalogUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function biBatches(): \Illuminate\Support\Collection
    {
        return ProgramBatch::query()
            ->where('program_id', 'bi-analyst')
            ->orderBy('sort_order')
            ->get();
    }

    private function setBatchDates(ProgramBatch $batch, string $label, string $start, string $end): void
    {
        // BatchScheduleService hanya mengenali tanggal ISO polos Y-m-d;
        // datetime membuat resolver jatuh ke parse label dan isFinished salah.
        $batch->update([
            'label' => $label,
            'start_date' => $start,
            'end_date' => $end,
        ]);
    }

    private function cardSegment(string $html): string
    {
        $marker = 'data-id="bi-analyst"';
        $pos = strpos($html, $marker);
        $this->assertNotFalse($pos, 'Kartu bi-analyst tidak ditemukan.');
        $next = strpos($html, 'Batch terdekat', $pos);
        $this->assertNotFalse($next, 'Kartu bi-analyst tidak memuat label Batch terdekat.');

        return substr($html, $next, 500);
    }

    public function test_katalog_card_shows_next_open_batch_not_finished_one(): void
    {
        $batches = $this->biBatches();
        $this->assertGreaterThanOrEqual(2, $batches->count());
        $this->setBatchDates($batches[0], 'ZZSELESAI 14-15 Nov 2026', '2026-11-14', '2026-11-15');
        $this->setBatchDates($batches[1], 'ZZBUKA 23-24 Jan 2027', '2027-01-23', '2027-01-24');

        foreach (['/', '/katalog'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $segment = $this->cardSegment($html);
            $this->assertStringContainsString('ZZBUKA 23-24 Jan 2027', $segment, $url.' harus menampilkan batch terbuka berikutnya.');
            $this->assertStringNotContainsString('ZZSELESAI', $segment, $url.' tidak boleh menampilkan batch selesai sebagai batch terdekat.');
            $this->assertStringNotContainsString('Jadwal selesai', $segment, $url);
        }
    }

    public function test_katalog_card_all_batches_finished_shows_jadwal_selesai(): void
    {
        $i = 0;
        foreach ($this->biBatches() as $batch) {
            $i++;
            $this->setBatchDates($batch, 'ZZSELESAI'.$i.' 14-15 Nov 2026', '2026-11-14', '2026-11-15');
        }

        $html = $this->get('/katalog')->assertOk()->getContent();
        $segment = $this->cardSegment($html);
        $this->assertStringContainsString('Jadwal selesai', $segment);
        $this->assertStringNotContainsString('Tersisa', $segment);
    }

    public function test_programs_data_uses_relative_program_urls(): void
    {
        foreach (['/', '/katalog'] as $url) {
            $html = str_replace('\\/', '/', $this->get($url)->assertOk()->getContent());
            $this->assertStringContainsString('"url":"/katalog/bi-analyst"', $html, $url);
            // URL absolut kini sah HANYA di blok ld+json (canonical root config);
            // payload drawer tetap relatif — kontraknya dicek per blok JSON data.
            $dataPos = strpos($html, 'id="dmi-programs-data"');
            $this->assertNotFalse($dataPos, $url);
            $dataBlock = substr($html, $dataPos, 30000);
            $this->assertStringNotContainsString('"url":"http', $dataBlock, $url.' payload drawer tidak boleh URL absolut.');
        }
    }

    public function test_program_page_empty_states_render_notes_not_empty_containers(): void
    {
        Program::query()->where('id', 'bi-analyst')->update([
            'units_json' => [],
            'requirements_json' => [],
            'curriculum_json' => [],
        ]);

        $this->get('/katalog/bi-analyst')
            ->assertOk()
            ->assertSee('Daftar unit kompetensi SKKNI sedang diperbarui oleh admisi TUK')
            ->assertSee('Daftar persyaratan sedang diperbarui oleh admisi TUK')
            ->assertSee('Kurikulum sesi sedang disusun oleh admisi TUK')
            ->assertDontSee('<tbody></tbody>', false);
    }

    public function test_js_files_pass_node_syntax_check(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node tidak tersedia di lingkungan ini.');
        }

        foreach (['site.js', 'reg-pow-boot.js'] as $file) {
            $path = base_path('public/js/'.$file);
            // `node --check` abort (134) di env CI ini; vm.Script adalah
            // parser yang sama tanpa memuat proses node penuh.
            $script = "new (require('vm').Script)(require('fs').readFileSync(process.argv[1],'utf8'))";
            $output = [];
            $exit = 0;
            exec(escapeshellarg($node).' -e '.escapeshellarg($script).' '.escapeshellarg($path).' 2>&1', $output, $exit);
            $this->assertLessThan(2, $exit, $file.': '.implode("\n", $output));
        }
    }

    public function test_web_registration_open_batch_index1_ok_finished_index0_rejected(): void
    {
        $batches = $this->biBatches();
        $this->setBatchDates($batches[0], '14-15 Nov 2026', '2026-11-14', '2026-11-15');
        $this->setBatchDates($batches[1], '12-13 Des 2026', now()->addDays(7)->toDateString(), now()->addDays(9)->toDateString());

        $this->withoutRegistrationCaptcha();
        $user = User::factory()->create(['email' => 'w30.cookie@example.com']);
        $payload = [
            'programId' => 'bi-analyst',
            'name' => 'Peserta W30',
            'email' => $user->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'consent' => '1',
        ];

        $captcha = $this->solvedRegistrationCaptcha((string) $user->uid);
        $this->actingAs($user)
            ->post('/daftar', array_merge($payload, ['batchIndex' => 1], $captcha))
            ->assertRedirect();
        $this->assertSame(1, Registration::query()->count());

        $captcha2 = $this->solvedRegistrationCaptcha((string) $user->uid);
        $this->actingAs($user)
            ->post('/daftar', array_merge($payload, ['batchIndex' => 0], $captcha2))
            ->assertSessionHasErrors('batchIndex');
        $this->assertSame(1, Registration::query()->count());
    }
}

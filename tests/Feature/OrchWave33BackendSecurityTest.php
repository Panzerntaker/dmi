<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\User;
use App\Services\CertificateBundleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrchWave33BackendSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_cell_prefixes_invisible_bidi_and_format_marks_before_formula(): void
    {
        $svc = app(CertificateBundleService::class);

        foreach (["\u{200E}=cmd", "\u{200F}=cmd", "\u{2060}=cmd", "\u{00AD}=cmd", "\u{202E}=cmd", "\u{202A}=cmd"] as $value) {
            $this->assertSame("'".$value, $svc->csvCell($value), 'Sel diawali marka tak-tampak + formula wajib ter-prefix.');
        }

        $this->assertSame('nama biasa', $svc->csvCell('nama biasa'));
        $this->assertSame('a=b', $svc->csvCell('a=b'));
    }

    public function test_api_login_token_is_scoped_by_role(): void
    {
        $member = User::factory()->create([
            'email' => 'member-w33@gmail.com',
            'password' => 'password-w33-member',
        ]);
        $admin = User::factory()->create([
            'email' => 'admin-w33@gmail.com',
            'password' => 'password-w33-admin',
            'role' => User::ROLE_ADMIN,
        ]);
        \App\Models\Admin::create([
            'uid' => $admin->uid,
            'email' => $admin->email,
            'label' => 'Admin W33',
            'added_by' => 'test',
        ]);

        $memberRes = $this->postJson('/api/auth/login', [
            'email' => 'member-w33@gmail.com', 'password' => 'password-w33-member',
        ])->assertOk();
        $memberToken = $member->tokens()->latest('id')->first();
        $this->assertNotNull($memberToken);
        $this->assertSame(['member'], $memberToken->abilities);
        $this->assertTrue($memberToken->can('member'));
        $this->assertFalse($memberToken->can('admin'));

        $this->postJson('/api/auth/login', [
            'email' => 'admin-w33@gmail.com', 'password' => 'password-w33-admin',
        ])->assertOk();
        $adminToken = $admin->tokens()->latest('id')->first();
        $this->assertNotNull($adminToken);
        $this->assertSame(['*'], $adminToken->abilities);
        $this->assertTrue($adminToken->can('admin'));
    }

    public function test_program_update_lock_order_is_batches_before_program_web_and_api(): void
    {
        $norm = fn (string $s): string => (string) preg_replace('/\s+/', ' ', $s);

        $web = $norm(file_get_contents(app_path('Http/Controllers/Web/ProgramAdminController.php')));
        $updatePos = strpos($web, 'function updateProgram');
        $segment = substr($web, $updatePos, 9000);
        $batchPos = strpos($segment, "where('program_id', \$program->getKey()) ->orderBy('id') ->lockForUpdate()");
        $programPos = strpos($segment, '$lockedProgram = Program::query()');
        $this->assertNotFalse($batchPos, 'Web update program harus mengunci batch.');
        $this->assertNotFalse($programPos);
        $this->assertLessThan($programPos, $batchPos, 'Web update program: batch wajib dikunci sebelum program (selaras intake).');

        $api = $norm(file_get_contents(app_path('Http/Controllers/Api/ProgramController.php')));
        $updatePos = strpos($api, 'function update(');
        $segment = substr($api, $updatePos, 5000);
        $batchPos = strpos($segment, "where('program_id', \$program->getKey()) ->orderBy('id') ->lockForUpdate()");
        $programPos = strpos($segment, '$locked = Program::query()');
        $this->assertNotFalse($batchPos, 'API update program harus mengunci batch sebelum program.');
        $this->assertNotFalse($programPos);
        $this->assertLessThan($programPos, $batchPos, 'API update program: batch wajib dikunci sebelum program (selaras intake).');
    }

    public function test_deletion_guard_locks_batches_before_recheck(): void
    {
        $src = (string) preg_replace('/\s+/', ' ', file_get_contents(app_path('Services/ProgramDeletionGuard.php')));
        $deletePos = strpos($src, 'function delete(');
        $segment = substr($src, $deletePos);
        $batchPos = strpos($segment, "where('program_id', \$program->getKey()) ->orderBy('id') ->lockForUpdate()");
        $programPos = strpos($segment, '$locked = Program::query()');
        $recheckPos = strpos($segment, 'canDelete($locked)');
        $this->assertNotFalse($batchPos, 'Guard delete harus mengunci batch program lebih dulu.');
        $this->assertNotFalse($programPos);
        $this->assertNotFalse($recheckPos);
        $this->assertLessThan($programPos, $batchPos, 'Guard: batch sebelum program.');
        $this->assertLessThan($recheckPos, $batchPos, 'Guard: lock batch sebelum recheck canDelete.');
    }

    public function test_inquiry_status_update_uses_retry_transaction_and_row_lock(): void
    {
        foreach ([
            app_path('Http/Controllers/Web/InquiryAdminController.php'),
            app_path('Http/Controllers/Api/InquiryController.php'),
        ] as $path) {
            $src = file_get_contents($path);
            $this->assertStringContainsString('DbRetry::run', $src, $path.' wajib memakai DbRetry.');
            $this->assertStringContainsString('DB::transaction', $src, $path.' wajib transaksional.');
            $this->assertStringContainsString('lockForUpdate()', $src, $path.' wajib lockForUpdate.');
        }
    }

    public function test_program_store_duplicate_race_maps_to_validation_not_500(): void
    {
        foreach ([
            app_path('Http/Controllers/Web/ProgramAdminController.php'),
            app_path('Http/Controllers/Api/ProgramController.php'),
        ] as $path) {
            $src = file_get_contents($path);
            $this->assertStringContainsString('catch (QueryException $e)', $src, $path.' wajib menangkap race unique-id.');
            $this->assertStringContainsString('Duplicate entry', $src, $path.' wajib memetakan Duplicate entry.');
            $this->assertStringContainsString('UNIQUE constraint', $src, $path.' wajib memetakan UNIQUE constraint (SQLite).');
        }
    }

    public function test_registration_export_caps_rows_before_streaming(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Web/RegistrationAdminController.php'));
        $exportPos = strpos($src, 'function exportRegistrations');
        $segment = substr($src, $exportPos, 5000);
        $this->assertStringContainsString('MAX_EXPORT_ROWS', $segment);
        $this->assertStringContainsString('private const MAX_EXPORT_ROWS = 5000', $src);
        $this->assertStringContainsString('ValidationException::withMessages', $segment);
        $countPos = strpos($segment, '$count >');
        $streamPos = strpos($segment, 'streamDownload');
        $this->assertNotFalse($countPos);
        $this->assertNotFalse($streamPos);
        $this->assertLessThan($streamPos, $countPos, 'Cap ekspor harus dicek sebelum streamDownload.');
    }

    public function test_deploy_script_cleans_work_on_recovery_and_success_paths(): void
    {
        $src = file_get_contents(base_path('deploy/deploy.sh'));
        $recoverPos = strpos($src, 'recover_app()');
        $recoverEnd = strpos($src, "\ntrap recover_app EXIT", $recoverPos);
        $recover = substr($src, $recoverPos, $recoverEnd - $recoverPos);
        $this->assertStringContainsString('rm -rf "$WORK"', $recover, 'recover_app wajib membersihkan $WORK.');

        // Jalur sukses: rm $WORK harus ada SESUDAH step 7 (nginx.conf masih
        // dibaca dari $WORK) — posisinya di ekor file, bukan sebelum trap - EXIT.
        $tail = substr($src, -700);
        $this->assertStringContainsString('rm -rf "$WORK"', $tail, 'Jalur sukses wajib membersihkan $WORK di akhir skrip (sesudah step nginx).');
    }

    public function test_public_api_programs_index_uses_short_server_cache(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/Api/ProgramController.php'));
        $indexPos = strpos($src, 'function index(');
        $segment = substr($src, $indexPos, 2500);
        $this->assertStringContainsString('Cache::remember', $segment);
        $this->assertStringContainsString('API_PROGRAMS_CACHE_KEY', $segment);
        $this->assertStringContainsString('if (! $includeInactive)', $segment, 'Varian includeInactive tidak boleh memakai cache publik.');
    }
}

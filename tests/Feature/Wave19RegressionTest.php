<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\User;
use App\Services\AuthFlowService;
use App\Services\CertificateBundleService;
use App\Support\LoginLockout;
use App\Support\MailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regresi Wave 19 (tutup sisa VERIFIED wave-18: F2 TOCTOU lockout,
 * F3 oracle/500 hash, F4 refund terikat reservasi, L3-3b streaming bundle).
 */
class Wave19RegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
        Cache::flush();
    }

    private function lockoutBucket(string $email): string
    {
        return 'login-fail:'.sha1(LoginLockout::normalizeEmail($email));
    }

    // F2: kegagalan #5 memasang kunci; kegagalan #6 dst TIDAK boleh
    // mereset penghitung lalu mengevaluasi sebagai kegagalan baru.
    // (Mekanisme konsisten yang bisa dibuktikan tanpa proses paralel:
    // setelah terkunci, registerFailure berurutan tidak boleh membuka
    // jendela evaluasi baru — status tetap locked selamanya dalam
    // jendela, dan counter tidak kembali ke 1.)
    public function test_failure_after_lock_does_not_restart_counter(): void
    {
        $email = 'burst@gmail.com';
        for ($i = 0; $i < LoginLockout::MAX_FAILURES; $i++) {
            LoginLockout::registerFailure($email);
        }
        $this->assertTrue(LoginLockout::isLocked($email));

        // Kegagalan tambahan (simulasi burst yang telat mencatat) harus
        // tetap terhitung di balik kunci — bukan restart ke 1.
        $n = LoginLockout::registerFailure($email);
        $this->assertGreaterThanOrEqual(LoginLockout::MAX_FAILURES, $n,
            'kegagalan sesudah kunci mereset penghitung (jendela evaluasi baru terbuka)');
        $this->assertTrue(LoginLockout::isLocked($email));
        $this->assertNull(Cache::get($this->lockoutBucket($email)),
            'counter tidak boleh hidup kembali di belakang kunci');
    }

    public function test_parallel_style_burst_is_capped_at_threshold_evaluations(): void
    {
        // Urutan yang meniru Poc5a lane-1 (arrival berurutan di check):
        // 12 kegagalan beruntun; evaluasi yang "lolos" = kegagalan yang
        // tercatat SEBELUM kunci terpasang, tidak boleh melebihi MAX.
        $email = 'burst2@gmail.com';
        $evaluated = 0;
        for ($i = 0; $i < 12; $i++) {
            if (LoginLockout::isLocked($email)) {
                break;
            }
            $evaluated++;
            LoginLockout::registerFailure($email);
        }
        $this->assertSame(LoginLockout::MAX_FAILURES, $evaluated);
        $this->assertTrue(LoginLockout::isLocked($email));
    }

    // F3: hash bcrypt di bawah driver argon2id tidak boleh melempar 500;
    // harus gagal generik seperti kredensial salah.
    public function test_login_with_foreign_driver_hash_fails_generic_not_500(): void
    {
        // forceCreate memicu cast 'hashed' yang menolak hash asing ->
        // DB::table langsung (data korup/legacy di DB memang bisa begini).
        \Illuminate\Support\Facades\DB::table('users')->insert([
            'uid' => 'w19-bcrypt',
            'display_name' => 'Bcrypt User',
            'email' => 'bcrypt@gmail.com',
            'password' => password_hash('RahasiaPanjang123', PASSWORD_BCRYPT, ['cost' => 4]),
            'role' => User::ROLE_MEMBER,
            'photo_url' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::query()->where('email', 'bcrypt@gmail.com')->first();

        $svc = app(AuthFlowService::class);
        $wrong = $svc->attemptLogin('bcrypt@gmail.com', 'salah-salah', '127.0.0.1');
        $this->assertSame('failed', $wrong['status']);

        // Kata sandi BENAR terhadap hash asing juga tidak boleh 500 atau
        // lolos: driver tak dikenal = gagal aman (akun perlu reset).
        $right = $svc->attemptLogin('bcrypt@gmail.com', 'RahasiaPanjang123', '127.0.0.1');
        $this->assertSame('failed', $right['status']);
        $this->assertNull($right['user']);
    }

    public function test_login_with_corrupt_hash_fails_generic_not_500(): void
    {
        // DB::table langsung: cast 'hashed' menolak nilai tak dikenal
        // saat create (data korup memang lahir di luar jalur create).
        \Illuminate\Support\Facades\DB::table('users')->insert([
            'uid' => 'w19-corrupt',
            'display_name' => 'Corrupt User',
            'email' => 'corrupt@gmail.com',
            'password' => 'bukan-hash-sama-sekali',
            'role' => User::ROLE_MEMBER,
            'photo_url' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $svc = app(AuthFlowService::class);
        $r = $svc->attemptLogin('corrupt@gmail.com', 'apa-saja-123', '127.0.0.1');
        $this->assertSame('failed', $r['status']);
    }

    // F4: refund hanya mengembalikan reservasi yang BELUM dikembalikan
    // (token sekali pakai). Refund tanpa reservasi = no-op.
    public function test_refund_without_reservation_is_noop(): void
    {
        config(['dmi.mail_daily_budget' => 5]);
        $budget = new MailBudget;
        $this->assertNotNull($budget->reserve());
        $this->assertSame(1, $budget->used());

        $other = new MailBudget;
        $other->refund();
        $other->refund();
        $this->assertSame(1, $budget->used(), 'refund tanpa token reservasi menggerus jatah sah');
    }

    public function test_reservation_token_refunds_exactly_once(): void
    {
        config(['dmi.mail_daily_budget' => 5]);
        $budget = new MailBudget;
        $this->assertNotNull($budget->reserve());
        $budget->refund();
        $this->assertSame(0, $budget->used());
        $budget->refund();
        $this->assertSame(0, $budget->used(), 'refund token yang sama dua kali tetap harus no-op');
    }

    // L3-3b: bundle diteruskan sebagai query lazy (bukan Collection get).
    public function test_bundle_accepts_lazy_query_and_output_intact(): void
    {
        Certificate::query()->delete();
        Certificate::forceCreate([
            'cert_id' => 'W19-CERT-0001',
            'holder' => 'Peserta Streaming',
            'scheme' => 'BI',
            'unit_group' => 'Unit',
            'issued' => '2026-01-01',
            'issued_label' => '1 Januari 2026',
            'valid_label' => '1 Januari 2029',
            'assessor' => 'Asesor Uji',
            'reg_bnsp' => 'REG-W19-1',
            'issued_by_uid' => 'w19-admin',
            'status' => Certificate::STATUS_ACTIVE,
        ]);

        $svc = app(CertificateBundleService::class);
        $query = Certificate::query()->orderByDesc('issued');
        $bundle = $svc->buildZipBundle($query, 'all', '', 'w19-admin');

        $this->assertFileExists($bundle['path']);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($bundle['path']));
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $this->assertSame(1, $manifest['count']);
        $this->assertSame('W19-CERT-0001', $manifest['certificates'][0]['certId']);
        $this->assertNotEmpty($manifest['certificates'][0]['digest']);
        $csv = $zip->getFromName('data.csv');
        $this->assertStringContainsString('W19-CERT-0001', $csv);
        $zip->close();
    }
}

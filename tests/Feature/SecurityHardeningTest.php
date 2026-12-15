<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresi untuk temuan audit keamanan 2026-11-29 (F-02 .. F-10).
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    public function test_csp_uses_nonce_and_drops_unsafe_inline_and_eval(): void
    {
        $response = $this->get('/')->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("script-src 'self' 'nonce-", $csp);
        $this->assertStringNotContainsString("'unsafe-inline';", $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $this->assertStringContainsString("connect-src 'self' https://challenges.cloudflare.com;", $csp);

        $html = $response->getContent();
        preg_match("/'nonce-([^']+)'/", $csp, $m);
        $this->assertNotEmpty($m[1] ?? '', 'Nonce CSP tidak ditemukan pada header.');
        $this->assertStringContainsString('nonce="'.$m[1].'"', $html);
    }

    public function test_auth_pages_are_not_cached_by_shared_proxies(): void
    {
        $this->get('/masuk')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_certificate_parameter_array_is_rejected_without_server_error(): void
    {
        $this->get('/verifikasi?cert[]=x')
            ->assertRedirect('/verifikasi')
            ->assertSessionHasErrors('cert');
    }

    public function test_overlong_certificate_parameter_is_rejected(): void
    {
        $this->get('/verifikasi?cert='.str_repeat('A', 65))
            ->assertRedirect('/verifikasi')
            ->assertSessionHasErrors('cert');
    }

    /**
     * AUTH380-06: selama kunci aktif, kata sandi BENAR pun ditolak.
     *
     * Kontrak lama melayani kredensial benar saat terkunci demi mencegah DoS
     * tertarget. Konsekuensinya brute force tetap dievaluasi dan setiap tebakan
     * memberi sinyal 200-vs-429 — cukup untuk mengetahui kapan kata sandi
     * benar ditemukan, walau akun sedang terkunci.
     *
     * Tradeoff diterima (steer AUTH380-06): orang yang tahu alamat email bisa
     * mengunci akun sementara. Mitigasi: jendela kunci 10 menit + limiter per
     * IP pada route login, dan pemulihan kata sandi tidak ikut terkunci.
     */
    public function test_account_is_locked_after_five_failed_logins(): void
    {
        $user = User::factory()->create([
            'email' => 'admin.uji@example.com',
            'password' => 'SandiBenar!2026',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/masuk', [
                'email' => $user->email,
                'password' => 'SalahTerus!'.$i,
            ])->assertSessionHasErrors('email');
        }

        // Lewati jendela throttle 1 menit agar penguncian akun yang diuji,
        // bukan limiter per-IP.
        $this->travel(61)->seconds();

        // Percobaan SALAH tetap ditahan selama kunci aktif...
        $this->post('/masuk', [
            'email' => $user->email,
            'password' => 'MasihSalah!2026',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // ...dan kredensial BENAR pun ditolak: kata sandi tidak dievaluasi
        // selama kunci, jadi tidak ada oracle 200-vs-429 per tebakan.
        $this->post('/masuk', [
            'email' => $user->email,
            'password' => 'SandiBenar!2026',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_registration_response_is_identical_for_new_and_existing_email(): void
    {
        User::factory()->create(['email' => 'sudah.ada@gmail.com']);

        $payload = [
            'name' => 'Peserta Uji',
            'password' => 'RahasiaAman1',
            'password_confirmation' => 'RahasiaAman1',
        ];

        $existing = $this->post('/daftar-akun', $payload + ['email' => 'sudah.ada@gmail.com']);
        $existing->assertRedirect('/masuk');
        $existing->assertSessionHas('status');
        $this->assertGuest();

        $baru = $this->post('/daftar-akun', $payload + ['email' => 'baru.uji@gmail.com']);
        $baru->assertRedirect('/masuk');
        $baru->assertSessionHas('status');
        $this->assertGuest();

        // Hanya email baru yang membuat akun; pesan & tujuan redirect sama.
        $this->assertSame(1, User::query()->where('email', 'baru.uji@gmail.com')->count());
    }

    public function test_registration_enforces_stronger_password_policy(): void
    {
        $this->post('/daftar-akun', [
            'name' => 'Peserta Lemah',
            'email' => 'lemah.uji@example.com',
            'password' => 'pendek',
            'password_confirmation' => 'pendek',
        ])->assertSessionHasErrors('password');
    }

    public function test_non_admin_admin_routes_are_not_found(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/admin')->assertNotFound();
        $this->actingAs($member)->get('/admin/sertifikat')->assertNotFound();
    }

    public function test_security_txt_is_served(): void
    {
        $this->get('/.well-known/security.txt')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
            ->assertSee('Contact: mailto:', false);
    }

    public function test_validation_messages_use_indonesian_locale(): void
    {
        $this->post('/masuk', ['email' => 'bukan-email', 'password' => ''])
            ->assertSessionHasErrors('email');

        $errors = session('errors')->getBag('default')->get('email');
        $this->assertStringContainsString('email', strtolower(implode(' ', $errors)));
        $this->assertStringNotContainsString('must be a valid email address', implode(' ', $errors));
    }

    /**
     * Setelan SQLite untuk konkurensi FPM.
     *
     * Tanpa WAL, satu penulis memblokir semua pembaca. Dengan sampai 24 worker
     * FPM di berkas yang sama, halaman yang membaca kuota batch akan mengantre
     * di belakang setiap penulisan pendaftaran/sesi.
     */
    public function test_sqlite_connection_uses_wal_and_busy_timeout(): void
    {
        $conn = config('database.connections.sqlite');

        $this->assertSame('WAL', strtoupper((string) $conn['journal_mode']));
        $this->assertGreaterThanOrEqual(10000, (int) $conn['busy_timeout'], 'busy_timeout terlalu pendek untuk burst FPM.');
        $this->assertSame('NORMAL', strtoupper((string) $conn['synchronous']));
    }

    /**
     * Transaksi SQLite harus BEGIN IMMEDIATE.
     *
     * Tanpa ini, dua pendaftar bersamaan menerima 500 "database is locked":
     * transaksi DEFERRED naik dari pembaca ke penulis saat UPDATE pertama dan
     * SQLite mengembalikan SQLITE_BUSY seketika, tanpa memberi kesempatan
     * busy_timeout untuk menunggu.
     */
    public function test_sqlite_connection_uses_immediate_transactions(): void
    {
        $this->assertInstanceOf(
            \App\Database\ImmediateSqliteConnection::class,
            \Illuminate\Support\Facades\DB::connection('sqlite'),
            'Koneksi sqlite tidak memakai ImmediateSqliteConnection.'
        );

        $this->assertSame('IMMEDIATE', strtoupper((string) config('database.connections.sqlite.transaction_mode')));
    }

    /**
     * Renderer tidak boleh punya jalur cadangan yang menghitung sendiri cap
     * integritas. Cap v2 adalah HMAC berkunci server; nilai karangan dari klien
     * tidak akan pernah cocok dan bisa dipakai menyajikan sertifikat tanpa cap
     * sah (forgery lewat pintu belakang).
     */
    public function test_certificate_renderer_never_fabricates_integrity_digest(): void
    {
        $renderer = (string) file_get_contents(public_path('js/cert-renderer.js'));

        $this->assertStringNotContainsString('sha256FallbackHex', $renderer, 'Fungsi SHA-256 cadangan masih ada di renderer.');
        $this->assertStringNotContainsString("subtle.digest('SHA-256'", $renderer, 'Renderer masih menghitung SHA-256 sendiri.');
        $this->assertStringContainsString('TIDAK TERSEDIA', $renderer, 'Cap yang tidak tersedia harus ditandai, bukan dikarang.');

        // Klien SPA lama sudah dihapus seluruhnya, jadi tidak ada lagi jalur
        // yang bisa membangun payload cap v1 di sisi peramban.
        $this->assertFileDoesNotExist(base_path('src/utils/crypto.ts'), 'Klien SPA lama kembali muncul.');
        $this->assertDirectoryDoesNotExist(public_path('dist'), 'Bundle SPA lama kembali muncul.');
    }

    /**
     * Namespace admin tidak boleh bisa dipetakan tanpa kredensial: path yang
     * ADA dan yang TIDAK ADA harus memberi status yang sama untuk tamu.
     */
    public function test_admin_namespace_does_not_leak_route_existence(): void
    {
        $existing = ['/admin', '/admin/sertifikat', '/admin/pendaftaran', '/admin/pesan'];
        $missing = ['/admin/pengaturan', '/admin/pengguna', '/admin/login', '/admin/zzz-acak'];

        $statuses = [];

        foreach (array_merge($existing, $missing) as $path) {
            $statuses[$path] = $this->get($path)->getStatusCode();
        }

        $this->assertSame([302], array_values(array_unique($statuses)), 'Status path admin berbeda-beda untuk tamu: '.json_encode($statuses));
    }

    /**
     * Method yang tidak terdaftar pada namespace admin API dibalas 404 (bukan
     * 405 + header Allow) supaya method tiap route tidak bocor sebelum auth.
     */
    public function test_admin_api_hides_allowed_methods_before_authentication(): void
    {
        $this->putJson('/api/admins')->assertStatus(404)->assertHeaderMissing('Allow');
        $this->options('/api/admins')->assertStatus(404);
        $this->putJson('/api/certificates/DMI-BNSP-2026-BI-0042-7QX9K2MA')->assertStatus(404);
    }

    /**
     * 405 tidak boleh membocorkan nama route / daftar method / header Allow.
     */
    public function test_method_not_allowed_response_does_not_disclose_routes(): void
    {
        $response = $this->putJson('/api/auth/login');

        $response->assertStatus(405);
        $response->assertJsonPath('message', 'Metode tidak didukung untuk sumber daya ini.');
        $body = (string) $response->getContent();

        $this->assertStringNotContainsString('Supported methods', $body);
        $this->assertStringNotContainsString('api/auth/login', $body);
        $this->assertFalse($response->headers->has('Allow'), 'Header Allow masih dikirim.');
    }

    /**
     * Renderer harus fail-closed: TERVERIFIKASI hanya untuk status active,
     * belum kedaluwarsa, dan cap 64-hex tersedia.
     */
    public function test_certificate_renderer_is_fail_closed_on_seal_status(): void
    {
        $renderer = (string) file_get_contents(public_path('js/cert-renderer.js'));

        $this->assertStringContainsString("cert.status === 'active'", $renderer);
        $this->assertStringContainsString('TIDAK TERVERIFIKASI', $renderer);
        $this->assertStringContainsString('SEGEL SERVER', $renderer);
        $this->assertStringNotContainsString("'TERVERIFIKASI'", $renderer);
        $this->assertStringContainsString('cert.validUntil', $renderer);
        $this->assertStringContainsString('cert.expired', $renderer);
        $this->assertStringContainsString('/verifikasi?cert=', $renderer);
    }

    /**
     * Email pribadi staf tidak boleh tercetak plaintext di beranda; panen
     * alamat lewat regex HTML harus gagal.
     */
    public function test_assessor_emails_are_not_rendered_in_plaintext(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        foreach ((array) config('dmi.personnel') as $person) {
            $email = (string) ($person['email'] ?? '');

            if ($email === '') {
                continue;
            }

            $this->assertStringNotContainsString($email, $html, 'Email staf tercetak plaintext: '.$email);
        }

        $this->assertStringContainsString('data-copy-b64=', $html);
    }
}

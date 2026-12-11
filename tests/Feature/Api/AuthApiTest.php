<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\AuthController;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_creates_account_with_uniform_response(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Peserta Baru',
            'email' => 'Peserta.Baru@Gmail.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ]);

        // Respons sengaja tidak memuat user/token: bentuk respons harus sama
        // dengan kasus email duplikat, kalau tidak perbedaannya jadi oracle.
        $response->assertCreated()->assertJsonStructure(['message']);
        $response->assertJsonMissingPath('token');
        $response->assertJsonMissingPath('user');

        $this->assertDatabaseHas('users', ['email' => 'peserta.baru@gmail.com', 'role' => 'member']);

        // Akun yang baru dibuat bisa langsung dipakai lewat endpoint login.
        $this->postJson('/api/auth/login', [
            'email' => 'peserta.baru@gmail.com',
            'password' => 'Rahasia123!',
        ])->assertOk()->assertJsonStructure(['user' => ['uid', 'email', 'displayName', 'role', 'emailVerified'], 'token']);
    }

    public function test_register_duplicate_email_response_is_indistinguishable(): void
    {
        User::factory()->create(['email' => 'ganda@gmail.com']);

        $payload = [
            'name' => 'Peserta Ganda',
            'email' => 'ganda@gmail.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ];

        $duplicate = $this->postJson('/api/auth/register', $payload);

        // Status dan body harus identik dengan pendaftaran yang berhasil.
        $duplicate->assertCreated()->assertJsonStructure(['message']);

        $fresh = $this->postJson('/api/auth/register', [
            'name' => 'Peserta Lain',
            'email' => 'lain@gmail.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ]);

        $this->assertSame(
            $fresh->getContent(),
            $duplicate->getContent(),
            'Body respons daftar untuk email duplikat berbeda dari email baru (oracle enumerasi).'
        );
        $this->assertSame($fresh->getStatusCode(), $duplicate->getStatusCode());
    }

    public function test_register_rejects_disposable_email_domains(): void
    {
        foreach (['orang@mailinator.com', 'orang@guerrillamail.com', 'orang@tempmail.net'] as $email) {
            $this->postJson('/api/auth/register', [
                'name' => 'Peserta Temp',
                'email' => $email,
                'password' => 'Rahasia123!',
                'password_confirmation' => 'Rahasia123!',
            ])->assertStatus(422)->assertJsonValidationErrors('email');
        }

        // Domain institusi / penyedia normal tetap diterima.
        $this->postJson('/api/auth/register', [
            'name' => 'Peserta Sah',
            'email' => 'peserta.sah@gmail.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ])->assertCreated();
    }

    public function test_register_rejects_password_confirmation_mismatch(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Peserta Salah',
            'email' => 'salah@example.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'BedaSekali456!',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_login_me_logout_cycle(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.com',
            'password' => 'Rahasia123!',
        ]);

        $login = $this->postJson('/api/auth/login', [
            'email' => 'login@example.com',
            'password' => 'Rahasia123!',
        ])->assertOk();

        $token = $login->json('token');
        $this->assertIsString($token);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.uid', $user->uid)
            ->assertJsonPath('user.email', 'login@example.com');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')
            ->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::factory()->create(['email' => 'salahsandi@example.com', 'password' => 'Rahasia123!']);

        $this->postJson('/api/auth/login', [
            'email' => 'salahsandi@example.com',
            'password' => 'KataSandiSalah!',
        ])->assertStatus(422);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    /**
     * AUTH380-06: selama jendela kunci, TIDAK ADA kata sandi yang dievaluasi.
     *
     * Kontrak lama sengaja melayani kredensial benar saat terkunci untuk
     * mencegah DoS tertarget. Itu membuat brute force terdistribusi tetap
     * dievaluasi dan meninggalkan oracle 200-vs-429 per tebakan: penyerang tahu
     * kata sandi benar begitu balasannya 200, walau akun sedang terkunci.
     *
     * Tradeoff yang diterima (keputusan steer AUTH380-06): pemilik email yang
     * tahu alamat akun bisa mengunci akun orang lain untuk sementara. Mitigasi:
     * jendela kunci pendek (10 menit) + limiter per IP pada route login, dan
     * pemulihan kata sandi lewat jalur terpisah tidak ikut terkunci.
     */
    public function test_login_lockout_blocks_all_passwords_during_lockout(): void
    {
        $user = User::factory()->create(['email' => 'brute@example.com', 'password' => 'Rahasia123!']);

        // Lima kegagalan dari IP berbeda: limiter per IP tidak tercapai,
        // penghitung per akun yang mengunci (LoginLockout: 5 / 600 detik).
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$i])
                ->postJson('/api/auth/login', [
                    'email' => 'brute@example.com',
                    'password' => 'SalahTerus!',
                ])->assertStatus(422);
        }

        // Percobaan SALAH berikut ditahan...
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson('/api/auth/login', [
                'email' => 'brute@example.com',
                'password' => 'SalahTerus!',
            ])->assertStatus(429);

        // ...dan kredensial BENAR pun ditahan: kata sandi tidak dievaluasi
        // selama kunci aktif, jadi tidak ada oracle 200-vs-429.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/auth/login', [
                'email' => 'brute@example.com',
                'password' => 'Rahasia123!',
            ])->assertStatus(429);

        $this->assertSame(0, $user->tokens()->count(), 'Login berhasil saat lockout aktif.');
    }

    public function test_forgot_password_does_not_leak_account_existence(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'ada@example.com'])->assertOk();
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'tidak.ada@example.com'])->assertOk();

        $this->assertSame($known->json('message'), $unknown->json('message'));
    }

    public function test_resend_verification_is_noop_for_verified_account(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/resend-verification')
            ->assertOk()
            ->assertJsonStructure(['message']);
    }

    public function test_login_takes_similar_time_for_unknown_email(): void
    {
        // Anti-enumerasi berbasis waktu: email tak terdaftar harus tetap
        // menjalankan satu verifikasi argon2id (dummy hash), bukan langsung
        // menolak. Tanpa ini selisihnya lebih dari satu detik.
        $existing = User::factory()->create(['password' => \Illuminate\Support\Facades\Hash::make('Str0ngPass!7781')]);

        $timeFor = function (string $email) {
            $start = hrtime(true);
            $this->postJson('/api/auth/login', [
                'email' => $email,
                'password' => 'salah-total-123',
            ])->assertStatus(422);
            return (hrtime(true) - $start) / 1_000_000;
        };

        $known = $timeFor($existing->email);
        $unknown = $timeFor('tidak-ada-'.uniqid().'@example.com');

        // Toleransi lebar: yang diuji adalah "tidak ada jalan pintas instan",
        // bukan konstanta waktu yang presisi.
        $this->assertGreaterThan(
            0.4,
            $unknown,
            'Login untuk email tak terdaftar kembali terlalu cepat (timing oracle).'
        );
        $this->assertLessThan(
            400,
            abs($known - $unknown),
            'Selisih waktu login email ada vs tidak ada terlalu besar.'
        );
    }

    /**
     * Invarian yang mudah rusak tanpa terasa: konstanta DUMMY_HASH harus
     * memakai parameter argon2id yang SAMA dengan config/hashing.php.
     *
     * Kalau biaya hash diturunkan (mis. m=65536 -> m=19456) tetapi DUMMY_HASH
     * tidak ikut diperbarui, jalur "email tidak terdaftar" menjadi jauh lebih
     * lambat daripada jalur normal — timing oracle terbuka kembali, justru
     * sebagai efek samping dari penghematan RAM. Sebaliknya, kalau DUMMY_HASH
     * lebih murah daripada hash tersimpan, email asing terdeteksi dari cepatnya
     * respons. Uji ini mengunci keduanya.
     */
    public function test_dummy_hash_cost_matches_configured_cost(): void
    {
        // Wave-12 lane 2: DUMMY_HASH kini satu salinan terpusat di
        // AuthFlowService (dulu dua salinan controller) — invarian biaya
        // yang sama, lokasi dibaca dari service.
        $dummy = \App\Services\AuthFlowService::DUMMY_HASH;

        $this->assertIsString($dummy);
        $this->assertStringStartsWith('$argon2id$', $dummy, 'DUMMY_HASH bukan argon2id.');

        preg_match('/m=(\d+),t=(\d+),p=(\d+)/', $dummy, $m);

        $this->assertSame(
            (int) config('hashing.argon.memory'),
            (int) ($m[1] ?? 0),
            'Parameter memory DUMMY_HASH tidak sama dengan config hashing.argon.memory.'
        );
        $this->assertSame(
            (int) config('hashing.argon.time'),
            (int) ($m[2] ?? 0),
            'Parameter time DUMMY_HASH tidak sama dengan config hashing.argon.time.'
        );
        $this->assertSame(
            (int) config('hashing.argon.threads'),
            (int) ($m[3] ?? 0),
            'Parameter threads DUMMY_HASH tidak sama dengan config hashing.argon.threads.'
        );
    }

    public function test_stored_hash_is_rehashed_to_current_cost_on_login(): void
    {
        // Hash lama berbiaya tinggi (m=65536,t=4) tetap bisa diverifikasi, tetapi
        // setelah login sukses harus dinaikkan ke biaya konfigurasi sekarang.
        $legacy = password_hash('Rahasia123!', PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost' => 4,
            'threads' => 1,
        ]);

        // Ditulis lewat query builder, bukan model: cast `hashed` menolak nilai
        // yang parameternya berbeda dari konfigurasi sekarang (RuntimeException),
        // sehingga hash warisan hanya bisa disimulasikan di lapisan DB.
        $user = User::factory()->create(['email' => 'lama@example.com']);
        User::query()->whereKey($user->getKey())->update(['password' => $legacy]);

        $this->postJson('/api/auth/login', [
            'email' => 'lama@example.com',
            'password' => 'Rahasia123!',
        ])->assertOk();

        $hash = (string) $user->fresh()->password;
        preg_match('/m=(\d+),t=(\d+)/', $hash, $m);

        $this->assertSame((int) config('hashing.argon.memory'), (int) ($m[1] ?? 0), 'Hash lama tidak di-rehash.');
        $this->assertSame((int) config('hashing.argon.time'), (int) ($m[2] ?? 0), 'Hash lama tidak di-rehash.');
    }

    /**
     * Reset kata sandi tidak boleh menjadi oracle keberadaan akun: token salah
     * untuk email yang ADA dan email yang TIDAK ADA harus memberi respons
     * identik (status, body, field).
     */
    public function test_reset_password_response_is_identical_for_existing_and_unknown_email(): void
    {
        User::factory()->create(['email' => 'ada.reset@example.com']);

        $known = $this->postJson('/api/auth/reset-password', [
            'token' => 'token-palsu',
            'email' => 'ada.reset@example.com',
            'password' => 'RahasiaBaru123',
            'password_confirmation' => 'RahasiaBaru123',
        ]);

        $unknown = $this->postJson('/api/auth/reset-password', [
            'token' => 'token-palsu',
            'email' => 'tidak.ada.reset@example.com',
            'password' => 'RahasiaBaru123',
            'password_confirmation' => 'RahasiaBaru123',
        ]);

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($known->json(), $unknown->json());
    }

    /**
     * Email allowlist yang belum diklaim TIDAK boleh mempromosikan akun baru
     * menjadi admin: kecocokan harus lewat uid.
     */
    public function test_allowlisted_email_without_matching_uid_does_not_grant_admin(): void
    {
        $user = User::factory()->create([
            'email' => 'belum.diklaim@example.com',
            'password' => 'Rahasia123!',
        ]);

        // Baris allowlist dengan email sama tetapi uid berbeda (email belum diklaim).
        Admin::query()->create([
            'uid' => 'usr_uid_lain_yang_tidak_cocok',
            'email' => 'belum.diklaim@example.com',
            'label' => 'Admin Belum Diklaim',
            'source' => 'phpunit',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'belum.diklaim@example.com',
            'password' => 'Rahasia123!',
        ])->assertOk();

        $this->assertSame(User::ROLE_MEMBER, $user->fresh()->role, 'Email allowlist mempromosikan akun tanpa uid yang cocok.');
    }

    /**
     * forgot-password tidak boleh membocorkan keberadaan akun ATAU status
     * throttle: email terdaftar yang diminta dua kali dulu membalas 429,
     * sedangkan email asing selalu 200.
     */
    public function test_forgot_password_response_is_identical_even_when_throttled(): void
    {
        User::factory()->create(['email' => 'ada.forgot@example.com']);

        $first = $this->postJson('/api/auth/forgot-password', ['email' => 'ada.forgot@example.com']);
        $second = $this->postJson('/api/auth/forgot-password', ['email' => 'ada.forgot@example.com']);
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'tidak.ada.forgot@example.com']);

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame(200, $unknown->getStatusCode());

        $this->assertSame($first->json(), $second->json());
        $this->assertSame($first->json(), $unknown->json());
    }
}

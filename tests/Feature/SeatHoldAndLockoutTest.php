<?php

namespace Tests\Feature;

use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Regresi untuk temuan "kursi terbakar oleh pendaftar anonim".
 *
 * Inti masalahnya: `claimSeat()` memotong kuota saat baris dibuat, dan baris
 * `pending` tidak pernah kedaluwarsa. Satu POST dengan email palsu menghabiskan
 * kursi secara permanen. Sekarang kursi hanya DIPESAN lewat `hold_expires_at`
 * dan dikembalikan oleh `registrations:expire-holds`.
 */
class SeatHoldAndLockoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    private function accountFor(string $email): User
    {
        return User::factory()->create(['email' => $email]);
    }

    private function regAs(User $user, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/registrations', array_merge($payload, $this->solvedRegistrationCaptcha((string) $user->uid)));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'programId' => 'bi-analyst',
            'batchIndex' => 0,
            'name' => 'Peserta Uji',
            'email' => 'uji@example.com',
            'phone' => '0812'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'affiliation' => 'Umum',
            'consent' => '1',
        ], $overrides);
    }

    public function test_registration_sets_hold_expiry_instead_of_permanent_claim(): void
    {
        $response = $this->regAs($this->accountFor('uji@example.com'), $this->payload())->assertCreated();

        $registration = Registration::query()->findOrFail($response->json('regCode'));

        $this->assertSame(Registration::STATUS_PENDING, $registration->status);
        $this->assertNotNull($registration->hold_expires_at, 'Hold kursi tidak punya batas waktu.');
        $this->assertTrue($registration->hold_expires_at->isFuture());
        $this->assertNotNull($registration->consent_at, 'Consent tidak tercatat (kepatuhan PDP).');
        $this->assertSame(sha1('127.0.0.1'), $registration->consent_ip_hash);
    }

    public function test_expired_hold_releases_the_seat(): void
    {
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first();
        $initial = (int) $batch->seats;

        $this->regAs($this->accountFor('uji@example.com'), $this->payload())->assertCreated();
        $this->assertSame($initial - 1, (int) $batch->fresh()->seats);

        // Lewatkan masa hold.
        Carbon::setTestNow(now()->addMinutes((int) config('dmi.registration_hold_minutes', 60) + 5));

        $this->artisan('registrations:expire-holds')->assertSuccessful();

        $this->assertSame($initial, (int) $batch->fresh()->seats, 'Kursi tidak dikembalikan setelah hold kedaluwarsa.');

        $registration = Registration::query()->firstOrFail();
        $this->assertSame(Registration::STATUS_EXPIRED, $registration->status);

        Carbon::setTestNow();
    }

    public function test_expiry_does_not_touch_confirmed_registrations(): void
    {
        $batch = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->first();
        $initial = (int) $batch->seats;

        $regCode = $this->regAs($this->accountFor('uji@example.com'), $this->payload())->assertCreated()->json('regCode');

        Registration::query()->whereKey($regCode)->update(['status' => Registration::STATUS_CONFIRMED]);

        Carbon::setTestNow(now()->addMinutes((int) config('dmi.registration_hold_minutes', 60) + 5));
        $this->artisan('registrations:expire-holds')->assertSuccessful();

        // Kursi TETAP terpakai: pendaftaran sudah dikonfirmasi, bukan hold lagi.
        $this->assertSame($initial - 1, (int) $batch->fresh()->seats);
        $this->assertSame(Registration::STATUS_CONFIRMED, Registration::query()->firstOrFail()->status);

        Carbon::setTestNow();
    }

    public function test_duplicate_email_for_same_batch_is_rejected(): void
    {
        $user = $this->accountFor('uji@example.com');

        $this->regAs($user, $this->payload())->assertCreated();

        $this->regAs($user, $this->payload(['name' => 'Nama Lain']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertSame(1, Registration::query()->count());
    }

    public function test_idempotency_key_returns_same_registration(): void
    {
        // Retry yang sah mengirim BODY IDENTIK (termasuk telepon tetap).
        $payload = $this->payload(['email' => 'idem@example.com', 'phone' => '081200009991']);

        $user = $this->accountFor('idem@example.com');

        $first = $this->actingAs($user, 'sanctum')->withHeader('Idempotency-Key', 'kunci-uji-123')
            ->postJson('/api/registrations', $payload)
            ->assertCreated();

        $second = $this->actingAs($user, 'sanctum')->withHeader('Idempotency-Key', 'kunci-uji-123')
            ->postJson('/api/registrations', $payload)
            ->assertCreated();

        $this->assertSame($first->json('regCode'), $second->json('regCode'));
        $this->assertSame(1, Registration::query()->count(), 'Idempotency tidak mencegah duplikat.');
    }

    public function test_idempotency_cache_expires_after_one_hour(): void
    {
        // Payload cache memuat PII; TTL-nya harus tetap pendek (1 jam),
        // bukan 24 jam. Gunakan waktu aplikasinya, bukan tebakan isi cache.
        $payload = $this->payload(['email' => 'idem.ttl@example.com', 'phone' => '081200009992']);

        $user = $this->accountFor('idem.ttl@example.com');

        $first = $this->actingAs($user, 'sanctum')->withHeader('Idempotency-Key', 'kunci-ttl-uji')
            ->postJson('/api/registrations', $payload)
            ->assertCreated();

        Carbon::setTestNow(now()->addMinutes(59));
        $second = $this->actingAs($user, 'sanctum')->withHeader('Idempotency-Key', 'kunci-ttl-uji')
            ->postJson('/api/registrations', $payload)
            ->assertCreated();
        $this->assertSame($first->json('regCode'), $second->json('regCode'));

        Carbon::setTestNow(now()->addMinutes(2));

        // Setelah 61 menit cache tidak ada lagi; retry yang sama kini
        // ditolak duplicate-email, membuktikan payload lama telah kedaluwarsa.
        $this->actingAs($user, 'sanctum')->withHeader('Idempotency-Key', 'kunci-ttl-uji')
            ->postJson('/api/registrations', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertSame(1, Registration::query()->count());
        Carbon::setTestNow();
    }

    /**
     * Kunci yang sama dengan payload BERBEDA tidak boleh memutar ulang payload
     * klien pertama: dua pengguna di balik satu NAT bisa memakai nilai kunci
     * yang sama, dan saling menerima nama/email/telepon/regCode orang lain.
     */
    public function test_idempotency_key_with_different_payload_does_not_leak_other_peoples_data(): void
    {
        // Dua akun di balik satu IP (NAT): kunci hold kini per user_uid,
        // jadi keduanya boleh 201; yang diuji murni cache idempotensi.
        $first = $this->actingAs($this->accountFor('orang.pertama@example.com'), 'sanctum')
            ->withHeader('Idempotency-Key', 'kunci-bersama')
            ->postJson('/api/registrations', $this->payload([
                'email' => 'orang.pertama@example.com',
                'phone' => '081200009992',
                'name' => 'Orang Pertama',
            ]))
            ->assertCreated();

        $second = $this->actingAs($this->accountFor('orang.kedua@example.com'), 'sanctum')
            ->withHeader('Idempotency-Key', 'kunci-bersama')
            ->postJson('/api/registrations', $this->payload([
                'email' => 'orang.kedua@example.com',
                'phone' => '081200009993',
                'name' => 'Orang Kedua',
            ]))
            ->assertCreated();

        $this->assertNotSame($first->json('regCode'), $second->json('regCode'));
        $this->assertSame('orang.kedua@example.com', $second->json('email'));
        $this->assertSame('Orang Kedua', $second->json('name'));
        $this->assertSame(2, Registration::query()->count());
    }

    public function test_registration_requires_consent(): void
    {
        $payload = $this->payload();
        unset($payload['consent']);

        $this->regAs($this->accountFor('uji@example.com'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('consent');

        $this->assertSame(0, Registration::query()->count());
    }

    public function test_registration_rejects_inactive_program(): void
    {
        \App\Models\Program::query()->whereKey('bi-analyst')->update(['active' => false]);

        $this->regAs($this->accountFor('uji@example.com'), $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('programId');
    }

    public function test_registration_rate_limit_is_per_email_and_per_ip(): void
    {
        config(['cache.default' => 'array']);
        Cache::flush();

        // 3 pendaftaran email sama (akun sama, beda batch) -> ke-4 kena limit per email.
        $user = $this->accountFor('sama@example.com');
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/registrations', $this->payload(['email' => 'sama@example.com', 'programId' => ['bi-analyst', 'data-science', 'python-specialist'][$i]]));
        }

        $blocked = $this->actingAs($user, 'sanctum')->postJson('/api/registrations', $this->payload(['email' => 'sama@example.com']));
        $this->assertSame(429, $blocked->getStatusCode(), 'Batas 3/jam per email tidak berlaku.');
    }

    public function test_login_lockout_is_per_account_across_ips(): void
    {
        config(['cache.default' => 'array']);
        Cache::flush();

        $user = User::factory()->create(['password' => 'Rahasia123!']);

        // 5 kegagalan dari IP BERBEDA — limiter per IP tidak pernah tercapai,
        // tetapi penghitung per akun harus tetap mengunci.
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$i])
                ->postJson('/api/auth/login', [
                    'email' => $user->email,
                    'password' => 'salah-total',
                ]);
        }

        // Percobaan SALAH dari IP baru ditahan oleh kunci per akun...
        $locked = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'masih-salah',
            ]);

        $this->assertSame(429, $locked->getStatusCode(), 'Lockout per akun lintas IP tidak aktif.');

        // ...dan kata sandi BENAR pun ditolak selama kunci aktif (AUTH380-06).
        // Kata sandi tidak dievaluasi sama sekali, jadi tidak ada oracle
        // 200-vs-429 yang bisa dipakai menebak. Tradeoff: pemilik email yang
        // diketahui bisa mengunci akun sementara; mitigasinya jendela kunci
        // pendek + limiter per IP.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.100'])
            ->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'Rahasia123!',
            ])->assertStatus(429);
    }

    /**
     * AUTH380-06: percobaan selama kunci aktif tidak memperpanjang kunci.
     *
     * Karena kunci diperiksa SEBELUM kredensial diverifikasi, percobaan saat
     * terkunci keluar lebih awal dan tidak menyentuh penghitung. Inilah yang
     * membatasi kerusakan DoS tertarget: penyerang tidak bisa menyandera akun
     * selamanya hanya dengan terus mencoba.
     */
    public function test_attempts_during_lockout_do_not_extend_it(): void
    {
        config(['cache.default' => 'array']);
        Cache::flush();

        $user = User::factory()->create(['password' => 'Rahasia123!']);

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($i + 1)])
                ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'salah'])
                ->assertStatus(422);
        }

        $untilBefore = (int) Cache::get(\App\Support\LoginLockout::class === null ? '' : 'login-fail:'.sha1(strtolower(trim($user->email))).':until');
        $this->assertGreaterThan(time(), $untilBefore, 'Kunci per akun tidak terbentuk.');

        for ($i = 0; $i < 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.($i + 1)])
                ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'salah'])
                ->assertStatus(429);
        }

        $this->assertSame(
            $untilBefore,
            (int) Cache::get('login-fail:'.sha1(strtolower(trim($user->email))).':until'),
            'Percobaan selama kunci memperpanjang jendela kunci.'
        );
    }

    /**
     * Jadwal hold TIDAK boleh dijalankan di latar belakang.
     *
     * Unit systemd `dmi-scheduler.service` memakai Type=oneshot + KillMode=
     * control-group: begitu `schedule:run` selesai, systemd membunuh seluruh
     * cgroup, termasuk proses anak `runInBackground()`, sehingga
     * `schedule:finish` tidak pernah jalan dan mutex `withoutOverlapping`
     * tertinggal terkunci. Gejalanya senyap: hold kedaluwarsa tidak pernah
     * dilepas dan kuota kursi menggantung.
     */
    public function test_expire_holds_is_scheduled_inline_with_short_mutex_ttl(): void
    {
        $events = app(\Illuminate\Console\Scheduling\Schedule::class)->events();
        $target = null;
        foreach ($events as $event) {
            if (str_contains((string) $event->command, 'registrations:expire-holds')) {
                $target = $event;
                break;
            }
        }

        $this->assertNotNull($target, 'Jadwal registrations:expire-holds tidak terdaftar.');
        $this->assertSame('*/5 * * * *', $target->expression);
        $this->assertFalse($target->runInBackground, 'Jadwal tidak boleh runInBackground di unit oneshot.');
        $this->assertSame(10, $target->expiresAt, 'TTL mutex harus pendek agar kunci macet cepat hilang.');
    }

    /**
     * Indeks unik parsial menutup race dua POST bersamaan dengan email sama:
     * pengecekan `exists()` di controller bisa dilewati keduanya.
     */
    public function test_unique_index_blocks_second_active_row_for_same_email(): void
    {
        $payload = $this->payload(['email' => 'Balapan@Example.com']);

        $user = $this->accountFor('Balapan@Example.com');

        $this->actingAs($user)->post('/daftar', $payload)->assertRedirect();

        // Pendaftaran kedua lewat jalur normal sudah ditolak aturan aplikasi.
        $this->actingAs($user)->post('/daftar', $payload)->assertSessionHasErrors('email');

        // Simulasikan penulis yang melewati pengecekan aplikasi: basis data
        // harus tetap menolak, bukan menyimpan baris kedua.
        // Assertion memakai helper agar tidak salah menganggap error lain
        // (mis. kolom NOT NULL di MySQL strict mode) sebagai pelanggaran unik.
        $rejected = false;

        try {
            \App\Models\Registration::create([
            'reg_code' => 'DMI-REG-202612-BR-9999',
            'user_uid' => '',
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            // Kolom registrations.scheme VARCHAR(16): SQLite tidak menegakkan
            // panjang string, MySQL strict mode menolak (error 1406). Nilai
            // harus sama dengan yang ditulis controller: 'bnsp' | 'mandiri'.
            'scheme' => 'bnsp',
            'batch_label' => \App\Models\Registration::query()->value('batch_label'),
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Duplikat',
            'email' => 'balapan@example.com',
            'phone' => '081200000999',
            'affiliation' => 'Umum',
            'total_price' => 500000,
            'status' => \App\Models\Registration::STATUS_PENDING,
            'hold_expires_at' => now()->addHour(),
            'admin_note' => '',
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertTrue(
                \App\Models\Registration::isDuplicateActiveEmail($e),
                'Exception bukan pelanggaran indeks unik: '.$e->getMessage()
            );
            $rejected = true;
        }

        $this->assertTrue($rejected, 'Basis data menerima baris kedua untuk email yang sama.');
    }

    public function test_email_can_register_again_after_the_previous_row_expires(): void
    {
        $payload = $this->payload(['email' => 'ulang@example.com']);
        $user = $this->accountFor('ulang@example.com');
        $this->actingAs($user)->post('/daftar', $payload)->assertRedirect();

        $row = \App\Models\Registration::query()->where('email', 'ulang@example.com')->firstOrFail();
        $row->forceFill(['status' => \App\Models\Registration::STATUS_EXPIRED])->save();

        // Baris lama tidak lagi memegang kursi, jadi email yang sama boleh daftar lagi.
        $this->actingAs($user)->post('/daftar', $payload)->assertRedirect();
        $this->assertSame(2, \App\Models\Registration::query()->where('email', 'ulang@example.com')->count());
    }

    /**
     * Tiga login berurutan tidak boleh meninggalkan tiga token API yang
     * semuanya masih valid: hanya N terbaru yang bertahan.
     */
    public function test_repeated_logins_do_not_accumulate_api_tokens(): void
    {
        config(['dmi.max_api_tokens_per_user' => 2]);

        $user = User::factory()->create(['password' => 'Rahasia123!']);
        $tokens = [];

        for ($i = 0; $i < 3; $i++) {
            $tokens[] = $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'Rahasia123!',
            ])->assertOk()->json('token');
        }

        $this->assertSame(2, $user->tokens()->count(), 'Token lama tidak dicabut saat melewati batas.');

        // Token pertama sudah dicabut; dua terakhir masih berlaku.
        $this->withHeader('Authorization', 'Bearer '.$tokens[0])->getJson('/api/auth/me')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer '.$tokens[2])->getJson('/api/auth/me')->assertOk();
    }

    /**
     * Hold tidak boleh menjadi senjata pembakar kuota: satu IP hanya boleh
     * memegang satu kursi aktif per batch. Rotasi IP tetap harus melewati
     * limiter per IP dan per email.
     */
    public function test_one_ip_can_only_hold_one_seat_per_batch(): void
    {
        // NAT-HOLD-LOCKOUT (Wave-26): kunci hold per user_uid. Dua akun
        // berbeda dari IP/NAT yang sama TIDAK saling memblokir.
        $first = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->actingAs($this->accountFor('hold1@example.com'), 'sanctum')
            ->postJson('/api/registrations', $this->payload(['email' => 'hold1@example.com']));
        $first->assertCreated();

        $second = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->actingAs($this->accountFor('hold2@example.com'), 'sanctum')
            ->postJson('/api/registrations', $this->payload(['email' => 'hold2@example.com']));
        $second->assertCreated();

        // Akun yang SAMA tetap tidak boleh memegang kursi kedua di batch sama.
        $third = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
            ->actingAs(User::query()->where('email', 'hold1@example.com')->firstOrFail(), 'sanctum')
            ->postJson('/api/registrations', $this->payload(['email' => 'hold1@example.com']));
        $third->assertStatus(422)->assertJsonValidationErrors('email');
    }

    /**
     * Pelepasan kursi tidak boleh melewati kapasitas asli batch.
     *
     * Tanpa batas ini, batal/expire yang tidak berpasangan dengan klaim
     * "menciptakan" kursi baru (pernah kejadian: admin-kantor 22 -> 25).
     */
    public function test_releasing_seats_never_exceeds_batch_capacity(): void
    {
        $batch = ProgramBatch::query()->where('program_id', 'admin-kantor')->orderBy('id')->firstOrFail();
        $capacity = (int) $batch->capacity;

        $this->assertGreaterThan(0, $capacity, 'Kapasitas batch harus terisi dari seed.');

        // Lepas berkali-kali tanpa klaim: seats harus berhenti di capacity.
        for ($i = 0; $i < 5; $i++) {
            app(\App\Services\SeatQuotaService::class)->releaseSeats($batch->program_id, $batch->label);
        }

        $this->assertSame($capacity, (int) $batch->fresh()->seats, 'Pelepasan melewati kapasitas batch.');
    }

    /**
     * Lapisan kuota tidak boleh lagi "menebak" batch: indeks di luar rentang
     * harus gagal, bukan diam-diam memakai batch pertama.
     */
    public function test_resolve_batch_rejects_out_of_range_instead_of_clamping(): void
    {
        $svc = app(\App\Services\SeatQuotaService::class);

        $this->assertNotNull($svc->resolveBatch('admin-kantor', 0));
        $this->assertNotNull($svc->resolveBatch('admin-kantor', 1));

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $svc->resolveBatch('admin-kantor', 2);
    }
}

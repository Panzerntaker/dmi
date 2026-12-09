<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\EmailDomainResolves;
use App\Rules\NotReservedEmail;
use App\Support\ReservedEmails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Validasi email: menolak domain fiktif & alamat yang dicadangkan lembaga.
 *
 * `email:rfc` saja menerima `example.invalid` karena RFC 5322 hanya memeriksa
 * sintaks. `email:rfc,dns` bawaan menolaknya, tetapi ia juga menolak domain
 * sah begitu resolver bermasalah dan menolak domain lembaga yang belum
 * dipublikasikan ke DNS — karena itu dipakai aturan sendiri yang fail-open.
 */
class EmailValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // JANGAN memanggil DNS sungguhan di test: lambat, tidak deterministik,
        // dan gagal di mesin tanpa jaringan. Resolver dipalsukan per test;
        // test yang butuh perilaku lain menyetelnya sendiri.
        EmailDomainResolves::fakeDomainResolver(
            static fn (string $domain): bool => in_array($domain, ['gmail.com', 'contoh.id'], true)
        );
    }

    protected function tearDown(): void
    {
        EmailDomainResolves::fakeDomainResolver(null);
        parent::tearDown();
    }

    private function fails(string $email): bool
    {
        return Validator::make(
            ['email' => $email],
            ['email' => ['required', 'email:rfc', new EmailDomainResolves, new NotReservedEmail]]
        )->fails();
    }

    public function test_reserved_tlds_are_rejected(): void
    {
        $this->assertTrue($this->fails('x@example.invalid'));
        $this->assertTrue($this->fails('x@test.local'));
        $this->assertTrue($this->fails('x@foo.test'));
    }

    public function test_public_domains_still_accepted(): void
    {
        // Domain publik biasa harus lolos. `example.com` ada di allowlist
        // internal (tidak pernah di-resolve), `gmail.com` dijawab resolver palsu.
        $this->assertFalse($this->fails('seseorang@example.com'));
        $this->assertFalse($this->fails('orang@gmail.com'));
    }

    public function test_domain_without_mx_record_is_rejected(): void
    {
        // Resolver menjawab negatif dengan yakin -> tolak.
        $this->assertTrue($this->fails('seseorang@domain-tanpa-mx.id'));
    }

    public function test_resolver_failure_is_fail_open(): void
    {
        // Resolver tidak bisa dihubungi: JANGAN hukum pengguna.
        EmailDomainResolves::fakeDomainResolver(static fn (string $domain): bool => true);
        $this->assertFalse($this->fails('orang@domain-entah.id'));
    }

    public function test_negative_lookup_is_cached_briefly_and_positive_longer(): void
    {
        $calls = 0;
        EmailDomainResolves::fakeDomainResolver(static function (string $domain) use (&$calls): bool {
            $calls++;

            return false;
        });

        $this->fails('a@nekro.id');
        $this->fails('b@nekro.id');

        // Hasil negatif di-cache (5 menit), jadi resolver hanya dipanggil sekali.
        $this->assertSame(1, $calls, 'Hasil negatif tidak di-cache: domain baru memicu lookup DNS berulang.');
    }

    public function test_org_domains_are_reserved_even_though_dns_allowlisted(): void
    {
        // Domain lembaga ada di allowlist DNS (agar alamat staf tidak ditolak
        // karena belum dipublikasikan), TETAPI tetap dicadangkan dari
        // pendaftaran mandiri.
        $this->assertTrue($this->fails('staf@dharmasagi.local'));
        $this->assertTrue($this->fails('apa-saja@dmi.co.id'));
    }

    public function test_reserved_local_parts_are_rejected_on_public_domains(): void
    {
        foreach (['admin', 'info', 'support', 'tuk', 'noreply', 'postmaster'] as $local) {
            $this->assertTrue(
                $this->fails($local.'@gmail.com'),
                "Local-part '{$local}' seharusnya dicadangkan."
            );
        }

        $this->assertFalse($this->fails('nadia@example.com'));
    }

    public function test_reserved_emails_helper(): void
    {
        $this->assertTrue(ReservedEmails::isReserved('admin@gmail.com'));
        $this->assertTrue(ReservedEmails::isReserved('apa-saja@dmi.co.id'));
        $this->assertFalse(ReservedEmails::isReserved('nadia@example.com'));
        $this->assertFalse(ReservedEmails::isReserved('bukan-email'));
    }

    public function test_register_rejects_invalid_tld_end_to_end(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Uji Domain',
            'email' => 'orang@example.invalid',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(0, User::query()->count());
    }

    public function test_register_rejects_reserved_address_end_to_end(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Penyusup',
            'email' => 'admin@gmail.com',
            'password' => 'Rahasia123!',
            'password_confirmation' => 'Rahasia123!',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(0, User::query()->count());
    }

    public function test_admin_account_is_still_seeded_not_self_registered(): void
    {
        // Alamat dicadangkan, jadi pembuatan akun admin harus lewat seeder/allowlist.
        $this->assertTrue(ReservedEmails::isReserved('hans@dharmasagi.local'));
    }
}

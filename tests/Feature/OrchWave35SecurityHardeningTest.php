<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Services\CertificateBundleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class OrchWave35SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_null_abilities_token_is_forbidden_not_server_error(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        Admin::create(['uid' => $user->uid, 'email' => $user->email, 'label' => 'admin-uji']);

        // Baris token warisan/manual dengan abilities NULL (kolom nullable
        // di migrasi Sanctum): can() vendor melempar TypeError -> 500.
        $token = PersonalAccessToken::forceCreate([
            'tokenable_type' => User::class,
            'tokenable_id' => $user->getKey(),
            'name' => 'legacy-null',
            'token' => hash('sha256', 'uji-null-abilities'),
            'abilities' => null,
        ]);

        $response = $this->withToken('uji-null-abilities')
            ->getJson('/api/registrations');

        $response->assertForbidden();
        $this->assertNotSame(500, $response->status());
        $this->assertTrue($token->fresh()->abilities === null);
    }

    public function test_csv_cell_prefixes_mid_cell_delimiter_formula(): void
    {
        $bundles = app(CertificateBundleService::class);

        foreach (['x;=cmd', 'ab;=cmd', 'x,=cmd', 'a;b;=cmd', 'x;@SUM(A1)', 'x;\|cmd', 'x;%cmd', ';=cmd', ',=cmd'] as $cell) {
            $this->assertSame("'".$cell, $bundles->csvCell($cell), 'sel: '.$cell);
        }

        foreach (['Halo dunia', 'a;b saja teks', 'nama; kota'] as $safe) {
            $this->assertSame($safe, $bundles->csvCell($safe), 'sel aman berubah: '.$safe);
        }
    }

    public function test_registration_throttle_buckets_gmail_dot_plus_variants_together(): void
    {
        $resolver = app(\Illuminate\Cache\RateLimiter::class)->limiter('registrations');
        $this->assertNotNull($resolver);

        $keys = [];
        foreach (['User.Name+tag@gmail.com', 'username@gmail.com', 'u.s.e.r.n.a.m.e@googlemail.com', ' USERNAME@GMAIL.COM '] as $email) {
            $request = \Illuminate\Http\Request::create('/api/registrations', 'POST', ['email' => $email]);
            $request->server->set('REMOTE_ADDR', '127.0.0.1');
            $limits = $resolver($request);
            $keys[] = $limits[0]->key;
        }

        $this->assertSame([$keys[0]], array_values(array_unique($keys)), 'varian gmail harus satu bucket: '.implode(' | ', $keys));

        $other = \Illuminate\Http\Request::create('/api/registrations', 'POST', ['email' => 'user.name@example.com']);
        $other->server->set('REMOTE_ADDR', '127.0.0.1');
        $otherKey = $resolver($other)[0]->key;
        $this->assertStringContainsString('user.name@example.com', $otherKey);
    }
}

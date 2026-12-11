<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ProgramController;
use App\Models\Partner;
use App\Models\Program;
use App\Models\ProgramBatch;
use App\Models\Registration;
use App\Models\User;
use App\Services\CertificateBundleService;
use App\Services\VerificationSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Wave-17 regression tests from adversarial hunters 1-7.
 * Each test names the hunter finding it locks.
 */
class Wave17RegressionTest extends TestCase
{
    use RefreshDatabase;

    // H6/H3-02/H2-F5: array query params must not 500 admin pages.
    public function test_admin_pages_do_not_500_on_array_query_params(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        \App\Models\Admin::create([
            'uid' => $admin->uid,
            'email' => $admin->email,
            'label' => 'Wave17',
            'added_by' => 'wave17-test',
        ]);

        foreach ([
            '/admin/sertifikat?q[]=x',
            '/admin/sertifikat?batch[]=x',
            '/admin/sertifikat?regCode[]=x',
            '/admin/pendaftaran?q[]=x',
            '/admin/audit?q[]=x',
            '/admin/pesan?status[]=x',
        ] as $uri) {
            $this->actingAs($admin)->get($uri)->assertOk();
        }
    }

    // H3-03: csvCell must neutralise BOM/control-prefixed formulas.
    public function test_csv_cell_neutralises_control_prefixed_formula(): void
    {
        $svc = app(CertificateBundleService::class);
        $ref = new ReflectionMethod($svc, 'csvCell');
        $ref->setAccessible(true);

        foreach (["\xEF\xBB\xBF=cmd", "\x0B=cmd", "\x0C@cmd", "\xC2\xA0=cmd", "\x00=cmd"] as $evil) {
            $out = $ref->invoke($svc, $evil);
            $this->assertStringStartsWith("'", $out, 'csvCell bypass for prefix '.bin2hex(substr($evil, 0, 2)));
        }
    }

    // H3-05/H3-06: powBits monotonic and never above the client-solvable cap.
    public function test_pow_bits_monotonic_and_capped_at_24(): void
    {
        config(['services.turnstile.pow_bits' => 28, 'services.turnstile.pow_surge_threshold' => 2]);
        $svc = app(VerificationSecurityService::class);
        $low = $svc->powBits('198.51.100.1');
        // push this ip above surge threshold
        for ($i = 0; $i < 5; $i++) {
            $svc->recordLookup('198.51.100.1', 'DMI-BNSP-2099-XX-0001', false);
        }
        $high = $svc->powBits('198.51.100.1');
        $this->assertLessThanOrEqual(24, $low);
        $this->assertGreaterThanOrEqual($low, $high, 'difficulty must not drop under surge');
    }

    // H4-H1: batch duplicate label differing only by case rejected 422 (not 500).
    public function test_batch_label_case_variant_rejected_422_not_500(): void
    {
        $this->seed(\Database\Seeders\ProgramsSeeder::class);
        $admin = User::factory()->admin()->create();
        $program = Program::query()->findOrFail('bi-analyst');
        $existing = ProgramBatch::query()->where('program_id', 'bi-analyst')->orderBy('sort_order')->firstOrFail();

        $payload = [
            'id' => $program->id, 'regCode' => $program->reg_code, 'title' => $program->title,
            'scheme' => $program->scheme, 'schemeLabel' => $program->scheme_label,
            'schemeCode' => $program->scheme_code, 'cat' => $program->cat, 'catLabel' => $program->cat_label,
            'price' => (int) $program->price, 'feeUji' => (int) $program->fee_uji,
            'feeLatih' => (int) $program->fee_latih, 'jp' => (int) $program->jp,
            'unitGroup' => (string) $program->unit_group, 'audience' => (string) $program->audience,
            'outcome' => (string) $program->outcome, 'delivery' => (string) $program->delivery,
            'active' => true,
            // kirim HANYA batch baru berlabel beda kapital dari existing
            // yang TIDAK ikut payload — jalur bocor H4-H1.
            'batches' => [[
                'label' => strtoupper($existing->label),
                'mode' => 'offline', 'place' => 'Jakarta', 'seats' => 5, 'capacity' => 5,
            ]],
        ];

        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);
        $this->putJson('/api/programs/bi-analyst', $payload)->assertStatus(422);
    }

    // H4-H4: partner numbering after delete must not duplicate `no`.
    public function test_partner_number_not_duplicated_after_delete(): void
    {
        foreach (['A17', 'B17', 'C17'] as $code) {
            Partner::createFromInput(['name' => 'Mitra '.$code, 'shortCode' => $code, 'kind' => 'Kolaborasi']);
        }
        $b = Partner::where('short_code', 'B17')->firstOrFail();
        $b->delete();
        Partner::createFromInput(['name' => 'Mitra D17', 'shortCode' => 'D17', 'kind' => 'Kolaborasi']);

        $nos = Partner::query()->pluck('no')->all();
        $this->assertCount(count($nos), array_unique($nos), 'partner numbers duplicated: '.json_encode($nos));
    }

    // H1-T2: password max:200 uniform — overlong password rejected at register API.
    public function test_register_rejects_password_over_200_chars(): void
    {
        $long = str_repeat('a', 201).'1';
        $this->postJson('/api/auth/register', [
            'name' => 'Uji Panjang',
            'email' => 'panjang17@example.com',
            'password' => $long,
            'password_confirmation' => $long,
        ])->assertStatus(422);
    }

    // H5-F01: web traffic log redacts email-verification signed URL entirely.
    public function test_web_traffic_log_redacts_verification_signed_url(): void
    {
        $mw = new \App\Http\Middleware\LogWebTraffic;
        $ref = new ReflectionMethod($mw, 'sanitizeUri');
        $ref->setAccessible(true);
        $req = \Illuminate\Http\Request::create('/email/verify/1/abc123hash?expires=1796977339&signature=deadbeef&x=1');
        $out = $ref->invoke($mw, $req);
        $this->assertStringNotContainsString('abc123hash', $out);
        $this->assertStringNotContainsString('deadbeef', $out);
        $this->assertStringNotContainsString('1796977339', $out);
    }

    // H2-F6: claimWithCode must be conditional (no silent overwrite) — sequential second claim stays failed.
    public function test_linkage_second_claim_does_not_overwrite(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Registration::create([
            'reg_code' => 'DMI-REG-202612-BI-W17LINK', 'program_id' => 'poc17',
            'program_title' => 'Uji', 'scheme' => 'bnsp', 'batch_label' => 'Batch Nov',
            'batch_place' => 'Jakarta',
            'full_name' => 'Peserta Link', 'name' => 'Peserta Link', 'email' => $owner->email, 'phone' => '081200000017',
            'total_price' => 100000, 'status' => Registration::STATUS_PAID,
            'user_uid' => '',
        ]);

        $svc = app(\App\Services\RegistrationLinkageService::class);
        $this->assertSame('linked', $svc->claimWithCode($owner, 'dmi-reg-202612-bi-w17link'));
        $this->assertSame('failed', $svc->claimWithCode($other, 'dmi-reg-202612-bi-w17link'));
        $this->assertSame((string) $owner->uid, (string) Registration::first()->user_uid);
    }
}

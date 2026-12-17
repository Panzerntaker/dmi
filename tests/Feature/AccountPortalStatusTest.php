<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Portal peserta harus memakai label status berbahasa Indonesia dan
 * menampilkan aksi ping WA + batal untuk semua status yang boleh dibatalkan
 * backend (pending dan confirmed), bukan hanya pending (audit F-02).
 */
class AccountPortalStatusTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function statusProvider(): array
    {
        return [
            'pending' => ['pending', 'Menunggu Pembayaran', true],
            'confirmed' => ['confirmed', 'Dikonfirmasi', true],
            'paid' => ['paid', 'Lunas / Terdaftar', false],
            'cancelled' => ['cancelled', 'Dibatalkan', false],
            'expired' => ['expired', 'Kedaluwarsa', false],
            'unknown' => ['refunded', 'Status Tidak Dikenal', false],
        ];
    }

    #[DataProvider('statusProvider')]
    public function test_portal_status_label_and_actions_follow_registration_policy(
        string $status,
        string $expectedLabel,
        bool $expectActions,
    ): void {
        $user = User::factory()->create(['email' => 'status.'.$status.'@example.com']);

        $registration = Registration::create([
            'reg_code' => 'DMI-REG-202612-STATUS-'.strtoupper($status),
            'user_uid' => $user->uid,
            'program_id' => 'bi-analyst',
            'program_title' => 'Business Intelligence Analyst',
            'scheme' => 'bnsp',
            'batch_label' => 'Batch Uji Status',
            'batch_place' => 'Lab TUK Bantargebang',
            'full_name' => 'Peserta '.ucfirst($status),
            'email' => $user->email,
            'phone' => '081234567890',
            'affiliation' => 'Umum',
            'total_price' => 575000,
            'status' => $status,
            'admin_note' => '',
        ]);

        $html = $this->actingAs($user)->get('/akun')->assertOk()->getContent();

        // Data pendaftaran tetap tampil; hanya label badge yang dilokalkan.
        $this->assertStringContainsString($registration->reg_code, $html);
        $this->assertStringContainsString(
            '<span class="badge badge--'.$status.'">'.$expectedLabel.'</span>',
            $html,
            'Label badge untuk status '.$status.' tidak sesuai.'
        );

        $cancelAction = route('account.cancel', ['regCode' => $registration->reg_code]);

        if ($expectActions) {
            // Form batal tetap memakai POST + _method=PATCH + CSRF.
            $this->assertMatchesRegularExpression(
                '/<form method="POST" action="'.preg_quote($cancelAction, '/').'">\s*'
                .'<input type="hidden" name="_token" value="[^"]*" autocomplete="off">\s*'
                .'<input type="hidden" name="_method" value="PATCH">/',
                $html,
                'Form batal PATCH+CSRF harus tersedia untuk status '.$status.'.'
            );
            $this->assertStringContainsString('Batalkan pendaftaran', $html);
            $this->assertStringContainsString('Kirim Ping ke WA Admisi', $html);
            $this->assertStringContainsString('href="https://wa.me/', $html);
        } else {
            $this->assertStringNotContainsString('action="'.$cancelAction.'"', $html);
            $this->assertStringNotContainsString('Batalkan pendaftaran', $html);
            $this->assertStringNotContainsString('Kirim Ping ke WA Admisi', $html);
        }
    }
}

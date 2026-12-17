<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Support\ContactFormToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ContactFormAntiBotTest extends TestCase
{
    use RefreshDatabase;

    private const TOPIC = 'Sertifikasi Kompetensi BNSP';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Andi Wijaya',
            'email' => 'andi@example.com',
            'topic' => self::TOPIC,
            'message' => 'Mohon informasi jadwal uji kompetensi bulan depan.',
        ], $overrides);
    }

    private function extractToken(string $html): string
    {
        $this->assertSame(
            1,
            preg_match('/name="_contact_token"\s+value="([^"]+)"/', $html, $matches),
            'Token _contact_token tidak ditemukan pada HTML formulir kontak.'
        );

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function agedToken(int $ageSeconds = 5): string
    {
        $now = Carbon::now();
        Carbon::setTestNow($now->copy()->subSeconds($ageSeconds));
        $html = $this->get('/kontak')->assertOk()->getContent();
        Carbon::setTestNow($now);

        return $this->extractToken($html);
    }

    public function test_kontak_page_renders_required_topic_and_anti_bot_fields(): void
    {
        $html = $this->get('/kontak')->assertOk()->getContent();

        // F-01: topik wajib dan konsisten dengan validasi server.
        $this->assertStringContainsString('Kebutuhan *', $html);
        $this->assertStringNotContainsString('(opsional)', $html);
        $this->assertMatchesRegularExpression(
            '/<select[^>]*id="cfTopic"[^>]*name="topic"[^>]*required[^>]*aria-required="true"/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<option value=""\s+disabled[^>]*>Pilih layanan<\/option>/',
            $html
        );

        // F-05: token HMAC + honeypot off-screen.
        $this->assertStringContainsString('name="_contact_token"', $html);
        $this->assertStringContainsString('name="website"', $html);
        $this->assertMatchesRegularExpression(
            '/<input[^>]*name="website"[^>]*aria-hidden="true"[^>]*tabindex="-1"[^>]*autocomplete="off"/',
            $html
        );
        $this->assertStringContainsString('left:-9999px', $html);
    }

    public function test_home_page_contact_form_also_renders_contact_token(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('name="_contact_token"', $html);
        $this->assertStringContainsString('name="website"', $html);
        $this->assertNotEmpty($this->extractToken($html));
    }

    public function test_empty_topic_is_rejected_by_core_validation(): void
    {
        $token = $this->agedToken();

        $response = $this->from('/kontak')->post('/kontak', $this->payload([
            'topic' => '',
            '_contact_token' => $token,
        ]));

        $response->assertSessionHasErrors('topic');
        $response->assertSessionDoesntHaveErrors(['_contact']);
        $this->assertSame(0, Inquiry::query()->count());
    }

    public function test_submission_without_token_is_rejected(): void
    {
        $response = $this->from('/kontak')->post('/kontak', $this->payload());

        $response->assertSessionHasErrors('_contact');
        $this->assertSame(0, Inquiry::query()->count());
    }

    public function test_too_fresh_token_is_rejected(): void
    {
        $base = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($base);
        $token = $this->extractToken($this->get('/kontak')->assertOk()->getContent());

        // Umur 1 detik < MIN_AGE_SECONDS (2).
        Carbon::setTestNow($base->copy()->addSecond());
        $response = $this->from('/kontak')->post('/kontak', $this->payload([
            '_contact_token' => $token,
        ]));

        $response->assertSessionHasErrors('_contact');
        $this->assertSame(0, Inquiry::query()->count());
    }

    public function test_valid_aged_token_is_accepted_and_creates_inquiry(): void
    {
        $base = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($base);
        $token = $this->extractToken($this->get('/kontak')->assertOk()->getContent());

        Carbon::setTestNow($base->copy()->addSeconds(5));
        $response = $this->from('/kontak')->post('/kontak', $this->payload([
            '_contact_token' => $token,
        ]));

        $response->assertRedirect(route('kontak').'#formulir-admisi');
        $response->assertSessionHas('wa_ping_auto', true);
        $response->assertSessionHasNoErrors();

        $this->assertSame(1, Inquiry::query()->count());
        $inquiry = Inquiry::query()->firstOrFail();
        $this->assertSame('Andi Wijaya', $inquiry->full_name);
        $this->assertSame('andi@example.com', $inquiry->email);
        $this->assertSame(self::TOPIC, $inquiry->topic);
        $this->assertSame('Mohon informasi jadwal uji kompetensi bulan depan.', $inquiry->message);
    }

    public function test_token_is_not_single_use_so_retry_with_same_token_still_works(): void
    {
        $base = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($base);
        $token = $this->extractToken($this->get('/kontak')->assertOk()->getContent());
        Carbon::setTestNow($base->copy()->addSeconds(5));

        $this->from('/kontak')->post('/kontak', $this->payload([
            '_contact_token' => $token,
        ]))->assertSessionHasNoErrors();

        $this->from('/kontak')->post('/kontak', $this->payload([
            'message' => 'Kirim ulang: mohon info jadwal uji kompetensi bulan depan.',
            '_contact_token' => $token,
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, Inquiry::query()->count());
    }

    public function test_honeypot_filled_is_rejected_without_creating_inquiry(): void
    {
        $token = $this->agedToken();

        $response = $this->from('/kontak')->post('/kontak', $this->payload([
            '_contact_token' => $token,
            'website' => 'https://spam.example',
        ]));

        $response->assertSessionHasErrors('_contact');
        $this->assertSame(0, Inquiry::query()->count());
    }

    public function test_expired_token_is_rejected(): void
    {
        $token = $this->agedToken(ContactFormToken::MAX_AGE_SECONDS + 60);

        $response = $this->from('/kontak')->post('/kontak', $this->payload([
            '_contact_token' => $token,
        ]));

        $response->assertSessionHasErrors('_contact');
        $this->assertSame(0, Inquiry::query()->count());
    }

    public function test_tampered_token_signature_is_rejected(): void
    {
        $token = $this->agedToken();
        $tampered = substr($token, 0, -1).(str_ends_with($token, '0') ? '1' : '0');

        $response = $this->from('/kontak')->post('/kontak', $this->payload([
            '_contact_token' => $tampered,
        ]));

        $response->assertSessionHasErrors('_contact');
        $this->assertSame(0, Inquiry::query()->count());
    }
}

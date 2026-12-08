<?php

namespace Tests\Unit;

use App\Services\IdentifierService;
use App\Services\ProgramPricingService;
use App\Models\Program;
use PHPUnit\Framework\TestCase;

class IdentifierServiceTest extends TestCase
{
    private IdentifierService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new IdentifierService();
    }

    public function test_indonesian_date_matches_frontend_format(): void
    {
        $this->assertSame('12 Oktober 2026', $this->service->formatIndonesianDate('2026-10-12'));
        $this->assertSame('3 November 2026', $this->service->formatIndonesianDate('2026-11-03'));
        $this->assertSame('1 Januari 2027', $this->service->formatIndonesianDate('2027-01-01'));
        $this->assertSame('31 Desember 2026', $this->service->formatIndonesianDate('2026-12-31'));
    }

    public function test_invalid_date_is_returned_unchanged(): void
    {
        $this->assertSame('2026-13-01', $this->service->formatIndonesianDate('2026-13-01'));
        $this->assertSame('bukan-tanggal', $this->service->formatIndonesianDate('bukan-tanggal'));
    }

    public function test_validity_label_is_three_years_ahead(): void
    {
        $this->assertSame('2029-10-12', $this->service->addYearsIso('2026-10-12', 3));
        $this->assertSame('12 Oktober 2029', $this->service->formatIndonesianDate($this->service->addYearsIso('2026-10-12', 3)));
    }

    public function test_registration_code_shape(): void
    {
        $code = $this->service->makeRegistrationCode('BI');

        $this->assertMatchesRegularExpression('/^DMI-REG-\d{6}-BI-[0-9A-HJKMNP-TV-Z]{8}$/', $code);
    }

    public function test_registration_code_sanitises_reg_code(): void
    {
        $code = $this->service->makeRegistrationCode('b-i x!');

        $this->assertMatchesRegularExpression('/^DMI-REG-\d{6}-BIX-[0-9A-HJKMNP-TV-Z]{8}$/', $code);
    }

    public function test_certificate_id_shape(): void
    {
        // Sufiks acak 8 karakter Crockford Base32 supaya ID tidak bisa ditebak.
        $id = $this->service->makeCertificateId('BI', 2026, 42);

        $this->assertMatchesRegularExpression('/^DMI-BNSP-2026-BI-0042-[0-9A-HJKMNP-TV-Z]{8}$/', $id);
        $this->assertMatchesRegularExpression(
            IdentifierService::certificateIdPattern(),
            $id,
            'ID yang dibuat server tidak cocok dengan pola validasinya sendiri.'
        );
    }

    public function test_certificate_id_suffix_is_random_and_unique(): void
    {
        $ids = [];
        for ($i = 0; $i < 200; $i++) {
            $ids[] = $this->service->makeCertificateId('BI', 2026, 1);
        }

        $this->assertCount(200, array_unique($ids), 'Sufiks acak bertabrakan; entropi tidak cukup.');

        // Nomor urut tetap sama, jadi yang membedakan hanya blok acak.
        foreach ($ids as $id) {
            $this->assertStringStartsWith('DMI-BNSP-2026-BI-0001-', $id);
        }
    }

    public function test_certificate_id_suffix_avoids_ambiguous_characters(): void
    {
        // I, L, O, U sengaja tidak dipakai agar tidak tertukar dengan 1/0 saat
        // dibaca ulang dari lembar sertifikat cetak.
        for ($i = 0; $i < 100; $i++) {
            $suffix = $this->service->makeCertificateSuffix();
            $this->assertSame(8, strlen($suffix));
            $this->assertDoesNotMatchRegularExpression('/[ILOU]/', $suffix);
        }
    }

    public function test_legacy_certificate_id_without_suffix_still_valid(): void
    {
        // Sertifikat yang sudah telanjur dicetak dengan format lama harus tetap
        // bisa diverifikasi; pola validasi menerima keduanya.
        $this->assertMatchesRegularExpression(
            IdentifierService::certificateIdPattern(),
            'DMI-BNSP-2026-BI-0042-7QX9K2MA'
        );
        $this->assertMatchesRegularExpression(
            IdentifierService::certificateIdPattern(),
            'DMI-BNSP-2026-BI-0042'
        );
        $this->assertDoesNotMatchRegularExpression(
            IdentifierService::certificateIdPattern(),
            'DMI-BNSP-2026-BI-0042-TOOPEND'
        );
        $this->assertDoesNotMatchRegularExpression(
            IdentifierService::certificateIdPattern(),
            'DMI-BNSP-2026-BI-42'
        );
    }

    public function test_registration_code_shape_still_random_enough(): void
    {
        // Nomor registrasi tidak dipakai untuk verifikasi publik, tetapi tetap
        // harus acak agar tidak bisa dienumerasi lewat endpoint peserta.
        $codes = [];
        for ($i = 0; $i < 100; $i++) {
            $codes[] = $this->service->makeRegistrationCode('BI');
        }
        $this->assertGreaterThan(80, count(array_unique($codes)));
    }

    public function test_inquiry_id_is_prefixed_and_unique(): void
    {
        $a = $this->service->makeInquiryId();
        $b = $this->service->makeInquiryId();

        $this->assertStringStartsWith('inq_', $a);
        $this->assertNotSame($a, $b);
    }
}

class ProgramPricingServiceTest extends TestCase
{
    public function test_uses_program_price_from_database(): void
    {
        $program = new Program(['price' => 575000, 'fee_uji' => 400000, 'fee_latih' => 175000]);

        $this->assertSame(575000, (new ProgramPricingService())->computeTotalPrice($program));
    }

    public function test_falls_back_to_fee_components_when_price_missing(): void
    {
        $program = new Program(['price' => 0, 'fee_uji' => 400000, 'fee_latih' => 175000]);

        $this->assertSame(575000, (new ProgramPricingService())->computeTotalPrice($program));
    }

    public function test_never_returns_negative(): void
    {
        $program = new Program(['price' => -5]);

        $this->assertSame(0, (new ProgramPricingService())->computeTotalPrice($program));
    }
}

<?php

namespace Tests\Feature;

use App\Support\LoginLockout;
use Tests\TestCase;

class OrchLockoutCollationTest extends TestCase
{
    /** @param list<array{string,string}> $pairs */
    private function assertSameBuckets(array $pairs): void
    {
        foreach ($pairs as [$canonical, $variant]) {
            $this->assertSame(
                LoginLockout::normalizeEmail($canonical),
                LoginLockout::normalizeEmail($variant),
                "Varian harus satu bucket dengan kanonik: {$canonical} vs {$variant}"
            );
        }
    }

    /** @param list<array{string,string}> $pairs */
    private function assertDifferentBuckets(array $pairs): void
    {
        foreach ($pairs as [$canonical, $variant]) {
            $this->assertNotSame(
                LoginLockout::normalizeEmail($canonical),
                LoginLockout::normalizeEmail($variant),
                "Varian TIDAK boleh satu bucket (kolasi membedakan): {$canonical} vs {$variant}"
            );
        }
    }

    public function test_varian_yang_kolasi_samakan_satu_bucket(): void
    {
        $this->assertSameBuckets([
            ['xss@example.com', "x\u{00DF}@example.com"],
            // mb_strtolower('ẞ') = 'ß' dan MariaDB utf8mb4_unicode_ci menyamakan 'ß' == 'ss',
            // sehingga ẞ wajib dilipat ke 'ss' sebelum lookup agar tidak memisahkan bucket lockout.
            ['xss@example.com', "x\u{1E9E}@example.com"],
            ["x\u{00DF}@example.com", "x\u{1E9E}@example.com"],
            ['xoe@example.com', "x\u{0153}@example.com"],
            ['xoe@example.com', "x\u{0152}@example.com"],
            ['xs@example.com', "x\u{017F}@example.com"],
            ['xij@example.com', "x\u{0133}@example.com"],
            ['xfi@example.com', "x\u{FB01}@example.com"],
            ['xff@example.com', "x\u{FB00}@example.com"],
            ['xffi@example.com', "x\u{FB03}@example.com"],
            ['xffl@example.com', "x\u{FB04}@example.com"],
            ['xst@example.com', "x\u{FB05}@example.com"],
            ['xst@example.com', "x\u{FB06}@example.com"],
            ['xa@example.com', "x\u{00AA}@example.com"],
            ['xo2@example.com', "x\u{00BA}2@example.com"],
            ['x2@example.com', "x\u{2461}@example.com"],
            ['xe@example.com', "x\u{00E9}@example.com"],
            ['xe@example.com', "xe\u{0301}@example.com"],
            ['xi@example.com', "x\u{0130}@example.com"],
            ['recon@example.com', "re\u{200B}con@example.com"],
            ['recon@example.com', "\u{FF52}\u{FF45}\u{FF43}\u{FF4F}\u{FF4E}@example.com"],
            ['recon@example.com', "recon\u{FF20}example.com"],
            ['recon.lockout@example.com', 'Récon.Lockout@Example.com'],
        ]);
    }

    public function test_varian_yang_kolasi_bedakan_bucket_berbeda(): void
    {
        $this->assertDifferentBuckets([
            ['xae@example.com', "x\u{00E6}@example.com"],
            ['xo@example.com', "x\u{00F8}@example.com"],
            ['xl@example.com', "x\u{0142}@example.com"],
            ['xd@example.com', "x\u{0111}@example.com"],
            ['xd@example.com', "x\u{00F0}@example.com"],
            ['xth@example.com', "x\u{00FE}@example.com"],
            ['xi@example.com', "x\u{0131}@example.com"],
            ['recon@example.com', "re\u{00AD}con@example.com"],
            ['xn@example.com', "x\u{014B}@example.com"],
            ['xf@example.com', "x\u{0192}@example.com"],
            ["xm@example.com", "x\u{00B5}@example.com"],
        ]);
    }

    public function test_nonlatin_tidak_runtuh_ke_simbol_iconv(): void
    {
        $this->assertSame("x\u{7528}@example.com", LoginLockout::normalizeEmail("x\u{7528}@example.com"));
        $this->assertSame("x\u{03B1}@example.com", LoginLockout::normalizeEmail("x\u{03B1}@example.com"));
        $this->assertSame("x\u{1F600}@example.com", LoginLockout::normalizeEmail("x\u{1F600}@example.com"));
        $this->assertNotSame(
            LoginLockout::normalizeEmail("x\u{7528}@example.com"),
            LoginLockout::normalizeEmail("x\u{03B1}@example.com"),
            'Email non-Latin berbeda tidak boleh satu bucket.'
        );
    }
}

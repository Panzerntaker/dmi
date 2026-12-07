<?php

namespace Tests\Unit;

use App\Support\DisposableEmail;
use PHPUnit\Framework\TestCase;

class DisposableEmailTest extends TestCase
{
    public function test_known_temp_mail_domains_are_blocked(): void
    {
        $blocked = [
            'orang@mailinator.com',
            'orang@guerrillamail.com',
            'orang@tempmail.net',
            'orang@tempmail.com',
            'orang@yopmail.com',
            'orang@10minutemail.com',
            'orang@sharklasers.com',
            'orang@trashmail.com',
            'orang@maildrop.cc',
            'orang@getnada.com',
            'orang@mohmal.com',
            'orang@mailsac.com',
            'ORANG@MAILINATOR.COM',
            'orang@sub.mailinator.com',
            'orang@tempmail-asia.net',
        ];

        foreach ($blocked as $email) {
            $this->assertTrue(
                DisposableEmail::isDisposable($email),
                "Domain temp mail lolos: {$email}"
            );
        }
    }

    public function test_legitimate_domains_are_allowed(): void
    {
        $allowed = [
            'orang@gmail.com',
            'orang@yahoo.co.id',
            'orang@outlook.com',
            'orang@proton.me',
            'orang@dharmasagi.co.id',
            'orang@smkn7.sch.id',
            'orang@bgn.go.id',
            'orang@example.com',
            'orang@dharmasagi.local',
            'orang@ perusahaan.co.id',
        ];

        foreach ($allowed as $email) {
            $this->assertFalse(
                DisposableEmail::isDisposable($email),
                "Domain sah diblokir: {$email}"
            );
        }
    }

    public function test_domain_without_public_tld_is_rejected(): void
    {
        $this->assertFalse(DisposableEmail::hasPublicDomain('orang@localhost'));
        $this->assertFalse(DisposableEmail::hasPublicDomain('orang@intranet'));
        $this->assertFalse(DisposableEmail::hasPublicDomain('bukan-email'));
        $this->assertTrue(DisposableEmail::hasPublicDomain('orang@example.com'));
        $this->assertTrue(DisposableEmail::hasPublicDomain('orang@mail.dharmasagi.co.id'));
    }

    public function test_blocklist_file_is_present_and_non_trivial(): void
    {
        $path = dirname(__DIR__, 2).'/resources/data/disposable-email-domains.txt';

        $this->assertFileExists($path, 'Daftar domain temp mail hilang dari resources/data.');

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertGreaterThan(5000, count($lines), 'Daftar domain temp mail mencurigakan pendek.');
    }

    public function test_domain_of_handles_edge_cases(): void
    {
        $this->assertSame('example.com', DisposableEmail::domainOf('Orang@Example.COM'));
        $this->assertSame('example.com', DisposableEmail::domainOf('orang@example.com.'));
        $this->assertSame('', DisposableEmail::domainOf('bukan-email'));
        // '@' di local-part (quoted) tidak boleh mengacaukan ekstraksi domain.
        $this->assertSame('example.com', DisposableEmail::domainOf('"a@b"@example.com'));
    }
}

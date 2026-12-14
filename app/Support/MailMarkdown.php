<?php

namespace App\Support;

/**
 * Escape sintaks Markdown pada teks asal pengguna sebelum masuk ke
 * MailMessage::greeting()/line() yang dirender Illuminate\Mail\Markdown.
 * Tanpa ini, display_name berisi "[teks](https://evil.test)" menjadi
 * tautan phish hidup di dalam email resmi (W40-SEC-01).
 */
final class MailMarkdown
{
    public static function escape(string $value): string
    {
        return str_replace(
            ['\\', '`', '*', '_', '[', ']', '(', ')'],
            ['\\\\', '\\`', '\\*', '\\_', '\\[', '\\]', '\\(', '\\)'],
            $value,
        );
    }
}

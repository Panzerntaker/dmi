<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Ulangi blok kerja bila SQLite melaporkan kunci tulis sedang dipegang.
 *
 * SQLite hanya mengizinkan satu penulis. `busy_timeout` (lihat
 * config/database.php) sudah membuat penulis kedua MENUNGGU, tetapi penantian
 * itu tetap bisa habis: transaksi penulis lain dapat berjalan lebih lama dari
 * timeout, atau kunci didapat lewat `BEGIN IMMEDIATE`. Saat itu terjadi
 * pengguna melihat 500 "Server Error" padahal cukup diulang beberapa ratus
 * milidetik kemudian.
 *
 * Yang diulang HARUS berupa transaksi utuh, bukan potongan: setiap percobaan
 * diawali rollback, sehingga kursi yang sempat diklaim pada percobaan gagal
 * dikembalikan lebih dulu.
 */
final class DbRetry
{
    /** Pola pesan SQLite untuk "penulis lain sedang memegang kunci". */
    private const LOCK_PATTERNS = [
        'database is locked',
        'database table is locked',
        'database schema is locked',
        'SQLSTATE[HY000]: General error: 5',
        'SQLSTATE[HY000]: General error: 6',
    ];

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public static function run(callable $operation, int $attempts = 3, int $sleepMs = 150): mixed
    {
        $attempt = 0;

        while (true) {
            try {
                return $operation();
            } catch (Throwable $e) {
                $attempt++;

                if ($attempt >= $attempts || ! self::isLockError($e)) {
                    throw $e;
                }

                // Backoff bertahap: 150 ms, 300 ms, ... supaya penulis lain
                // sempat selesai tanpa membanjiri kunci.
                usleep($sleepMs * $attempt * 1000);
            }
        }
    }

    public static function isLockError(Throwable $e): bool
    {
        if (! $e instanceof QueryException) {
            return false;
        }

        $message = $e->getMessage();

        foreach (self::LOCK_PATTERNS as $pattern) {
            if (stripos($message, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }
}

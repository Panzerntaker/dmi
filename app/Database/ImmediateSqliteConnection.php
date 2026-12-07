<?php

namespace App\Database;

use Illuminate\Database\SQLiteConnection;
use Throwable;

/**
 * Transaksi SQLite langsung mengambil kunci tulis (setara BEGIN IMMEDIATE).
 *
 * Masalah yang diperbaiki: transaksi DEFERRED dimulai sebagai pembaca. Saat
 * `UPDATE` pertama dijalankan — misalnya potong kuota kursi — SQLite harus
 * menaikkan transaksi dari pembaca menjadi penulis. Bila penulis lain sedang
 * memegang kunci, SQLite mengembalikan SQLITE_BUSY **seketika**: `busy_timeout`
 * sengaja tidak dipakai pada jalur upgrade ini karena menunggu berisiko
 * deadlock. Hasilnya dua pendaftar bersamaan melihat 500 "database is locked"
 * walaupun busy_timeout sudah 10 detik.
 *
 * Kenapa bukan `BEGIN IMMEDIATE` lewat exec(): pada PHP 8.3 pdo_sqlite tidak
 * menandai transaksi yang dibuka lewat `exec()`, sehingga `PDO::commit()`
 * melempar "There is no active transaction". Laravel 12 sendiri memakai jalur
 * `transaction_mode` hanya bila PHP >= 8.4 (server ini 8.3).
 *
 * Jadi: buka transaksi lewat PDO seperti biasa (state konsisten), lalu lakukan
 * satu UPDATE tanpa hasil untuk mengambil kunci RESERVED lebih awal. Penulis
 * kedua kini MENUNGGU lewat busy_timeout, bukan gagal.
 *
 * Biaya: transaksi baca-saja ikut memegang kunci tulis. Seluruh `DB::transaction`
 * di aplikasi ini adalah operasi tulis, jadi tidak ada kerugian nyata.
 */
class ImmediateSqliteConnection extends SQLiteConnection
{
    protected function executeBeginTransactionStatement(): void
    {
        parent::executeBeginTransactionStatement();

        if ($this->shouldTakeWriteLockEarly()) {
            $this->acquireWriteLock();
        }
    }

    private function shouldTakeWriteLockEarly(): bool
    {
        $database = (string) ($this->getConfig('database') ?? '');
        $mode = strtoupper((string) ($this->getConfig('transaction_mode') ?? 'IMMEDIATE'));

        // In-memory (test) tidak butuh kunci: tidak ada penulis lain, dan
        // perintah seperti VACUUM/migrate akan gagal bila sudah di transaksi.
        return $database !== ':memory:' && $mode === 'IMMEDIATE';
    }

    private function acquireWriteLock(): void
    {
        try {
            // Tidak mengubah data (predikat selalu salah) tetapi tetap memicu
            // pengambilan kunci RESERVED oleh SQLite.
            $this->getPdo()->exec('UPDATE registrations SET status = status WHERE 0');
        } catch (Throwable) {
            // Tabel belum ada (migrate:fresh, instalasi baru) — biarkan
            // transaksi berjalan sebagai DEFERRED.
        }
    }
}

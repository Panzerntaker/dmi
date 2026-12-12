<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Jejak audit aksi administrator.
 *
 * Append-only: tidak ada updated_at, dan update()/delete() sengaja ditolak
 * agar catatan tidak bisa diubah atau dihapus lewat aplikasi.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'audit_logs';

    protected $fillable = [
        'actor_uid',
        'actor_email',
        'ip',
        'user_agent',
        'action',
        'target_type',
        'target_id',
        'before',
        'after',
        'meta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new \RuntimeException('Audit log bersifat append-only dan tidak boleh diubah.');
    }

    /**
     * Cegah juga jalur `forceFill([...])->save()`.
     *
     * `update()` saja TIDAK cukup: Eloquent memanggil `performUpdate()` langsung
     * dari `save()` ketika model sudah ada, sehingga `update()` tidak pernah
     * dilewati. Tanpa override ini, baris audit bisa diubah lewat
     * `$log->forceFill(['action' => 'x'])->save()` — dan itu yang terjadi pada
     * pengujian 2026-12-07.
     */
    /**
     * MARIA-P1-1: created_at SELALU dari jam PHP (UTC aplikasi), bukan
     * DEFAULT current_timestamp() DB. Di MariaDB sesi WIB, nilai lahir-DB
     * dibaca sebagai UTC lalu view menambah +7 lagi (tampil 7 jam depan).
     */
    protected static function booted(): void
    {
        static::creating(static function (AuditLog $log): void {
            $log->created_at ??= now();
        });
    }

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new \RuntimeException('Audit log bersifat append-only dan tidak boleh diubah.');
        }

        return parent::save($options);
    }

    public function delete(): bool|null
    {
        throw new \RuntimeException('Audit log bersifat append-only dan tidak boleh dihapus.');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLE_MEMBER = 'member';
    public const ROLE_ADMIN = 'admin';

    protected $fillable = [
        'uid',
        'display_name',
        'email',
        'password',
        'must_change_password',
        'role',
        'photo_url',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            if (! $user->uid) {
                $user->uid = 'usr_'.Str::lower(Str::random(20));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'disabled_at' => 'datetime',
            'must_change_password' => 'boolean',
            'password' => 'hashed',
        ];
    }

    /**
     * Gunakan notifikasi reset khusus SPA (tanpa route web bawaan Laravel).
     *
     * Pengiriman email DITUNDA ke fase terminate (setelah respons terkirim).
     * Sebelumnya jalur "email terdaftar" melakukan kerja tambahan (buat token,
     * render, dan tulis email) sehingga responsnya ~50 ms lebih lambat daripada
     * email asing. Selisih konstan itu cukup untuk menyimpulkan keberadaan akun
     * walau status dan body sudah seragam (TEMUAN: TIMING-ENUM-FORGOT).
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $notification = new \App\Notifications\ResetPasswordNotification($token);

        // Dijalankan di fase terminate: kegagalan SMTP (mis. Resend menolak
        // domain pengirim) TIDAK boleh berubah menjadi error 500 pada respons
        // — respons sudah terkirim ke pengguna. Cukup dilaporkan ke log.
        defer(function () use ($notification): void {
            try {
                $this->notify($notification);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Notifikasi verifikasi berbahasa Indonesia (bukan bawaan Laravel).
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new \App\Notifications\VerifyEmailNotification());
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Apakah akun ini masih memakai kata sandi sementara dari admin dan
     * wajib menggantinya lewat /akun/sandi sebelum memakai halaman lain.
     */
    public function mustChangePassword(): bool
    {
        return (bool) $this->must_change_password;
    }

    /** @return HasMany<Registration, $this> */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class, 'user_uid', 'uid');
    }
}

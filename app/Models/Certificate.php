<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Sertifikat terbit untuk verifikasi publik berbasis SHA-256 digest.
 */
class Certificate extends Model
{
    public const CACHE_SAMPLES_KEY = 'dmi:public:cert_samples:v1';

    public const CURRENT_TEMPLATE_VERSION = 'v1.0';

    /**
     * Saring daftar ID contoh ("Coba contoh" di /verifikasi dan modal beranda)
     * agar hanya berisi sertifikat yang benar-benar ada dan aktif.
     *
     * Tanpa ini, ID contoh yang sudah dihapus/diterbitkan ulang tetap
     * ditampilkan dan pengunjung pertama langsung melihat "Sertifikat tidak
     * ditemukan" pada fitur andalan situs. Hasil di-cache 10 menit supaya
     * tidak menambah query di setiap halaman.
     *
     * @param  array<int, string>  $configured
     * @return array<int, string>
     */
    public static function resolveSampleIds(array $configured): array
    {
        $configured = array_values(array_filter(array_map(
            static fn ($id): string => trim((string) $id),
            $configured
        ), static fn (string $id): bool => $id !== ''));

        if ($configured === []) {
            return [];
        }

        $key = 'dmi:public:verify_samples:v2:'.sha1(implode('|', $configured));

        try {
            return Cache::remember($key, now()->addMinutes(10), static function () use ($configured): array {
                $existing = self::query()
                    ->whereIn('cert_id', $configured)
                    ->where('status', self::STATUS_ACTIVE)
                    ->pluck('cert_id')
                    ->all();

                $set = array_flip($existing);

                return array_values(array_filter(
                    $configured,
                    static fn (string $id): bool => isset($set[$id])
                ));
            });
        } catch (\Throwable) {
            // Tabel belum ada (migrate:fresh, instalasi baru): jangan tampilkan
            // contoh yang belum bisa diverifikasi.
            return [];
        }
    }

    /** Masa berlaku = tanggal terbit + 3 tahun (sama dengan template cetak). */
    public function validUntilDate(): ?\Illuminate\Support\Carbon
    {
        return $this->issued?->copy()->addYears(3);
    }

    /** Sertifikat dianggap kedaluwarsa bila masa berlakunya sudah lewat (akhir hari WIB, pola TODO100 #36). */
    public function isExpired(): bool
    {
        $until = $this->validUntilDate();

        if ($until === null) {
            return false;
        }

        return \Illuminate\Support\Carbon::parse($until->format('Y-m-d'), 'Asia/Jakarta')->endOfDay()->isPast();
    }

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_REVOKED];

    public const DEFAULT_TUK = 'PT Dharma Masagi Indonesia';
    public const DEFAULT_LSP = 'LSP Media Informatika (BNSP-LSP-2121-ID)';

    protected $table = 'certificates';

    protected $primaryKey = 'cert_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'cert_id',
        'holder',
        'scheme',
        'unit_group',
        'issued',
        'issued_label',
        'valid_label',
        'assessor',
        'reg_bnsp',
        'tuk',
        'lsp',
        'batch_label',
        'batch_id',
        'registration_code',
        'template_version',
        'status',
        'issued_by_uid',
    ];

    protected function casts(): array
    {
        return [
            'issued' => 'date:Y-m-d',
            'batch_id' => 'integer',
        ];
    }

    /** @return BelongsTo<ProgramBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProgramBatch::class, 'batch_id', 'id');
    }

    /** @return BelongsTo<Registration, $this> */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'registration_code', 'reg_code');
    }

    protected static function booted(): void
    {
        // wave-18 L5-01: flush key yang BENAR-BENAR dipakai resolver
        // (v2 per-config hash), bukan konstanta mati v1. Tanpa ini cert
        // baru-dicabut tetap tampil sebagai contoh sampai TTL 10 menit.
        $flush = static function (): void {
            $configured = array_values(array_filter(array_map(
                static fn ($id): string => trim((string) $id),
                (array) config('dmi.verify_samples', [])
            ), static fn (string $id): bool => $id !== ''));
            if ($configured !== []) {
                Cache::forget('dmi:public:verify_samples:v2:'.sha1(implode('|', $configured)));
            }
            Cache::forget(self::CACHE_SAMPLES_KEY);
        };

        static::saved($flush);
        static::deleted($flush);
    }
}

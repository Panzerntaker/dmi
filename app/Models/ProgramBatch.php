<?php

namespace App\Models;

use App\Services\BatchScheduleService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Batch / jadwal program dengan kuota `seats`.
 * Kuota didekrementasi secara transaksional saat pendaftaran dibuat (SeatQuotaService).
 */
class ProgramBatch extends Model
{
    protected $table = 'program_batches';

    protected $fillable = [
        'program_id',
        'label',
        'start_date',
        'end_date',
        'mode',
        'place',
        'seats',
        'capacity',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'seats' => 'integer',
            'capacity' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Program, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id', 'id');
    }

    /**
     * Batch dianggap selesai bila tanggal akhirnya sudah lewat.
     *
     * Tanggal sering hanya hidup di label ("14-15 Nov 2026") sementara kolom
     * `start_date`/`end_date` kosong, jadi perhitungannya lewat
     * BatchScheduleService — sumber yang sama dengan validasi pendaftaran.
     * Tanpa satu sumber, UI dan server bisa berbeda pendapat soal jadwal mana
     * yang masih bisa dipesan.
     */
    public function isFinished(): bool
    {
        $dates = app(BatchScheduleService::class)->resolveBatchDates($this);
        $end = $dates['endDate'] ?? null;

        if (! is_string($end) || $end === '') {
            return false;
        }

        try {
            return \Illuminate\Support\Carbon::parse($end, 'Asia/Jakarta')->endOfDay()->isPast();  // TODO100 #36/#63 wave-11: tutup pada akhir hari WIB, bukan UTC
        } catch (\Throwable) {
            return false;
        }
    }

    protected static function booted(): void
    {
        static::saved(static function (self $batch): void {
            Program::flushPublicCache($batch->program_id);
        });

        static::deleted(static function (self $batch): void {
            Program::flushPublicCache($batch->program_id);
        });
    }
}

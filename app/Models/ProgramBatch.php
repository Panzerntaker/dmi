<?php

namespace App\Models;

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
        'mode',
        'place',
        'seats',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'seats' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Program, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id', 'id');
    }
}

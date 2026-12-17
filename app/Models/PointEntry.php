<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointEntry extends Model
{
    public const SOURCE_TASK = 'TUGAS';

    public const SOURCE_ADJUSTMENT = 'KOREKSI';

    /**
     * Nama tabel di database MySQL (Bahasa Indonesia untuk TA)
     */
    protected $table = 'riwayat_poin';

    protected $fillable = [
        'pengguna_id',
        'sumber',
        'referensi',
        'poin',
        'keterangan',
        'tanggal',
        'dibuat_oleh',
    ];

    protected function casts(): array
    {
        return [
            'poin' => 'integer',
            'tanggal' => 'date:Y-m-d',
        ];
    }
}

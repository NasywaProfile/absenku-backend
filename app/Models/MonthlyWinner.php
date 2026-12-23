<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MonthlyWinner extends Model
{
    /**
     * Nama tabel di database MySQL (Bahasa Indonesia untuk TA)
     */
    protected $table = 'pemenang_bulanan';

    protected $fillable = [
        'periode',
        'peringkat',
        'pengguna_id',
        'nama_karyawan',
        'foto_karyawan',
        'divisi',
        'total_poin',
    ];

    protected function casts(): array
    {
        return [
            'peringkat' => 'integer',
            'total_poin' => 'integer',
        ];
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Riwayat poin leaderboard yang dicatat server per kejadian (tugas di-ACC & koreksi Admin).
     */
    public function up(): void
    {
        if (! Schema::hasTable('riwayat_poin')) {
            Schema::create('riwayat_poin', function (Blueprint $table) {
                $table->id();
                $table->string('pengguna_id', 50)->index();
                $table->string('sumber', 30);
                $table->string('referensi', 100)->nullable();
                $table->integer('poin');
                $table->string('keterangan', 500);
                $table->date('tanggal')->index();
                $table->string('dibuat_oleh', 50)->nullable();
                $table->timestamps();

                $table->unique(['pengguna_id', 'sumber', 'referensi']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('riwayat_poin');
    }
};

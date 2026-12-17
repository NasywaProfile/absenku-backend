<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pemenang top 3 leaderboard yang dikunci setiap akhir bulan.
     */
    public function up(): void
    {
        if (! Schema::hasTable('pemenang_bulanan')) {
            Schema::create('pemenang_bulanan', function (Blueprint $table) {
                $table->id();
                $table->char('periode', 7)->index();
                $table->unsignedTinyInteger('peringkat');
                $table->string('pengguna_id', 50);
                $table->string('nama_karyawan', 255);
                $table->text('foto_karyawan')->nullable();
                $table->string('divisi', 100)->nullable();
                $table->integer('total_poin');
                $table->timestamps();

                $table->unique(['periode', 'peringkat']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pemenang_bulanan');
    }
};

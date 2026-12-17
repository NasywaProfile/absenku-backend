<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jumlah revisi & waktu penyerahan dicatat server untuk perhitungan poin leaderboard.
     */
    public function up(): void
    {
        Schema::table('tugas_proyek', function (Blueprint $table) {
            if (! Schema::hasColumn('tugas_proyek', 'jumlah_revisi')) {
                $table->unsignedInteger('jumlah_revisi')->default(0);
            }
            if (! Schema::hasColumn('tugas_proyek', 'waktu_diserahkan')) {
                $table->timestamp('waktu_diserahkan')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('tugas_proyek', function (Blueprint $table) {
            if (Schema::hasColumn('tugas_proyek', 'waktu_diserahkan')) {
                $table->dropColumn('waktu_diserahkan');
            }
            if (Schema::hasColumn('tugas_proyek', 'jumlah_revisi')) {
                $table->dropColumn('jumlah_revisi');
            }
        });
    }
};

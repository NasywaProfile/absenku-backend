<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menyimpan kode verifikasi reset kata sandi mandiri (hash, masa berlaku, dan jumlah percobaan).
     */
    public function up(): void
    {
        if (! Schema::hasTable('reset_kata_sandi')) {
            Schema::create('reset_kata_sandi', function (Blueprint $table) {
                $table->string('email')->primary();
                $table->string('kode_hash');
                $table->unsignedTinyInteger('percobaan')->default(0);
                $table->timestamp('kedaluwarsa_pada');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reset_kata_sandi');
    }
};
